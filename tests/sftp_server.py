"""Tiny SFTP test server for tests/sftp_key.php (needs: pip install paramiko).
python sftp_server.py <port> <rootdir> <authorized_keys> <hostkey>. User bk: password pw or a key in authorized_keys."""
import os, socket, sys, threading
import paramiko
from paramiko import SFTPServerInterface, SFTPServer, SFTPAttributes, SFTPHandle, SFTP_OK

PORT, ROOT, AUTH, HOSTKEY = int(sys.argv[1]), os.path.abspath(sys.argv[2]), sys.argv[3], sys.argv[4]


def load_keys():
    keys = []
    if os.path.exists(AUTH):
        for line in open(AUTH):
            p = line.split()
            if len(p) >= 2:
                keys.append((p[0], p[1]))
    return keys


class Server(paramiko.ServerInterface):
    def check_channel_request(self, kind, chanid):
        return paramiko.OPEN_SUCCEEDED if kind == 'session' else paramiko.OPEN_FAILED_ADMINISTRATIVELY_PROHIBITED

    def check_auth_password(self, u, p):
        return paramiko.AUTH_SUCCESSFUL if (u, p) == ('bk', 'pw') else paramiko.AUTH_FAILED

    def check_auth_publickey(self, u, key):
        ok = u == 'bk' and (key.get_name(), key.get_base64()) in load_keys()
        print('pubkey attempt', key.get_name(), 'ok' if ok else 'REJECTED', flush=True)
        return paramiko.AUTH_SUCCESSFUL if ok else paramiko.AUTH_FAILED

    def get_allowed_auths(self, u):
        return 'password,publickey'


class Handle(SFTPHandle):
    def stat(self):
        return SFTPAttributes.from_stat(os.fstat(self.readfile.fileno()))


class Sftp(SFTPServerInterface):
    def _p(self, path):
        path = path.replace('/~/', '/').lstrip('/')
        if path.startswith('~'):
            path = path[1:].lstrip('/')
        full = os.path.abspath(os.path.join(ROOT, path))
        if not full.startswith(ROOT):
            raise IOError('outside root')
        return full

    def canonicalize(self, path):
        return '/' if path in ('.', '') else path

    def list_folder(self, path):
        p = self._p(path)
        out = []
        for n in os.listdir(p):
            a = SFTPAttributes.from_stat(os.stat(os.path.join(p, n)))
            a.filename = n
            out.append(a)
        return out

    def stat(self, path):
        return SFTPAttributes.from_stat(os.stat(self._p(path)))

    lstat = stat

    def open(self, path, flags, attr):
        p = self._p(path)
        mode = 'rb'
        if flags & (os.O_WRONLY | os.O_RDWR):
            mode = 'wb' if flags & os.O_TRUNC or flags & os.O_CREAT else 'r+b'
        f = open(p, mode)
        h = Handle(flags)
        h.filename = p
        h.readfile = f
        h.writefile = f
        return h

    def remove(self, path):
        os.remove(self._p(path))
        return SFTP_OK

    def mkdir(self, path, attr):
        os.makedirs(self._p(path), exist_ok=True)
        return SFTP_OK


def serve(conn, hk):
    t = paramiko.Transport(conn)
    t.add_server_key(hk)
    t.set_subsystem_handler('sftp', SFTPServer, Sftp)
    t.start_server(server=Server())
    ch = t.accept(30)
    while t.is_active():
        t.join(1)


def main():
    hk = paramiko.Ed25519Key.from_private_key_file(HOSTKEY)
    s = socket.socket()
    s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    s.bind(('127.0.0.1', PORT))
    s.listen(10)
    print('listening', PORT, flush=True)
    while True:
        c, _ = s.accept()
        threading.Thread(target=serve, args=(c, hk), daemon=True).start()


main()
