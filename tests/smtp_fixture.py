"""Loopback-only STARTTLS and AUTH PLAIN SMTP server for disposable HTTP tests."""
import base64
import hmac
import socketserver
import ssl
import threading


class Mailbox(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True

    def __init__(self, certificate, key, username, password):
        super().__init__(("127.0.0.1", 0), SMTPHandler)
        self.context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        self.context.load_cert_chain(str(certificate), str(key))
        self.auth = b"\0" + username.encode() + b"\0" + password.encode()
        self.messages = []
        self.lock = threading.Lock()

    def snapshot(self):
        with self.lock:
            return list(self.messages)


class SMTPHandler(socketserver.BaseRequestHandler):
    def handle(self):
        sock = self.request
        sock.settimeout(10)
        reader = sock.makefile("rb")
        secure = False
        authenticated = False
        recipient = ""
        try:
            sock.sendall(b"220 localhost MuchoCore isolated test SMTP\r\n")
            while True:
                raw = reader.readline(16384)
                if not raw or len(raw) >= 16384:
                    return
                command = raw.decode("ascii", "replace").strip()
                verb = command.split(" ", 1)[0].upper()
                if verb == "EHLO":
                    sock.sendall(
                        b"250-localhost\r\n"
                        + (b"250-STARTTLS\r\n" if not secure else b"")
                        + b"250 AUTH PLAIN\r\n"
                    )
                elif verb == "STARTTLS" and not secure:
                    sock.sendall(b"220 Begin TLS\r\n")
                    reader.close()
                    sock = self.server.context.wrap_socket(sock, server_side=True)
                    reader = sock.makefile("rb")
                    secure = True
                    authenticated = False
                elif verb == "AUTH":
                    if not secure:
                        sock.sendall(b"530 Encryption required\r\n")
                        continue
                    try:
                        encoded = command.split(" ", 2)[2]
                        offered = base64.b64decode(encoded, validate=True)
                    except (IndexError, ValueError):
                        sock.sendall(b"535 Invalid credentials\r\n")
                        continue
                    authenticated = hmac.compare_digest(offered, self.server.auth)
                    sock.sendall(b"235 Authenticated\r\n" if authenticated
                                 else b"535 Invalid credentials\r\n")
                elif verb == "MAIL":
                    sock.sendall(b"250 OK\r\n" if authenticated else b"530 Auth required\r\n")
                elif verb == "RCPT":
                    if not authenticated:
                        sock.sendall(b"530 Auth required\r\n")
                        continue
                    recipient = command[8:].strip()
                    sock.sendall(b"250 OK\r\n")
                elif verb == "DATA":
                    if not authenticated or not recipient:
                        sock.sendall(b"530 Auth required\r\n")
                        continue
                    sock.sendall(b"354 End with dot\r\n")
                    lines = []
                    total = 0
                    while True:
                        line = reader.readline(65536)
                        if not line or len(line) >= 65536:
                            return
                        if line in (b".\r\n", b".\n"):
                            break
                        if line.startswith(b".."):
                            line = line[1:]
                        lines.append(line)
                        total += len(line)
                        if total > 131072:
                            return
                    raw_message = b"".join(lines)
                    with self.server.lock:
                        self.server.messages.append(
                            {"raw": raw_message, "recipient": recipient, "tls": secure}
                        )
                    sock.sendall(b"250 Queued\r\n")
                    recipient = ""
                elif verb == "QUIT":
                    sock.sendall(b"221 Bye\r\n")
                    return
                else:
                    sock.sendall(b"502 Unknown command\r\n")
        except (OSError, ssl.SSLError):
            pass
        finally:
            reader.close()


