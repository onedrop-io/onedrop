//! `onedrop mcp` (WT-008): an MCP server over stdio (JSON-RPC 2.0, one message per line) giving any agent its
//! worktree's address, status, logs, a share link, and running commands in its task's copy. The tools work on the
//! worktree of the server's working folder; `Tools` does the work, so the protocol is tested without a server.

use serde_json::{json, Value};
use std::future::Future;
use std::pin::Pin;
use tokio::io::{AsyncBufRead, AsyncBufReadExt, AsyncWrite, AsyncWriteExt};

pub const PROTOCOL_VERSION: &str = "2025-06-18";

pub type ToolResult = Pin<Box<dyn Future<Output = Result<String, String>> + Send>>;

/// What the tools do.
pub trait Tools: Send + Sync {
    fn url(&self) -> ToolResult;
    fn status(&self) -> ToolResult;
    fn exec(&self, command: String, timeout_seconds: u64) -> ToolResult;
    fn logs(&self, lines: u64) -> ToolResult;
    fn share_link(&self) -> ToolResult;
}

/// The tools' descriptions.
pub fn tool_list() -> Value {
    let none = json!({ "type": "object", "properties": {}, "additionalProperties": false });

    json!([
        {
            "name": "onedrop_url",
            "description": "This worktree's address: its own running copy of the app (stack and data included), in this computer's Docker or on OneDrop. Open it to check a change instead of starting the app here. The first visit after a while may say \"Starting…\" while the copy wakes.",
            "inputSchema": none,
        },
        {
            "name": "onedrop_status",
            "description": "Every worktree with its address and whether its copy is awake (and, on OneDrop, whether its files are synced).",
            "inputSchema": none,
        },
        {
            "name": "onedrop_exec",
            "description": "Run a shell command in this worktree's copy of the app (tests, migrations, the app's scripts), in the app's folder with its environment. On OneDrop, unsent changes go first. Returns the exit code and output.",
            "inputSchema": {
                "type": "object",
                "properties": {
                    "command": { "type": "string", "description": "The command, run with bash -c." },
                    "timeout_seconds": { "type": "integer", "minimum": 1, "maximum": 3600, "description": "Give up after this long (default 600)." },
                },
                "required": ["command"],
                "additionalProperties": false,
            },
        },
        {
            "name": "onedrop_logs",
            "description": "The app's recent output (and, on OneDrop, the errors its preview recorded), from this worktree's copy.",
            "inputSchema": {
                "type": "object",
                "properties": { "lines": { "type": "integer", "minimum": 1, "maximum": 5000, "description": "How many lines (default 200)." } },
                "additionalProperties": false,
            },
        },
        {
            "name": "onedrop_share_link",
            "description": "A link to this worktree's copy that people in the project can open, for a repository linked to OneDrop. Not for projects kept on this computer only.",
            "inputSchema": none,
        },
    ])
}

/// Answer one JSON-RPC message; `None` for notifications.
pub async fn handle(tools: &dyn Tools, message: &Value) -> Option<Value> {
    let id = message.get("id").cloned()?;
    let method = message
        .get("method")
        .and_then(Value::as_str)
        .unwrap_or_default();
    let params = message.get("params").cloned().unwrap_or(json!({}));

    let result = match method {
        "initialize" => Ok(json!({
            "protocolVersion": params.get("protocolVersion").and_then(Value::as_str).unwrap_or(PROTOCOL_VERSION),
            "capabilities": { "tools": {} },
            "serverInfo": { "name": "onedrop", "version": env!("CARGO_PKG_VERSION") },
            "instructions": "This repository's worktrees each run on OneDrop with their own copy of the app. Check changes at onedrop_url, and run the app's commands with onedrop_exec rather than starting its stack on this computer.",
        })),
        "ping" => Ok(json!({})),
        "tools/list" => Ok(json!({ "tools": tool_list() })),
        "tools/call" => Ok(call(tools, &params).await),
        _ => Err(json!({ "code": -32601, "message": format!("Method not found: {method}") })),
    };

    Some(match result {
        Ok(result) => json!({ "jsonrpc": "2.0", "id": id, "result": result }),
        Err(error) => json!({ "jsonrpc": "2.0", "id": id, "error": error }),
    })
}

async fn call(tools: &dyn Tools, params: &Value) -> Value {
    let name = params
        .get("name")
        .and_then(Value::as_str)
        .unwrap_or_default();
    let arguments = params.get("arguments").cloned().unwrap_or(json!({}));

    let outcome = match name {
        "onedrop_url" => tools.url().await,
        "onedrop_status" => tools.status().await,
        "onedrop_exec" => match arguments.get("command").and_then(Value::as_str) {
            Some(command) if !command.trim().is_empty() => {
                let timeout = arguments
                    .get("timeout_seconds")
                    .and_then(Value::as_u64)
                    .unwrap_or(600)
                    .clamp(1, 3600);

                tools.exec(command.to_string(), timeout).await
            }
            _ => Err("Give a command to run.".into()),
        },
        "onedrop_logs" => {
            tools
                .logs(
                    arguments
                        .get("lines")
                        .and_then(Value::as_u64)
                        .unwrap_or(200)
                        .clamp(1, 5000),
                )
                .await
        }
        "onedrop_share_link" => tools.share_link().await,
        _ => Err(format!("No such tool: {name}")),
    };

    match outcome {
        Ok(text) => json!({ "content": [{ "type": "text", "text": text }], "isError": false }),
        Err(error) => json!({ "content": [{ "type": "text", "text": error }], "isError": true }),
    }
}

/// Serve until the input ends: one JSON message per line in, one per line out.
pub async fn serve<R, W>(tools: &dyn Tools, input: R, mut output: W) -> std::io::Result<()>
where
    R: AsyncBufRead + Unpin,
    W: AsyncWrite + Unpin,
{
    let mut lines = input.lines();

    while let Some(line) = lines.next_line().await? {
        if line.trim().is_empty() {
            continue;
        }

        let answer = match serde_json::from_str::<Value>(&line) {
            Ok(Value::Array(batch)) => {
                let mut answers = vec![];
                for message in &batch {
                    if let Some(answer) = handle(tools, message).await {
                        answers.push(answer);
                    }
                }
                (!answers.is_empty()).then_some(Value::Array(answers))
            }
            Ok(message) => handle(tools, &message).await,
            Err(_) => Some(
                json!({ "jsonrpc": "2.0", "id": null, "error": { "code": -32700, "message": "Parse error" } }),
            ),
        };

        if let Some(answer) = answer {
            output.write_all(answer.to_string().as_bytes()).await?;
            output.write_all(b"\n").await?;
            output.flush().await?;
        }
    }

    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    struct Fake;

    impl Tools for Fake {
        fn url(&self) -> ToolResult {
            Box::pin(async { Ok("https://wt-12-fix.onedrop.app".to_string()) })
        }
        fn status(&self) -> ToolResult {
            Box::pin(async { Ok("fix  awake  synced".to_string()) })
        }
        fn exec(&self, command: String, timeout_seconds: u64) -> ToolResult {
            Box::pin(async move { Ok(format!("ran {command} within {timeout_seconds}")) })
        }
        fn logs(&self, lines: u64) -> ToolResult {
            Box::pin(async move { Ok(format!("{lines} lines")) })
        }
        fn share_link(&self) -> ToolResult {
            Box::pin(async { Err("This project is kept on this computer only.".to_string()) })
        }
    }

    async fn answer(message: Value) -> Option<Value> {
        handle(&Fake, &message).await
    }

    #[tokio::test]
    async fn it_introduces_itself_and_lists_its_tools() {
        let init = answer(json!({"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26"}})).await.unwrap();
        assert_eq!(init["result"]["protocolVersion"], "2025-03-26");
        assert_eq!(init["result"]["serverInfo"]["name"], "onedrop");

        let tools = answer(json!({"jsonrpc":"2.0","id":2,"method":"tools/list"}))
            .await
            .unwrap();
        let names: Vec<&str> = tools["result"]["tools"]
            .as_array()
            .unwrap()
            .iter()
            .map(|tool| tool["name"].as_str().unwrap())
            .collect();
        assert_eq!(
            names,
            vec![
                "onedrop_url",
                "onedrop_status",
                "onedrop_exec",
                "onedrop_logs",
                "onedrop_share_link"
            ]
        );

        assert!(
            answer(json!({"jsonrpc":"2.0","method":"notifications/initialized"}))
                .await
                .is_none()
        );
    }

    #[tokio::test]
    async fn tools_are_called_with_their_arguments() {
        let exec = answer(json!({"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"onedrop_exec","arguments":{"command":"php artisan test","timeout_seconds":99999}}})).await.unwrap();
        assert_eq!(
            exec["result"]["content"][0]["text"],
            "ran php artisan test within 3600"
        );
        assert_eq!(exec["result"]["isError"], false);

        let empty = answer(json!({"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"onedrop_exec","arguments":{}}})).await.unwrap();
        assert_eq!(empty["result"]["isError"], true);

        let refused = answer(json!({"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"onedrop_share_link"}})).await.unwrap();
        assert_eq!(refused["result"]["isError"], true);

        let unknown = answer(json!({"jsonrpc":"2.0","id":6,"method":"resources/list"}))
            .await
            .unwrap();
        assert_eq!(unknown["error"]["code"], -32601);
    }

    #[tokio::test]
    async fn it_serves_lines() {
        let input = b"{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"ping\"}\nnot json\n".to_vec();
        let mut output = Vec::new();

        serve(&Fake, std::io::Cursor::new(input), &mut output)
            .await
            .unwrap();

        let lines: Vec<Value> = String::from_utf8(output)
            .unwrap()
            .lines()
            .map(|line| serde_json::from_str(line).unwrap())
            .collect();
        assert_eq!(lines[0]["result"], json!({}));
        assert_eq!(lines[1]["error"]["code"], -32700);
    }
}
