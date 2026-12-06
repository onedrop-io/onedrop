"""Run a command in a real pty and record its output with timing: cast.py <out.json> <cwd> <command...>.
Writes {"command", "cwd", "events": [[seconds, text], ...], "exit"} (asciicast-like)."""
import json, os, pty, select, sys, time, struct, fcntl, termios

out, cwd, argv = sys.argv[1], sys.argv[2], sys.argv[3:]
pid, fd = pty.fork()
if pid == 0:
    os.chdir(cwd)
    os.environ.update({'TERM': 'xterm-256color', 'COLUMNS': '96', 'LINES': '30', 'CLICOLOR_FORCE': '1', 'FORCE_COLOR': '1'})
    os.execvp(argv[0], argv)
fcntl.ioctl(fd, termios.TIOCSWINSZ, struct.pack('HHHH', 30, 96, 0, 0))
start, events, buf = time.time(), [], b''
answers = [a.encode() for a in os.environ.get('CAST_ANSWERS', '').split('|') if a]
while True:
    r, _, _ = select.select([fd], [], [], 0.1)
    if fd in r:
        try:
            data = os.read(fd, 65536)
        except OSError:
            break
        if not data:
            break
        buf += data
        try:
            text = buf.decode('utf-8'); buf = b''
        except UnicodeDecodeError:
            continue
        events.append([round(time.time() - start, 3), text])
        sys.stdout.write(text); sys.stdout.flush()
        if answers and ('?' in text or '[Y/n]' in text or '(y/N)' in text):
            time.sleep(0.6); os.write(fd, answers.pop(0))
_, status = os.waitpid(pid, 0)
json.dump({'command': ' '.join(argv), 'cwd': cwd, 'events': events, 'exit': os.waitstatus_to_exitcode(status)}, open(out, 'w'), ensure_ascii=False)
print(f'\n[cast] {len(events)} events, {events[-1][0] if events else 0}s, exit {os.waitstatus_to_exitcode(status)}')
