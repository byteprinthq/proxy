"""A name server for the tests. It answers for everything below .test, and it knows two sides: what the domain itself says (asked without
"recursion desired") and what an ordinary resolver still remembers (asked with it).

    python dns.py          port 53 (UDP and TCP; what is longer than 512 bytes comes cut off over UDP); POST /  {"name": {"A": [...], "TXT": [...]}, ...}  on port 8053 replaces what is known

A name with "old" in it has other records for the resolver: {"map.shop.test": {"A": ["203.0.113.10"], "old": {"A": []}}}. "silent": no answer at all. "foreign": the answer
to another question. A name with * stands for all that are not there.
"""
import ipaddress, json, socket, socketserver, struct, threading
from http.server import BaseHTTPRequestHandler, HTTPServer

TYPES = {1: 'A', 2: 'NS', 5: 'CNAME', 16: 'TXT', 28: 'AAAA'}
me = socket.gethostbyname(socket.gethostname())
known = {}


def coded(name):
    return b''.join(bytes([len(part)]) + part.encode() for part in name.split('.')) + b'\0'


def data(kind, value):
    if kind in ('A', 'AAAA'):
        return ipaddress.ip_address(value).packed
    if kind == 'TXT':
        raw = value.encode()
        return b''.join(bytes([len(raw[i:i + 20])]) + raw[i:i + 20] for i in range(0, len(raw), 20))
    return coded(value)


def find(name, kind, recursive):
    if name == 'ns.test':
        return [('A', me)] if kind == 'A' else []
    if kind == 'NS':
        return [('NS', 'ns.test')] if name.count('.') == 1 and name.endswith('.test') else []
    records = known.get(name) or known.get('*.' + name.split('.', 1)[-1], {})
    if recursive and 'old' in records:
        records = records['old']
    if records.get('silent'):
        return None
    if kind != 'CNAME' and records.get('CNAME'):
        target = records['CNAME'][0]
        return [('CNAME', target)] + ((find(target, kind, recursive) or []) if recursive else [])
    return [(kind, value) for value in records.get(kind, [])]


def answer(ask):
    number, flags = struct.unpack('!HH', ask[:4])
    at, parts = 12, []
    while ask[at]:
        parts.append(ask[at + 1:at + 1 + ask[at]].decode().lower())
        at += 1 + ask[at]
    name = '.'.join(parts)
    kind = TYPES.get(struct.unpack('!H', ask[at + 1:at + 3])[0], '?')
    found = find(name, kind, bool(flags & 0x100))
    if found is None:
        return None
    question = coded('evil.test') + ask[at + 1:at + 5] if known.get(name, {}).get('foreign') else ask[12:at + 5]
    whole = struct.pack('!6H', number, 0x8180 if flags & 0x100 else 0x8400, 1, len(found), 0, 0) + question
    for one, value in found:
        raw = data(one, value)
        whole += b'\xc0\x0c' + struct.pack('!HHIH', next(n for n, t in TYPES.items() if t == one), 1, 30, len(raw)) + raw
    return whole


def serve():
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.bind(('0.0.0.0', 53))
    while True:
        ask, who = sock.recvfrom(4096)
        try:
            whole = answer(ask)
            if whole and len(whole) > 512:
                whole = whole[:2] + struct.pack('!H', struct.unpack('!H', whole[2:4])[0] | 0x0200) + b'\0\1\0\0\0\0\0\0' + ask[12:]
            whole and sock.sendto(whole, who)
        except Exception as error:
            print('bad question', error, flush=True)


class Long(socketserver.StreamRequestHandler):
    def handle(self):
        whole = answer(self.rfile.read(struct.unpack('!H', self.rfile.read(2))[0]))
        whole and self.wfile.write(struct.pack('!H', len(whole)) + whole)


class Control(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def do_POST(self):
        known.clear()
        known.update(json.loads(self.rfile.read(int(self.headers['Content-Length']))))
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b'{}')


threading.Thread(target=serve, daemon=True).start()
threading.Thread(target=socketserver.ThreadingTCPServer(('0.0.0.0', 53), Long).serve_forever, daemon=True).start()
HTTPServer(('0.0.0.0', 8053), Control).serve_forever()
