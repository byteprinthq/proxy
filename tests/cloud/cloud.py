"""A made-up Cloudflare for the tests: the part of its API that Web Domains uses, answering as its documentation says, and the way of a visitor
through it: name -> record -> tunnel -> the machine that holds the key (cloudflared.sh) -> what the names of the tunnel say.

    python cloud.py        443 (https, cert.pem and key.pem beside this file)   api.cloudflare.com, github.com (gives cloudflared.sh), panel.test (the panel), and visitors of every other name
                           8054 (http)   GET / what there is; POST / {...} replaces parts of it

mode: "" as always, "silent" never answers, "busy" 429, "broken" 503, "refuse" 403. deny: "write" takes a key that may only read.
Without a real account nobody here can say that Cloudflare itself does the same.
"""
import base64, http.client, json, queue, re, ssl, threading, time, uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

here = Path(__file__).parent
lock = threading.RLock()
state = {'mode': '', 'deny': '', 'tokens': {}, 'zones': [], 'tunnels': {}, 'records': {}, 'calls': []}
waiting, answers, seen = {}, {}, {}


def tunnel_status(tunnel):
    if 'forced' in tunnel:
        return tunnel['forced']
    last = seen.get(tunnel['id'])
    return 'inactive' if last is None else 'healthy' if time.time() - last < 8 else 'down'


def key_of(tunnel):
    return base64.b64encode(json.dumps({'a': tunnel['account'], 't': tunnel['id'], 's': tunnel['secret']}).encode()).decode()


def api(method, path, query, body, token):
    """status, result or words"""
    rights = state['tokens'].get(token)
    if rights is None:
        return 403, 'Invalid access token'
    if method != 'GET' and (state['deny'] == 'write' or rights.get('read_only')):
        return 403, 'Authentication error'
    accounts = rights['accounts']
    if path == '/zones':
        zones = [zone for zone in state['zones'] if zone['account']['id'] in accounts]
        per, page = int(query.get('per_page', 20)), int(query.get('page', 1))
        return (400, 'per_page too large') if per > 50 else (200, zones[(page - 1) * per:page * per])
    if found := re.fullmatch(r'/zones/([0-9a-f]{32})/dns_records(?:/([0-9a-f]{32}))?', path):
        zone = next((zone for zone in state['zones'] if zone['id'] == found[1] and zone['account']['id'] in accounts), None)
        if zone is None:
            return 404, 'Could not route to that zone'
        records, one = state['records'], found[2]
        if one and (one not in records or records[one]['zone'] != zone['id']):
            return 404, 'Record does not exist.'
        if method == 'GET':
            return 200, records[one] if one else [record for record in records.values() if record['zone'] == zone['id'] and query.get('name.exact', record['name']) == record['name']]
        if method == 'DELETE':
            del records[one]
            return 200, {'id': one}
        if body['name'] != zone['name'] and not body['name'].endswith('.' + zone['name']):
            return 400, 'DNS name is invalid.'
        if any(record['name'] == body['name'] and record['id'] != one and record['type'] in ('A', 'AAAA', 'CNAME') for record in records.values()):
            return 400, 'An A, AAAA, or CNAME record with that host already exists.'
        one = one or uuid.uuid4().hex
        records[one] = {**records.get(one, {}), **body, 'id': one, 'zone': zone['id']}
        return 200, records[one]
    if found := re.fullmatch(r'/accounts/([0-9a-f]{32})/cfd_tunnel(?:/([0-9a-f-]{36})(?:/(configurations|connections|token))?)?', path):
        account, one, part = found[1], found[2], found[3]
        if account not in accounts:
            return 403, 'Authentication error'
        tunnels = state['tunnels']
        if one is None and method == 'GET':
            return 200, [tunnel for tunnel in tunnels.values() if tunnel['account'] == account]
        if one is None:
            if any(tunnel['name'] == body['name'] and not tunnel.get('deleted_at') for tunnel in tunnels.values()):
                return 409, 'You already have a tunnel with this name.'
            one = str(uuid.uuid4())
            tunnels[one] = {'id': one, 'account': account, 'name': body['name'], 'config_src': body.get('config_src', 'local'), 'secret': uuid.uuid4().hex, 'ingress': None}
            return 200, {'id': one, 'name': body['name'], 'status': 'inactive'}
        tunnel = tunnels.get(one)
        if tunnel is None or tunnel['account'] != account or tunnel.get('deleted_at') and part:
            return 404, 'Tunnel not found'
        if part == 'token':
            return 200, key_of(tunnel)
        if part == 'connections':
            seen.pop(one, None)
            return 200, None
        if part == 'configurations' and method == 'GET':
            return 200, {'tunnel_id': one, 'config': None if tunnel['ingress'] is None else {'ingress': tunnel['ingress']}}
        if part == 'configurations':
            ingress = body['config']['ingress']
            if not ingress or 'hostname' in ingress[-1] or any('hostname' not in rule for rule in ingress[:-1]):
                return 400, 'The last ingress rule must match all URLs.'
            tunnel['ingress'] = ingress
            return 200, {'tunnel_id': one}
        if method == 'DELETE':
            if tunnel_status(tunnel) in ('healthy', 'degraded'):
                return 400, 'Cannot delete tunnel because it has active connections'
            tunnel['deleted_at'] = '2026-12-29T00:00:00Z'
            return 200, {'id': one}
        return 200, {'id': one, 'name': tunnel['name'], 'status': tunnel_status(tunnel), **({'deleted_at': tunnel['deleted_at']} if tunnel.get('deleted_at') else {})}
    return 404, 'No route for that URI'


class Handler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *_):
        pass

    def answer(self, status, body, kind='application/json', headers=()):
        self.send_response(status)
        self.send_header('Content-Type', kind)
        self.send_header('Content-Length', str(len(body)))
        for name, value in headers:
            self.send_header(name, value)
        self.end_headers()
        if self.command != 'HEAD':
            self.wfile.write(body)

    def body(self):
        return self.rfile.read(int(self.headers.get('Content-Length') or 0))

    def serve(self):
        host, url, raw = (self.headers.get('Host') or '').split(':')[0].lower(), urlsplit(self.path), self.body()
        if self.server.server_port == 8054:
            return self.control(raw)
        if host == 'github.com':
            return self.answer(200, (here / 'cloudflared.sh').read_bytes(), 'application/octet-stream')
        if host != 'api.cloudflare.com':
            return self.visit(host, raw)
        if url.path.startswith('/_machine/'):
            return self.machine(url.path[10:], raw)
        with lock:
            mode = state['mode']
            state['calls'].append(f'{self.command} {url.path}')
        if mode == 'silent':
            time.sleep(60)
            return None
        if mode:
            status, result = {'busy': 429, 'broken': 503, 'refuse': 403}[mode], 'no'
        else:
            with lock:
                status, result = api(self.command, url.path.removeprefix('/client/v4'), {name: values[0] for name, values in parse_qs(url.query).items()}, json.loads(raw or b'{}'), (self.headers.get('Authorization') or '').removeprefix('Bearer '))
        good = status < 300
        self.answer(status, json.dumps({'success': good, 'errors': [] if good else [{'code': 1000, 'message': result}], 'messages': [], 'result': result if good else None}).encode())

    do_GET = do_POST = do_PUT = do_PATCH = do_DELETE = do_HEAD = serve

    def control(self, raw):
        with lock:
            if self.command == 'POST':
                state.update(json.loads(raw))
            there = {**state, 'tunnels': {one: {**tunnel, 'status': tunnel_status(tunnel)} for one, tunnel in state['tunnels'].items()}}
            self.answer(200, json.dumps(there).encode())

    def visit(self, host, raw):
        if host == 'panel.test':
            return self.panel(raw)
        with lock:
            record = next((record for record in state['records'].values() if record['name'] == host and record['type'] == 'CNAME' and record['proxied']), None)
            tunnel = state['tunnels'].get((record or {}).get('content', '').removesuffix('.cfargotunnel.com'))
            if record is None:
                return self.answer(404, b'no such name', 'text/plain')
            if tunnel is None or tunnel_status(tunnel) != 'healthy':
                return self.answer(530, b'error code: 1033', 'text/plain')
            service = next(rule['service'] for rule in tunnel['ingress'] or [{'service': 'http_status:503'}] if rule.get('hostname', host) == host)
        if service.startswith('http_status:'):
            return self.answer(int(service[12:]), b'', 'text/plain')
        number, box = uuid.uuid4().hex, queue.Queue()
        answers[number] = box
        waiting.setdefault(tunnel['id'], queue.Queue()).put({'number': number, 'service': service, 'method': self.command, 'path': self.path, 'host': host, 'body': base64.b64encode(raw).decode()})
        try:
            got = box.get(timeout=20)
        except queue.Empty:
            return self.answer(524, b'no answer', 'text/plain')
        finally:
            answers.pop(number, None)
        return self.answer(*got)

    def panel(self, raw):
        """The panel with https, as a real one is: machine.sh lets the machine come this way."""
        there = http.client.HTTPConnection('panel', 80, timeout=30)
        there.request(self.command, self.path, raw, {name: value for name, value in self.headers.items() if name.lower() not in ('connection', 'content-length')} | {'Content-Length': str(len(raw))})
        got = there.getresponse()
        self.answer(got.status, got.read(), got.getheader('Content-Type') or 'text/plain')

    def machine(self, key, raw):
        with lock:
            tunnel = next((tunnel for tunnel in state['tunnels'].values() if key_of(tunnel) == key and not tunnel.get('deleted_at')), None)
        if tunnel is None:
            return self.answer(401, b'')
        if self.command == 'POST':
            box = answers.get(self.headers.get('X-Number'))
            box and box.put((int(self.headers['X-Status']), raw, self.headers['X-Kind']))
            return self.answer(200, b'')
        seen[tunnel['id']] = time.time()
        try:
            return self.answer(200, json.dumps(waiting.setdefault(tunnel['id'], queue.Queue()).get(timeout=2)).encode())
        except queue.Empty:
            return self.answer(204, b'')


class Server(ThreadingHTTPServer):
    daemon_threads = True

    def handle_error(self, *_):
        pass


if __name__ == '__main__':
    threading.Thread(target=Server(('', 8054), Handler).serve_forever, daemon=True).start()
    safe = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    safe.load_cert_chain(here / 'cert.pem', here / 'key.pem')
    server = Server(('', 443), Handler)
    server.socket = safe.wrap_socket(server.socket, server_side=True, do_handshake_on_connect=False)
    server.serve_forever()
