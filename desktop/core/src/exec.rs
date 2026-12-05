//! Running a command in a worktree task's copy (WT-005) over the tunnel's `exec` channel: the command's output
//! comes back as binary frames (`[1 | 2][bytes]`, stdout or stderr), input goes as `[0][bytes]`, and the copy ends
//! with `{"type": "exit", "code"}`. `onedrop shell` is the login shell with a terminal; `onedrop logs` is
//! `/opt/onedrop/app-logs`.

use crate::tunnel::Socket;
use futures_util::{SinkExt, StreamExt};
use serde_json::{json, Value};
use std::collections::BTreeMap;
use std::time::Duration;
use tokio::io::{AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt};
use tokio::sync::mpsc;
use tokio_tungstenite::tungstenite::Message;

pub const STDIN: u8 = 0;
pub const STDOUT: u8 = 1;
pub const STDERR: u8 = 2;

/// The app's logs in the copy (the sandbox builder's helper).
pub const LOGS: &str = "/opt/onedrop/app-logs";

/// What to run.
#[derive(Debug, Clone, Default)]
pub struct Command {
    pub argv: Vec<String>,
    /// Relative to the app's folder.
    pub cwd: Option<String>,
    pub env: BTreeMap<String, String>,
    pub tty: Option<(u16, u16)>,
}

impl Command {
    pub fn new<I: IntoIterator<Item = S>, S: Into<String>>(argv: I) -> Self {
        Self {
            argv: argv.into_iter().map(Into::into).collect(),
            ..Default::default()
        }
    }

    /// The `exec` message.
    pub fn message(&self) -> Value {
        let mut message = json!({ "type": "exec", "argv": self.argv, "tty": self.tty.is_some() });

        if let Some(cwd) = &self.cwd {
            message["cwd"] = json!(cwd);
        }

        if !self.env.is_empty() {
            message["env"] = json!(self.env);
        }

        if let Some((cols, rows)) = self.tty {
            message["cols"] = json!(cols);
            message["rows"] = json!(rows);
        }

        message
    }
}

/// Something to tell a running command besides input.
#[derive(Debug, Clone)]
pub enum Control {
    Resize(u16, u16),
    Signal(String),
}

/// Run a command, streaming its output to `stdout` and `stderr` and `stdin` to it (closing its input when `stdin`
/// ends). Returns its exit code.
pub async fn run<I, O, E>(
    socket: Socket,
    command: &Command,
    stdin: Option<I>,
    mut stdout: O,
    mut stderr: E,
    mut control: Option<mpsc::UnboundedReceiver<Control>>,
) -> Result<i32, String>
where
    I: AsyncRead + Unpin + Send + 'static,
    O: AsyncWrite + Unpin,
    E: AsyncWrite + Unpin,
{
    let (mut sink, mut stream) = socket.split();
    sink.send(Message::Text(command.message().to_string().into()))
        .await
        .map_err(|error| error.to_string())?;

    let (input_tx, mut input) = mpsc::channel::<Option<Vec<u8>>>(16);

    match stdin {
        Some(mut reader) => {
            tokio::spawn(async move {
                let mut buffer = vec![0u8; 16 * 1024];

                loop {
                    match reader.read(&mut buffer).await {
                        Ok(0) | Err(_) => {
                            let _ = input_tx.send(None).await;
                            break;
                        }
                        Ok(read) => {
                            if input_tx.send(Some(buffer[..read].to_vec())).await.is_err() {
                                break;
                            }
                        }
                    }
                }
            });
        }
        None => {
            let _ = input_tx.send(None).await;
        }
    }

    let mut input_open = true;
    let mut control_open = control.is_some();

    loop {
        tokio::select! {
            message = stream.next() => match message {
                Some(Ok(Message::Binary(bytes))) if !bytes.is_empty() => {
                    let written = match bytes[0] {
                        STDOUT => stdout.write_all(&bytes[1..]).await.and(stdout.flush().await),
                        STDERR => stderr.write_all(&bytes[1..]).await.and(stderr.flush().await),
                        _ => Ok(()),
                    };

                    if written.is_err() {
                        return Err("Couldn't write the command's output.".into());
                    }
                }
                Some(Ok(Message::Text(text))) => {
                    let value: Value = serde_json::from_str(&text).unwrap_or_default();

                    match value.get("type").and_then(Value::as_str) {
                        Some("exit") => {
                            return Ok(value.get("code").and_then(Value::as_i64).unwrap_or(1) as i32);
                        }
                        Some("error") => {
                            return Err(value
                                .get("message")
                                .and_then(Value::as_str)
                                .unwrap_or("The copy refused the command.")
                                .to_string());
                        }
                        _ => {}
                    }
                }
                Some(Ok(Message::Close(_))) | None => {
                    return Err("The connection to the copy closed before the command finished.".into());
                }
                Some(Err(error)) => return Err(error.to_string()),
                Some(Ok(_)) => {}
            },
            chunk = input.recv(), if input_open => match chunk {
                Some(Some(bytes)) => {
                    let mut frame = Vec::with_capacity(bytes.len() + 1);
                    frame.push(STDIN);
                    frame.extend_from_slice(&bytes);
                    let _ = sink.send(Message::Binary(frame.into())).await;
                }
                _ => {
                    input_open = false;
                    let _ = sink.send(Message::Text(json!({ "type": "stdin_eof" }).to_string().into())).await;
                }
            },
            next = async { control.as_mut().expect("a control channel").recv().await }, if control_open => match next {
                Some(Control::Resize(cols, rows)) => {
                    let _ = sink.send(Message::Text(json!({ "type": "resize", "cols": cols, "rows": rows }).to_string().into())).await;
                }
                Some(Control::Signal(name)) => {
                    let _ = sink.send(Message::Text(json!({ "type": "signal", "name": name }).to_string().into())).await;
                }
                None => control_open = false,
            },
        }
    }
}

/// What a command printed, for the MCP server and `onedrop logs`.
#[derive(Debug, Clone, PartialEq)]
pub struct Output {
    pub code: i32,
    pub stdout: String,
    pub stderr: String,
}

/// Run a command without input and collect its output, giving up after `timeout`.
pub async fn capture(
    socket: Socket,
    command: &Command,
    timeout: Duration,
) -> Result<Output, String> {
    let mut stdout = Vec::new();
    let mut stderr = Vec::new();
    let result = tokio::time::timeout(
        timeout,
        run(
            socket,
            command,
            None::<tokio::io::Empty>,
            &mut stdout,
            &mut stderr,
            None,
        ),
    )
    .await
    .map_err(|_| {
        format!(
            "The command didn't finish within {} seconds.",
            timeout.as_secs()
        )
    })??;

    Ok(Output {
        code: result,
        stdout: String::from_utf8_lossy(&stdout).into_owned(),
        stderr: String::from_utf8_lossy(&stderr).into_owned(),
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn exec_messages_follow_the_contract() {
        let mut command = Command::new(["php", "artisan", "test"]);
        assert_eq!(
            command.message(),
            json!({ "type": "exec", "argv": ["php", "artisan", "test"], "tty": false })
        );

        command.cwd = Some("api".into());
        command.tty = Some((120, 40));
        command.env.insert("CI".into(), "1".into());
        let message = command.message();

        assert_eq!(message["tty"], true);
        assert_eq!(message["cols"], 120);
        assert_eq!(message["cwd"], "api");
        assert_eq!(message["env"]["CI"], "1");
    }

    #[tokio::test]
    async fn output_and_the_exit_code_come_back() {
        use tokio::net::TcpListener;

        // A stand-in copy: checks the command, echoes stdin to stdout, says something on stderr, exits 3.
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = listener.local_addr().unwrap().port();

        tokio::spawn(async move {
            let (stream, _) = listener.accept().await.unwrap();
            let mut socket = tokio_tungstenite::accept_async(stream).await.unwrap();
            let Some(Ok(Message::Text(first))) = socket.next().await else {
                panic!("no exec")
            };
            let first: Value = serde_json::from_str(&first).unwrap();
            assert_eq!(first["argv"], json!(["cat"]));

            let mut err = vec![STDERR];
            err.extend_from_slice(b"warning\n");
            socket.send(Message::Binary(err.into())).await.unwrap();

            while let Some(Ok(message)) = socket.next().await {
                match message {
                    Message::Binary(bytes) if bytes[0] == STDIN => {
                        let mut out = vec![STDOUT];
                        out.extend_from_slice(&bytes[1..]);
                        socket.send(Message::Binary(out.into())).await.unwrap();
                    }
                    Message::Text(text) if text.contains("stdin_eof") => {
                        socket
                            .send(Message::Text(r#"{"type":"exit","code":3}"#.into()))
                            .await
                            .unwrap();
                        break;
                    }
                    _ => {}
                }
            }
        });

        let socket = crate::tunnel::connect(&format!("ws://127.0.0.1:{port}/"))
            .await
            .unwrap();
        let mut stdout = Vec::new();
        let mut stderr = Vec::new();
        let code = run(
            socket,
            &Command::new(["cat"]),
            Some(std::io::Cursor::new(b"hello".to_vec())),
            &mut stdout,
            &mut stderr,
            None,
        )
        .await
        .unwrap();

        assert_eq!(code, 3);
        assert_eq!(stdout, b"hello");
        assert_eq!(stderr, b"warning\n");
    }
}
