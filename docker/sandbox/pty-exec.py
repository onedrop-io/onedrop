#!/usr/bin/env python3
"""Run a command on a terminal for exec.mjs (WT-005): `pty-exec.py COLS ROWS -- ARGV...`.

Bytes on stdin go to the terminal and its output comes out on stdout (a terminal has one stream). Lines on fd 3
control it: `resize COLS ROWS` (the program gets SIGWINCH) and `signal NAME` (sent to the program's process group).
Exits with the program's exit code, or 128 + the signal that ended it.
"""
import errno
import fcntl
import os
import pty
import select
import signal
import struct
import sys
import termios


def set_size(fd, cols, rows):
    fcntl.ioctl(fd, termios.TIOCSWINSZ, struct.pack('HHHH', rows, cols, 0, 0))


def write_all(fd, data):
    while data:
        try:
            written = os.write(fd, data)
        except OSError as error:
            if error.errno == errno.EAGAIN:
                select.select([], [fd], [])
                continue
            return
        data = data[written:]


def main():
    if len(sys.argv) < 5 or sys.argv[3] != '--':
        sys.stderr.write('Usage: pty-exec.py COLS ROWS -- ARGV...\n')
        return 2

    cols, rows, argv = int(sys.argv[1]), int(sys.argv[2]), sys.argv[4:]
    pid, master = pty.fork()

    if pid == 0:
        try:
            os.execvp(argv[0], argv)
        except OSError as error:
            sys.stderr.write('%s: %s\n' % (argv[0], error.strerror))
            os._exit(127)

    set_size(master, cols, rows)
    os.kill(pid, signal.SIGWINCH)

    try:
        os.fstat(3)
        control = 3
    except OSError:
        control = None

    inputs = [0, master] + ([control] if control is not None else [])
    pending_control = b''
    status = None

    while True:
        try:
            readable, _, _ = select.select(inputs, [], [], 0.5)
        except InterruptedError:
            continue

        # The program ended and nothing more is coming (a background process may still hold the terminal).
        if status is not None and master not in readable:
            break

        if master in readable:
            try:
                data = os.read(master, 65536)
            except OSError:
                data = b''

            if not data:
                break

            write_all(1, data)

        if 0 in readable:
            data = os.read(0, 65536)

            if data:
                write_all(master, data)
            else:
                inputs.remove(0)

        if control is not None and control in readable:
            data = os.read(control, 4096)

            if not data:
                inputs.remove(control)
                control = None
            else:
                pending_control += data

                while b'\n' in pending_control:
                    line, pending_control = pending_control.split(b'\n', 1)
                    parts = line.decode('utf-8', 'replace').split()

                    if len(parts) == 3 and parts[0] == 'resize' and parts[1].isdigit() and parts[2].isdigit():
                        set_size(master, int(parts[1]), int(parts[2]))
                    elif len(parts) == 2 and parts[0] == 'signal' and hasattr(signal, parts[1]):
                        try:
                            os.killpg(os.getpgid(pid), getattr(signal, parts[1]))
                        except OSError:
                            pass

        if status is None:
            done, result = os.waitpid(pid, os.WNOHANG)

            if done:
                status = result

    if status is None:
        _, status = os.waitpid(pid, 0)

    if os.WIFSIGNALED(status):
        return 128 + os.WTERMSIG(status)

    return os.WEXITSTATUS(status)


if __name__ == '__main__':
    sys.exit(main())
