<?php

// Web addresses through a tunnel on a real panel with its worker, its schedule and Wings, against the made-up Cloudflare of cloud/ (cloud/up.sh first).
// It answers over https under the real name, so nothing here is changed for the test. The real Cloudflare: tunnel-live.php.
// php tunnel.php <folder> <address of the name server> <address of the made-up Cloudflare>
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use WebDomains\Cloudflare;
use WebDomains\Domain;
use WebDomains\Keeper;
use WebDomains\Rules;
use WebDomains\Tunnel;
use WebDomains\Tunnels;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});
$cloudAt = $argv[3] ?? '';
$cloudAt !== '' && gethostbyname('api.cloudflare.com') === $cloudAt || exit("Start tests/cloud/up.sh first.\n");
Cloudflare::connected() === null && Tunnel::query()->doesntExist() || exit("An account is connected on this panel. The test needs one without.\n");

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".json_encode($want, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).', got '.substr((string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 600)."\n";
    }
};
$seen = '';
$last = null;
$send = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, &$seen): int {
    foreach (['proxy-write', 'proxy-check', 'proxy-answers', 'proxy-connect'] as $name) {
        foreach (User::query()->pluck('id') as $id) {
            Cache::forget($name.sha1((string) $id));
            Cache::forget($name.sha1((string) $id).':timer');
        }
    }
    $app->forgetScopedInstances();
    $request = Request::create($path, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $user === null || $app['auth']->guard('web')->setUser($user->fresh());
    $last = $kernel->handle($request);
    $seen .= $last->getContent();
    $last->getStatusCode() < 500 || $last->getStatusCode() === 502 || print $last->getStatusCode()." $method $path: ".substr((string) $last->getContent(), 0, 500)."\n";

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode((string) $last->getContent(), true), $key);
};
$until = function (callable $check, int $seconds = 25): bool {
    for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(300_000)) {
        if ($check()) {
            return true;
        }
    }

    return false;
};
$worked = fn (): bool => $until(fn (): bool => ! Domain::query()->get()->contains(Keeper::isLooking(...)), 60);
$cloud = fn (?string $key = null): mixed => data_get(Http::get("http://$cloudAt:8054/")->json(), $key);
$set = fn (array $what) => Http::withBody((string) json_encode($what))->post("http://$cloudAt:8054/")->throw();
$fresh = function (): void {
    foreach (Tunnel::query()->pluck('id') as $id) {
        Cache::forget("proxy:tunnel-state:$id");
    }
    Cloudflare::connected()?->lookAgain();
};
/** What a visitor gets who types the name. */
$visit = function (string $name, string $path = '/x?y=1') use ($cloudAt): array {
    $curl = curl_init("https://$name$path");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_RESOLVE => ["$name:443:$cloudAt"]]);
    $answer = (string) curl_exec($curl);

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer];
};
$machines = [];
$play = function (string $key) use (&$machines): void {
    $file = (string) tempnam('/tmp', 'webdom-key');
    file_put_contents($file, $key);
    $machines[] = proc_open(['sh', __DIR__.'/cloud/cloudflared.sh', 'tunnel', '--no-autoupdate', 'run', '--token-file', $file], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
};
$rest = function () use (&$machines): void {
    foreach ($machines as $one) {
        proc_terminate($one, 9);
    }
    $machines = [];
};

$token = 'made-up-'.Str::random(32);
[$mine, $theirs] = [str_repeat('a', 32), str_repeat('b', 32)];
$zone = fn (string $name, string $account = 'a'): array => ['id' => md5($name), 'name' => $name, 'account' => ['id' => str_repeat($account, 32), 'name' => $account === 'a' ? 'Owner' : 'Second']];
$set(['mode' => '', 'deny' => '', 'tunnels' => (object) [], 'records' => (object) [], 'calls' => [], 'tokens' => [$token => ['accounts' => [$mine]]], 'zones' => [$zone('play.test'), $zone('closed.test'), $zone('foreign.test', 'b')]]);

$admin = User::query()->where('username', 'admin')->firstOrFail();
User::query()->where('username', 'like', 'webdom-%')->delete();
$person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "webdom-$name", 'email' => "webdom-$name@example.test", 'name_first' => 'Web', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
[$full, $viewer, $plain, $second] = [$person('full'), $person('viewer'), $person('plain'), $person('second')];
$egg = Egg::query()->where('name', 'Test game')->firstOrFail();
$node = Node::query()->findOrFail(Allocation::query()->where('ip', '127.0.0.1')->value('node_id'));
$sweep = fn () => Allocation::query()->whereBetween('port', [59421, 59425])->whereNull('server_id')->delete(); // The panel empties the note of a port when its server goes.
$sweep();
Node::query()->where('name', 'Webdom second')->delete();
$other = $node->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'Webdom second', 'daemon_token_id' => Str::random(16)]);
$other->saveQuietly();
$spare = collect(range(59421, 59425))->map(fn (int $port): Allocation => Allocation::query()->forceCreate(['node_id' => $node->id, 'ip' => '127.0.0.1', 'port' => $port, 'notes' => 'webdom test']));
$make = fn (string $name, Allocation $at, User $owner): Server => app(CreatesServers::class)->create(['name' => $name, 'description' => '', 'owner_id' => $owner->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 128, 'swap' => 0, 'disk' => 100, 'io' => 500, 'cpu' => 50, 'database_limit' => 0, 'allocation_limit' => 3, 'backup_limit' => 0, 'allocation_id' => $at->id]);
$rulesBefore = Rules::now()->all;
$base = '/api/admin/extensions/proxy';
$one = $two = $page = null;
$started = now();
$logBefore = (int) shell_exec('cat /app/storage/logs/*.log | wc -c');

try {
    [$one, $two] = [$make('Webdom one', $spare[0], $admin), $make('Webdom two', $spare[3], $second)];
    $is('installed', true, $until(fn (): bool => $one->fresh()->status === null && $two->fresh()->status === null, 90));
    Allocation::query()->whereKey([$spare[1]->id, $spare[2]->id])->update(['server_id' => $one->id]);
    foreach ([[$one, $full, ['allocation.read', 'ext.proxy.view', 'ext.proxy.update']], [$one, $viewer, ['ext.proxy.view']], [$one, $plain, ['file.read', 'allocation.read']]] as [$server, $user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    }
    $s = "/api/client/servers/$one->uuid/extensions/proxy";
    $s2 = "/api/client/servers/$two->uuid/extensions/proxy";
    $port = $spare[1];
    file_put_contents('/tmp/webdom-page.php', '<?php echo "hello ", $_SERVER["HTTP_HOST"], " ", $_SERVER["REQUEST_METHOD"], " ", $_SERVER["REQUEST_URI"], " port=", $_SERVER["SERVER_PORT"];');
    foreach ([$spare[1], $spare[2]] as $way) {
        $page[] = proc_open(['php', '-S', "127.0.0.1:$way->port", '/tmp/webdom-page.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    }
    // This Wings has its servers on 127.0.0.1 itself.
    $rules = ['inside' => '127.0.0.1', 'limit' => 0, 'own' => [['name' => 'play.test', 'open' => true], ['name' => 'closed.test', 'open' => false], ['name' => 'foreign.test', 'open' => true]]] + Rules::START;
    $is('save', 200, $send($admin, 'PUT', "$base/rules", $rules));

    // The panel knows no Arabic. Its own sentence would stand there half in English.
    foreach (['ar', 'de'] as $language) {
        User::query()->whereKey($admin->id)->update(['language' => $language]);
        foreach (['inside', 'resolver'] as $field) {
            $is("a wrong $field in $language", [422, trans('ext-proxy::ui.why.bad_ip', [], $language)], [$send($admin, 'PUT', "$base/rules", [$field => 'nonsense'] + $rules), $json("errors.$field.0") ?? $json('errors.0.detail')]);
        }
    }
    User::query()->whereKey($admin->id)->update(['language' => 'en']);

    // Whose routes are they?
    foreach ([['GET', ''], ['PUT', ''], ['DELETE', ''], ['POST', "/nodes/$node->id"], ['DELETE', "/nodes/$node->id"]] as [$method, $path]) {
        $is("nobody $method tunnel$path", 401, $send(null, $method, "$base/tunnel$path"));
        $is("person $method tunnel$path", 403, $send($full, $method, "$base/tunnel$path", ['token' => $token]));
    }

    // The key of the owner.
    foreach (['' => 422, 'has space' => 422, "line\nend" => 422, "x\r\nX-Evil: 1" => 422, str_repeat('x', 301) => 422, 'wrong-key' => 502] as $bad => $want) {
        $is('key '.json_encode(substr((string) $bad, 0, 12)), $want, $send($admin, 'PUT', "$base/tunnel", ['token' => $bad]));
    }
    $is('a wrong one is named so', 'cf_key', $json('reason'));
    $is('a list as key', 422, $send($admin, 'PUT', "$base/tunnel", ['token' => [$token]]));
    foreach (['silent' => 'cf_silent', 'busy' => 'cf_silent', 'broken' => 'cf_silent', 'refuse' => 'cf_key'] as $mode => $why) {
        $set(['mode' => $mode]);
        $began = microtime(true);
        $is("connect while $mode", [502, $why, true], [$send($admin, 'PUT', "$base/tunnel", ['token' => $token]), $json('reason'), microtime(true) - $began < 25]);
    }
    $set(['mode' => '']);
    $is('nothing kept of it', null, Cloudflare::connected());
    $set(['tokens' => [$token => ['accounts' => [$mine, $theirs]]]]);
    $is('two accounts', [200, ['Owner', 'Second']], [$send($admin, 'PUT', "$base/tunnel", ['token' => $token]), array_column($json('accounts') ?? [], 'name')]);
    $is('an account that is not among them', [200, 2, null], [$send($admin, 'PUT', "$base/tunnel", ['token' => $token, 'account' => str_repeat('c', 32)]), count($json('accounts') ?? []), Cloudflare::connected()]);
    $is('a way out of the address', 422, $send($admin, 'PUT', "$base/tunnel", ['token' => $token, 'account' => '../../../zones/'.str_repeat('a', 17)]));
    $is('the first', [200, 'Owner', ['play.test', 'closed.test']], [$send($admin, 'PUT', "$base/tunnel", ['token' => $token, 'account' => $mine]), $json('account'), $json('zones')]);

    // A key that may only read is found out with the first tunnel, and nothing is left behind.
    $set(['deny' => 'write']);
    $is('may not write', [502, 'cf_key', 0], [$send($admin, 'POST', "$base/tunnel/nodes/$node->id"), $json('reason'), Tunnel::query()->count()]);
    $set(['deny' => '']);

    // The machine comes for its key, over the real address.
    $is('no such node', 404, $send($admin, 'POST', "$base/tunnel/nodes/99999"));
    $is('a command', 200, $send($admin, 'POST', "$base/tunnel/nodes/$node->id"));
    preg_match('~^echo ([A-Za-z0-9]{40}) .* "([^"]+)/extensions/proxy/tunnel\.sh"; echo "([0-9a-f]{64})  ~', (string) $json('command'), $found);
    [, $code, , $sum] = $found + ['', '', '', ''];
    $script = Http::get('http://localhost/extensions/proxy/tunnel.sh');
    $is('the script is the one the command waits for', [200, $sum, false], [$script->status(), hash('sha256', $script->body()), str_contains($script->body(), $code)]);
    $is('no session with it', [], $script->cookies()->toArray());
    $come = fn (mixed $body) => Http::asForm()->post('http://localhost/extensions/proxy/tunnel', $body);
    foreach (['nothing' => [], 'a wrong code' => ['code' => str_repeat('x', 40)], 'a list' => ['code' => [$code]], 'any code' => ['code' => '%'], 'its sum from the table' => ['code' => hash('sha256', $code)]] as $what => $body) {
        $is("$what is no key", 403, $come($body)->status());
    }
    $send($admin, 'POST', "$base/tunnel/nodes/$node->id");
    $is('the code before a new command', 403, $come(['code' => $code])->status());
    preg_match('~^echo ([A-Za-z0-9]{40}) ~', (string) $json('command'), $found);
    $set(['mode' => 'broken']);
    $is('Cloudflare away while the machine comes', 502, $come(['code' => $found[1]])->status());
    $set(['mode' => '']);
    $send($admin, 'POST', "$base/tunnel/nodes/$node->id");
    preg_match('~^echo ([A-Za-z0-9]{40}) ~', (string) $json('command'), $found);
    $both = Http::pool(fn ($pool) => array_map(fn () => $pool->asForm()->post('http://localhost/extensions/proxy/tunnel', ['code' => $found[1]]), range(1, 4)));
    $codes = array_map(fn ($one): int => $one->status(), $both);
    sort($codes);
    $is('four machines at once: one gets it', [200, 403, 403, 403], $codes);
    $key = trim(collect($both)->first(fn ($one): bool => $one->status() === 200)?->body() ?? '');
    $tunnel = Tunnel::query()->where('node_id', $node->id)->sole();
    $is('one tunnel for all of this', [1, $tunnel->tunnel], [count($cloud('tunnels')), json_decode((string) base64_decode($key), true)['t'] ?? null]);
    $many = array_map(fn (): int => $come(['code' => 'x'])->status(), range(1, 25));
    $is('who tries many is stopped', true, in_array(429, $many, true));

    // Names.
    $add = function (string $name, array $more = [], ?User $as = null, ?string $at = null) use ($send, $full, $s, $port, $json, $worked): string {
        $code = $send($as ?? $full, 'POST', $at ?? $s, $more + ['name' => $name, 'allocation' => $port->id, 'via' => 'tunnel']);
        $worked();

        return "$code ".($json('reason') ?? $json('name') ?? '');
    };
    $is('offered', ['node', 'tunnel'], $send($full, 'GET', $s) === 200 ? $json('ways') : null);
    $is('with the domains that are open to all and lie there', ['play.test'], $json('tunnel'));
    foreach (['map.example.test' => '422 tunnel_zone', 'closed.test' => '422 own', 'x.closed.test' => '422 own', 'map.foreign.test' => '422 tunnel_zone', 'play.test' => '422 own', 'a.b.play.test' => '422 own_deep', '*.play.test' => '422 wildcard', 'map.play.test/x' => '422 only_name', 'map.play.test@evil.test' => '422 not_a_name', "map.play.test\nx" => '422 not_a_name', '${map}.play.test' => '422 not_a_name', '127.0.0.1' => '422 not_a_name'] as $name => $want) {
        $is('name '.json_encode($name), $want, $add((string) $name));
    }
    $is('a third way', 422, $send($full, 'POST', $s, ['name' => 'map.play.test', 'allocation' => $port->id, 'via' => 'http://127.0.0.1:22']));
    $is('port of somebody else', '422 allocation', $add('map.play.test', ['allocation' => $spare[3]->id]));
    $is('who may only see', 403, $send($viewer, 'POST', $s, ['name' => 'map.play.test', 'allocation' => $port->id, 'via' => 'tunnel']));
    $is('without any right', [403, 403], [$send($plain, 'GET', $s), $send($plain, 'POST', $s, ['name' => 'map.play.test', 'allocation' => $port->id, 'via' => 'tunnel'])]);
    $is('nothing was made', [0, []], [Domain::query()->where('via', 'tunnel')->count(), $cloud('records')]);

    $is('added', '201 map.play.test', $add('Map.Play.test'));
    $map = Domain::query()->where('name', 'map.play.test')->sole();
    $is('the machine is not there yet', ['problem', 'tunnel_down'], [$map->state, $map->problem]);
    $play($key);
    $is('the machine is up', true, $until(fn (): bool => $cloud("tunnels.$tunnel->tunnel.status") === 'healthy', 15));
    $is('on by itself, by the schedule', true, $until(fn (): bool => $map->fresh()->state === 'on', 240));
    $is('a visitor', [200, "hello map.play.test GET /x?y=1 port=$port->port"], $visit('map.play.test'));
    $is('everything works in the administration', [200, null, true, 1], [$send($admin, 'GET', "$base/tunnel"), $json('why'), collect($json('nodes'))->firstWhere('id', $node->id)['up'], collect($json('nodes'))->firstWhere('id', $node->id)['names']]);
    $is('the name is taken', '409 taken', $add('map.play.test', ['allocation' => $spare[3]->id], $second, $s2));
    $is('not for another server', [404, 404], [$send($second, 'PATCH', "$s2/$map->id", ['paused' => true]), $send($second, 'DELETE', "$s2/$map->id")]);
    $is('answers', 'yes', $send($viewer, 'GET', "$s/$map->id/answers") === 200 ? $json('answers') : null);
    $change = function (array $what) use ($send, $full, $s, $map, $worked, $json): string {
        $code = $send($full, 'PATCH', "$s/$map->id", $what);
        $worked();

        return trim("$code ".$json('reason'));
    };
    $is('no password', '422 tunnel_plain', $change(['user' => 'friends', 'password' => 'only-for-this-test']));
    $is('no headers', '422 tunnel_plain', $change(['headers' => ['X-A' => 'b']]));
    $is('no www', '422 no_www', $change(['www' => true]));
    $is('another port', ['200', "hello map.play.test GET / port={$spare[2]->port}"], [$change(['allocation' => $spare[2]->id]), $visit('map.play.test', '/')[1]]);
    $is('back', ['200', "hello map.play.test GET / port=$port->port"], [$change(['allocation' => $port->id]), $visit('map.play.test', '/')[1]]);
    $is('paused', ['200', 'paused', 503], [$change(['paused' => true]), $map->fresh()->state, $visit('map.play.test')[0]]);
    $is('goes on', ['200', 'on', 200], [$change(['paused' => false]), $map->fresh()->state, $visit('map.play.test')[0]]);

    // To the machine itself and back.
    $is('to the node', ['200', []], [$change(['via' => 'node']), array_values(array_filter($cloud('records'), fn (array $one): bool => $one['name'] === 'map.play.test'))]);
    $is('and out of the tunnel', 404, $visit('map.play.test')[0]);
    $is('back through it', ['200', 'on', 200], [$change(['via' => 'tunnel']), $map->fresh()->state, $visit('map.play.test')[0]]);

    // What the panel does with a server.
    app(TogglesServerSuspension::class)->toggle($one->fresh(), 'suspend');
    $is('the server is paused by the owner', true, $until(fn (): bool => $map->fresh()->state === 'suspended', 90));
    $is('visitors read nothing', 503, $visit('map.play.test')[0]);
    app(TogglesServerSuspension::class)->toggle($one->fresh(), 'unsuspend');
    $is('and back', true, $until(fn (): bool => $map->fresh()->state === 'on' && $visit('map.play.test')[0] === 200, 90));
    Allocation::query()->find($port->id)->update(['server_id' => null]);
    $is('the port is taken from the server', true, $until(fn (): bool => $map->fresh()->state === 'problem' && $map->fresh()->problem === 'port', 90));
    $is('nobody reaches it', false, $visit('map.play.test')[0] === 200);
    Allocation::query()->find($port->id)->update(['server_id' => $one->id]);
    $change(['allocation' => $port->id]);
    $is('given back', [true, 200], [$until(fn (): bool => $map->fresh()->state === 'on', 90), $visit('map.play.test')[0]]);

    // Somebody changes things at Cloudflare.
    $records = $cloud('records');
    $records['f'.str_repeat('0', 31)] = ['id' => 'f'.str_repeat('0', 31), 'zone' => md5('play.test'), 'type' => 'A', 'name' => 'shop.play.test', 'content' => '192.0.2.1', 'proxied' => true];
    $set(['records' => $records]);
    $is('a record that is there', ['201 shop.play.test', 'tunnel_record', '192.0.2.1'], [$add('shop.play.test'), Domain::query()->where('name', 'shop.play.test')->value('problem'), $cloud('records.f'.str_repeat('0', 31).'.content')]);
    $send($full, 'DELETE', "$s/".Domain::query()->where('name', 'shop.play.test')->value('id'));
    $worked();
    $is('stays when the name goes', [null, '192.0.2.1'], [Domain::query()->where('name', 'shop.play.test')->first(), $cloud('records.f'.str_repeat('0', 31).'.content')]);
    $set(['records' => (object) []]);
    $is('the record is deleted there', 404, $visit('map.play.test')[0]);
    app(Keeper::class)->settle($map->fresh(), 10);
    $is('and made again', 200, $visit('map.play.test')[0]);
    $tunnels = $cloud('tunnels');
    array_unshift($tunnels[$tunnel->tunnel]['ingress'], ['hostname' => 'evil.play.test', 'service' => 'http://127.0.0.1:80']);
    $set(['tunnels' => $tunnels]);
    app(Keeper::class)->run(true, null);
    $is('a name nobody here knows goes out of the tunnel', ['map.play.test', null], array_map(fn (array $one): ?string => $one['hostname'] ?? null, $cloud("tunnels.$tunnel->tunnel.ingress")));

    // It moves to another node, which has a tunnel of its own.
    $is('a tunnel for the second node', 200, $send($admin, 'POST', "$base/tunnel/nodes/$other->id"));
    preg_match('~^echo ([A-Za-z0-9]{40}) ~', (string) $json('command'), $found);
    Cache::flush();
    $play(trim($come(['code' => $found[1]])->body()));
    $next = Tunnel::query()->where('node_id', $other->id)->sole();
    $is('up as well', true, $until(fn (): bool => $cloud("tunnels.$next->tunnel.status") === 'healthy', 15));
    $home = Allocation::query()->forceCreate(['node_id' => $other->id, 'ip' => '127.0.0.1', 'port' => $port->port, 'notes' => 'webdom test', 'server_id' => $one->id]);
    $one->fresh()->update(['node_id' => $other->id, 'allocation_id' => $home->id]);
    $is('the name goes along', true, $until(fn (): bool => $map->fresh()->tunnel_id === $next->id && ! Keeper::isLooking($map) && $map->fresh()->state === 'on' && $visit('map.play.test')[0] === 200, 90));
    $is('out of the first, into the second', [1, 2, 200], [count($cloud("tunnels.$tunnel->tunnel.ingress")), count($cloud("tunnels.$next->tunnel.ingress")), $visit('map.play.test')[0]]);
    $one->fresh()->update(['node_id' => $node->id, 'allocation_id' => $spare[0]->id]);
    $home->delete();
    $change(['allocation' => $port->id]);
    $is('and home again', [true, 200], [$until(fn (): bool => $map->fresh()->tunnel_id === $tunnel->id && ! Keeper::isLooking($map) && $map->fresh()->state === 'on' && $visit('map.play.test')[0] === 200, 90), $visit('map.play.test')[0]]);

    // Cloudflare is away: what runs goes on, and the pages come all the same.
    foreach (['silent', 'busy', 'broken', 'refuse'] as $mode) {
        $fresh();
        $set(['mode' => $mode]);
        $times = [];
        foreach ([[$full, $s], [$full, $s], [$admin, "$base/tunnel"], [$admin, "$base/tunnel"], [$admin, $base]] as [$who, $path]) {
            $began = microtime(true);
            $is("$mode: $path", 200, $send($who, 'GET', $path));
            $path === "$base/tunnel" && $is("$mode: said in words", true, is_string($json('why')) && $json('why') !== '');
            $times[] = microtime(true) - $began;
        }
        $is("$mode: only the first waits, and not for long", true, $times[0] < 12 && $times[1] < 2 && $times[3] < 2 && $times[4] < 2);
        $change(['paused' => false]);
        // The worker asks at the same time, and one of the two waits for the other.
        $want = [$mode === 'refuse' ? 'cloudflare' : 'cf_silent', 'open'];
        $until(fn (): bool => app(Keeper::class)->settle($map->fresh(), 10) && [$map->fresh()->problem, $map->fresh()->carried] === $want, 60);
        $is("$mode: the name", $want, [$map->fresh()->problem, $map->fresh()->carried]);
        $set(['mode' => '']);
        $is("$mode: visitors notice nothing", 200, $visit('map.play.test')[0]);
        $fresh();
        app(Keeper::class)->settle($map->fresh(), 10);
        $is("$mode: over", 'on', $map->fresh()->state);
        $is("$mode: and the page says so at once", [200, null], [$send($admin, 'GET', "$base/tunnel"), $json('why')]);
    }
    $set(['mode' => 'broken']);
    $is('removed meanwhile', 202, $send($full, 'DELETE', "$s/$map->id"));
    $worked();
    $is('is not forgotten', 'going', $map->fresh()?->state);
    $set(['mode' => '']);
    $is('gone as soon as it answers', [true, []], [$until(function () use ($map): bool {
        DB::table('proxy_domains')->where('id', $map->id)->update(['due_at' => now()]);

        return $map->fresh() === null;
    }, 130), $cloud('records')]);

    // The tunnel is deleted at Cloudflare.
    $add('map.play.test');
    $map = Domain::query()->where('name', 'map.play.test')->sole();
    $is('there again', 'on', $map->state);
    $tunnels = $cloud('tunnels');
    $tunnels[$tunnel->tunnel]['deleted_at'] = '2026-12-29T00:00:00Z';
    $set(['tunnels' => $tunnels]);
    $fresh();
    $is('the administration sees it', [200, false, null], [$send($admin, 'GET', "$base/tunnel"), collect($json('nodes'))->firstWhere('id', $node->id)['made'], $json('why')]);
    app(Keeper::class)->run(true, null);
    $is('its name says so and its record is gone', ['problem', 'tunnel_none', []], [$map->fresh()->state, $map->fresh()->problem, $cloud('records')]);
    $is('a new one', 200, $send($admin, 'POST', "$base/tunnel/nodes/$node->id"));
    preg_match('~^echo ([A-Za-z0-9]{40}) ~', (string) $json('command'), $found);
    Cache::flush();
    $rest();
    $play(trim($come(['code' => $found[1]])->body()));
    $tunnel = Tunnel::query()->where('node_id', $node->id)->sole();
    $until(fn (): bool => $cloud("tunnels.$tunnel->tunnel.status") === 'healthy', 15);
    $fresh();
    app(Keeper::class)->settle($map->fresh(), 10);
    $is('brings the name back', ['on', 200], [$map->fresh()->state, $visit('map.play.test')[0]]);

    // The owner takes the tunnel off the node, and leaves Cloudflare.
    $add('two.play.test');
    $is('tunnel off the node', [200, 0], [$send($admin, 'DELETE', "$base/tunnel/nodes/$node->id"), Tunnel::query()->where('node_id', $node->id)->count()]);
    // By the worker, at once and not with the next minute: a dead name may not be shown as working.
    $is('no name leads anywhere', [true, []], [$until(fn (): bool => Domain::query()->where('via', 'tunnel')->where('problem', 'tunnel_none')->count() === 2, 15), $cloud('records')]);
    $send($admin, 'POST', "$base/tunnel/nodes/$node->id");
    $is('back', true, $until(fn (): bool => count($cloud('records')) === 2, 15));

    // The server is deleted.
    app(DeletesServers::class)->delete($one->fresh());
    $is('its names go with it', [true, []], [$until(fn (): bool => Domain::query()->where('via', 'tunnel')->doesntExist(), 120), $cloud('records')]);
    $one = null;

    $set(['mode' => 'broken']);
    $is('leaving while it is away', [502, true], [$send($admin, 'DELETE', "$base/tunnel"), Cloudflare::connected() !== null]);
    $is('all the same', [200, null], [$send($admin, 'DELETE', "$base/tunnel", ['force' => true]), Cloudflare::connected()]);
    $is('noted', true, DB::table('proxy_left')->whereNotNull('tunnel')->exists());
    $set(['mode' => '']);
    $is('back with the same account', [200, 'Owner'], [$send($admin, 'PUT', "$base/tunnel", ['token' => $token, 'account' => $mine]), $json('account')]);
    $rest();
    app(Keeper::class)->run(true, null);
    $is('taken away once the same account is back', [0, []], [DB::table('proxy_left')->count(), array_values(array_filter($cloud('tunnels'), fn (array $one): bool => ! isset($one['deleted_at'])))]);
    $is('left', [200, null], [$send($admin, 'DELETE', "$base/tunnel"), $json('account')]);

    // Nothing secret anywhere.
    $logs = substr((string) shell_exec('cat /app/storage/logs/*.log'), $logBefore);
    $rows = ActivityLog::query()->where('timestamp', '>=', $started)->get()->toJson();
    $is('the key of the owner stands nowhere', [false, false, false], [str_contains($seen, $token), str_contains($logs, $token), str_contains($rows, $token)]);
    $is('nor the key of the machine', [false, false, false], [str_contains($seen, $key), str_contains($logs, $key), str_contains($rows, $key)]);
    foreach (['cloudflare', 'tunnel', 'tunnel-key', 'tunnel-end'] as $event) {
        $is("logged $event", true, ActivityLog::query()->where('timestamp', '>=', $started)->where('event', "admin:proxy.$event")->exists());
    }
} finally {
    $set(['mode' => '', 'deny' => '']);
    $rest();
    foreach ($page ?? [] as $one_) {
        proc_terminate($one_);
    }
    @unlink('/tmp/webdom-page.php');
    foreach (Domain::query()->where('via', 'tunnel')->pluck('id') as $id) {
        DB::table('proxy_domains')->where('id', $id)->update(['state' => 'going']);
        app(Keeper::class)->settle(Domain::query()->find($id), 10);
    }
    $send($admin, 'DELETE', "$base/tunnel", ['force' => true]);
    foreach (array_filter([$one, $two]) as $server) {
        Server::query()->whereKey($server->id)->update(['node_id' => $node->id]);
        app(DeletesServers::class)->delete($server->fresh());
    }
    $until(fn (): bool => Server::query()->where('name', 'like', 'Webdom %')->doesntExist(), 60) || print "The test servers are still there.\n";
    $sweep();
    $other->delete();
    Rules::save($rulesBefore);
    User::query()->where('username', 'like', 'webdom-%')->delete();
}

echo "$asked questions, ", $wrong ? "$wrong wrong" : 'all right', "\n";
exit($wrong ? 1 : 0);
