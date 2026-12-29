<?php

// Everything through the real panel, the real program on the node and a real Caddy, with the name server of dns.py, on servers of its own that are
// deleted again. Caddy makes its certificates with its own authority here, not with Let's Encrypt.
// php panel.php <folder> <address of the name server>
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Node\Program;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use WebDomains\Domain;
use WebDomains\Host;
use WebDomains\Keeper;
use WebDomains\Name;
use WebDomains\Rules;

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

$dns = $argv[2] ?? '';
$dns !== '' || exit("Start tests/up.sh first.\n");
if (Domain::query()->exists()) {
    exit("There are domains on this panel. The test needs one without.\n");
}
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$last = null;
$free = function (): void {
    // The limits of requests a minute are tested once; here they would only be in the way.
    foreach (['proxy-write', 'proxy-check', 'proxy-answers'] as $name) {
        foreach (User::query()->pluck('id') as $id) {
            Cache::forget($name.sha1((string) $id));
            Cache::forget($name.sha1((string) $id).':timer');
        }
    }
};
$send = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, $free): int {
    $free();
    $app->forgetScopedInstances();
    $request = Request::create($path, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $last = $kernel->handle($request);
    if ($last->getStatusCode() >= 500) {
        echo $last->getStatusCode(), " $method $path: ", substr($last->getContent(), 0, 700), "\n";
    }

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode($last->getContent(), true), $key);
};
/** As the page does: sends it, waits until the job has done its work, and asks how it stands. */
$do = function (?User $user, string $method, string $path, array $body = []) use ($send, $json, &$last): int {
    $code = $send($user, $method, $path, $body);
    if ($code < 300) {
        for ($end = microtime(true) + 60; microtime(true) < $end && Domain::query()->get()->contains(Keeper::isLooking(...)); usleep(100_000));
        $id = $json('id');
        if ($id !== null && preg_match('#^/api/client/servers/[^/]+/extensions/proxy#', $path, $found)) {
            $send($user, 'GET', $found[0]);
            $last->setContent(json_encode(collect($json('domains'))->firstWhere('id', $id)));
        }
    }

    return $code;
};
$until = function (callable $check, int $seconds = 25): bool {
    for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(300_000)) {
        if ($check()) {
            return true;
        }
    }

    return false;
};
$world = [];
$know = function (array $names) use (&$world, $dns): void {
    $world = array_filter(array_merge($world, $names), fn (?array $one): bool => $one !== null);
    Http::withBody(json_encode((object) $world))->post("http://$dns:8053/")->throw();
};
/** Settles it for sure, also when the schedule of the panel has it in its hands right now. */
$settle = function (int $id) use ($until): ?Domain {
    $until(function () use ($id): bool {
        $domain = Domain::query()->find($id);

        return $domain === null || app(Keeper::class)->settle($domain);
    });

    return Domain::query()->with('hosts')->find($id);
};
$state = fn (int $id): array => array_values((array) DB::table('proxy_domains')->where('id', $id)->first(['state', 'problem']));
/** What a visitor gets: status and body. */
$visit = function (string $name, array $more = []): array {
    $curl = curl_init("https://$name:8443/x?y=1");
    curl_setopt_array($curl, $more + [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 8, CURLOPT_RESOLVE => ["$name:8443:127.0.0.1"], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
    $answer = (string) curl_exec($curl);

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer];
};

$admin = User::query()->where('username', 'admin')->firstOrFail();
User::query()->where('username', 'like', 'webdom-%')->delete();
$person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "webdom-$name", 'email' => "webdom-$name@example.test", 'name_first' => 'Web', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
[$full, $viewer, $noPorts, $plain, $stranger, $second] = [$person('full'), $person('viewer'), $person('noports'), $person('plain'), $person('stranger'), $person('second')];
$egg = Egg::query()->where('name', 'Test game')->firstOrFail();
// Ports of its own, so that nobody else on a shared test panel takes them.
$node = Allocation::query()->where('ip', '127.0.0.1')->value('node_id');
Allocation::query()->where('notes', 'webdom test')->whereNull('server_id')->delete();
$spare = collect(range(59421, 59425))->map(fn (int $port): Allocation => Allocation::query()->forceCreate(['node_id' => $node, 'ip' => '127.0.0.1', 'port' => $port, 'notes' => 'webdom test']));
$make = fn (string $name, Allocation $at, User $owner): Server => app(CreatesServers::class)->create(['name' => $name, 'description' => '', 'owner_id' => $owner->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 128, 'swap' => 0, 'disk' => 100, 'io' => 500, 'cpu' => 50, 'database_limit' => 0, 'allocation_limit' => 3, 'backup_limit' => 0, 'allocation_id' => $at->id]);
$rulesBefore = Rules::now()->all;
$base = '/api/admin/extensions/proxy';
$here = '203.0.113.10';
$one = $two = $page = null;

try {
    [$one, $two] = [$make('Webdom one', $spare[0], $admin), $make('Webdom two', $spare[3], $second)];
    $is('installed', true, $until(fn (): bool => $one->fresh()->status === null && $two->fresh()->status === null, 90));
    Allocation::query()->whereKey([$spare[1]->id, $spare[2]->id])->update(['server_id' => $one->id]);
    Allocation::query()->whereKey($spare[4]->id)->update(['server_id' => $two->id]);
    foreach ([[$one, $full, ['allocation.read', 'ext.proxy.view', 'ext.proxy.update']], [$two, $full, ['allocation.read', 'ext.proxy.view', 'ext.proxy.update']], [$one, $viewer, ['ext.proxy.view']], [$one, $noPorts, ['ext.proxy.view', 'ext.proxy.update']], [$one, $plain, ['file.read', 'allocation.read']]] as [$server, $user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    }
    $s = "/api/client/servers/$one->uuid/extensions/proxy";
    $s2 = "/api/client/servers/$two->uuid/extensions/proxy";
    [$port, $other] = [$spare[1], $spare[2]];
    // A web page behind the port, as a map would be.
    file_put_contents('/tmp/webdom-page.php', '<?php header("X-Page: yes"); echo "hello ", $_SERVER["HTTP_HOST"], " ", $_SERVER["REQUEST_URI"], " auth=", isset($_SERVER["HTTP_AUTHORIZATION"]) ? "seen" : "none", " proto=", $_SERVER["HTTP_X_FORWARDED_PROTO"] ?? "";');
    $page = proc_open(['php', '-S', "127.0.0.1:$port->port", '/tmp/webdom-page.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);

    // Rights.
    foreach ([['GET', ''], ['GET', '/nodes'], ['PUT', '/rules'], ['GET', '/domains'], ['POST', '/domains/1/again'], ['DELETE', '/domains/1']] as [$method, $path]) {
        $is("nobody $method $path", 401, $send(null, $method, $base.$path));
        $is("person $method $path", 403, $send($full, $method, $base.$path));
    }
    foreach ([['GET', ''], ['POST', ''], ['PATCH', '/1'], ['DELETE', '/1'], ['POST', '/1/check'], ['GET', '/1/answers']] as [$method, $path]) {
        $is("nobody $method server$path", 401, $send(null, $method, $s.$path));
        $is("stranger $method server$path", 404, $send($stranger, $method, $s.$path));
        $is("without the right $method server$path", 403, $send($plain, $method, $s.$path));
        if ($path !== '/1/answers' && $method !== 'GET') {
            $is("only to see $method server$path", 403, $send($viewer, $method, $s.$path));
            $is("without ports $method server$path", 403, $send($noPorts, $method, $s.$path));
        }
    }

    // Settings.
    $rules = ['resolver' => $dns, 'addresses' => [$one->node_id => $here], 'limit' => 4, 'person_hour' => 100, 'person_day' => 1000, 'node_hour' => 100] + Rules::START;
    $is('save', 200, $send($admin, 'PUT', "$base/rules", $rules));
    $is('saved', [$dns, 4, [(string) $one->node_id => $here]], [$json('rules.resolver'), $json('rules.limit'), $json('rules.addresses')]);
    foreach (['limit' => -1, 'weekly' => 51, 'resolver' => 'dns.example.com', 'nodes' => [99999], 'eggs' => ['x'], 'addresses' => [1 => 'not an address'], 'blocked' => ['a b'], 'own' => [['name' => 'co.uk', 'open' => true]], 'open' => 'maybe', 'txt' => 'x', 'person_hour' => 0, 'node_hour' => 101] as $key => $value) {
        $is("bad $key", 422, $send($admin, 'PUT', "$base/rules", [$key => $value] + $rules));
    }
    $is('nodes', 200, $send($admin, 'GET', "$base/nodes"));
    $is('node works', [null, [$here], true], (function () use ($json, $one): array {
        $node = collect($json('nodes'))->firstWhere('id', $one->node_id);

        return [$node['why'], $node['addresses'], $node['internal']];
    })());

    // Names that are refused.
    $add = fn (string $name, array $more = [], ?User $as = null, ?string $at = null): int => $do($as ?? $full, 'POST', $at ?? $s, $more + ['name' => $name, 'allocation' => $port->id]);
    foreach (['*.shop.test' => 'wildcard', 'shop' => 'not_a_name', 'shop.test/map' => 'only_name', '10.0.0.1' => 'not_a_name', '{env.HOME}.test' => 'not_a_name', 'co.uk' => 'ending', 'pаypal.test' => 'mixed'] as $name => $why) {
        $is("add $name", [422, $why], [$add($name), $json('reason')]);
    }
    $is('nothing typed', 422, $add(''));
    $is('a list', 422, $send($full, 'POST', $s, ['name' => ['x'], 'allocation' => $port->id]));
    $is('port of somebody else', [422, 'allocation'], [$add('map.shop.test', ['allocation' => $spare[3]->id]), $json('reason')]);
    config(['app.url' => 'https://panel.shop.test']);
    $is('the panel', [422, 'kept'], [$add('panel.shop.test'), $json('reason')]);
    $is('below the panel', [422, 'kept'], [$add('x.panel.shop.test'), $json('reason')]);
    config(['app.url' => 'http://localhost']);
    $send($admin, 'PUT', "$base/rules", ['blocked' => ['bad.test', '*bank*'], 'own' => [['name' => 'owner.test', 'open' => false], ['name' => 'play.test', 'open' => true]]] + $rules);
    $own = WebDomains\Subdomains::isThere() ? 'own_subdomains' : 'own';
    foreach (['bad.test' => 'blocked', 'x.bad.test' => 'blocked', 'mybank24.test' => 'blocked', 'owner.test' => $own, 'x.owner.test' => $own, 'play.test' => $own, 'a.b.play.test' => 'own_deep', 'admin2.play.test' => 'reserved', 'ab.play.test' => 'reserved'] as $name => $why) {
        $is("add $name", [422, $why], [$add($name), $json('reason')]);
    }
    $is('nothing was made', 0, Domain::query()->count());

    /** Added first, pointed here afterwards: the change is the proof. */
    $new = function (string $name, array $more = [], ?string $at = null) use ($add, $know, $json, $settle, $here): int {
        $know([$name => null]);
        $add($name, $more, at: $at);
        $id = (int) $json('id');
        $know([$name => ['A' => [$here]]]);
        $settle($id);

        return $id;
    };

    // The job may come late: the record is set before it has looked even once. What counts is what the name led to when it was added.
    $bus = app(Illuminate\Contracts\Bus\Dispatcher::class);
    Illuminate\Support\Facades\Bus::fake([WebDomains\SettleDomain::class]);
    $know(['late.shop.test' => null]);
    $is('added while the queue is busy', 201, $send($full, 'POST', $s, ['name' => 'late.shop.test', 'allocation' => $port->id]));
    $late = (int) $json('id');
    Illuminate\Support\Facades\Bus::swap($bus);
    $know(['late.shop.test' => ['A' => [$here]]]);
    $row = $settle($late);
    $is('a late look still sees the change', ['points', null], [$row?->proof, $row?->needs]);
    $is('and it is taken away again', 202, $do($full, 'DELETE', "$s/$late"));

    // From nothing to a page with https.
    $know([]);
    $is('add', 201, $add('https://Map.Shop.test/'));
    $map = $json('id');
    $is('waits', ['map.shop.test', 'waiting', 'missing', null, [$here]], [$json('name'), $json('state'), $json('hosts.0.verdict'), $json('proof'), $json('wanted')]);
    $is('twice', [409, 'here'], [$add('map.shop.test'), $json('reason')]);
    $is('no name is kept without a proof', 0, Host::query()->count());
    $verdict = function (array $records) use ($know, $do, $full, $s, $map, $json): mixed {
        $know(['map.shop.test' => $records]);
        DB::table('proxy_domains')->update(['looked_at' => null]);
        $do($full, 'POST', "$s/$map/check");

        return $json('hosts.0.verdict');
    };
    $is('elsewhere', 'wrong', $verdict(['A' => ['198.51.100.7']]));
    $is('found', ['198.51.100.7'], $json('hosts.0.found'));
    $is('two places', 'extra', $verdict(['A' => [$here], 'AAAA' => ['2001:db8::99']]));
    $is('cloudflare', 'cdn', $verdict(['A' => ['104.21.3.4']]));
    $is('not spread', 'spreading', $verdict(['A' => [$here], 'old' => ['A' => ['198.51.100.7']]]));
    $is('silent', 'unknown', $verdict(['silent' => true]));
    $is('still nothing on the node', [], Program::of($one)->names());
    $is('right', 'right', $verdict(['A' => [$here]]));
    $is('proved', 'points', $json('proof'));
    $is('on', true, $until(function () use ($settle, $map): bool {
        return $settle($map)->state === 'on';
    }));
    [$status, $body] = $visit('map.shop.test');
    $is('page', [200, true], [$status, str_contains($body, 'hello map.shop.test:8443 /x?y=1') && str_contains($body, 'proto=https')]);
    $is('http leads to https', 308, (function (): int {
        $curl = curl_init('http://map.shop.test:8480/');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_RESOLVE => ['map.shop.test:8480:127.0.0.1']]);
        curl_exec($curl);

        return curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    })());
    $is('seen', 200, $send($viewer, 'GET', $s));
    $is('with a date', [true, true, [], null], [$json('domains.0.hosts.0.ready'), strtotime((string) $json('domains.0.hosts.0.until')) > time(), $json('allocations'), $json('domains.0.address')]);
    $is('answers', 'yes', $send($viewer, 'GET', "$s/$map/answers") === 200 ? $json('answers') : null);
    $is('of another server', 404, $do($full, 'POST', "$s2/$map/check"));
    $is('change of another server', 404, $do($full, 'PATCH', "$s2/$map", ['paused' => true]));
    $is('delete of another server', 404, $do($full, 'DELETE', "$s2/$map"));

    // Another port, where nothing answers.
    $is('other port', 200, $do($full, 'PATCH', "$s/$map", ['allocation' => $other->id]));
    $has = in_array('silent', WebDomains\Nodes::offers($one)['options'], true) && in_array('closed', WebDomains\Nodes::offers($one)['options'], true);
    $has || print "This program on the node has no pages of its own for visitors yet: not tried.\n";
    $is('nothing there', [502, $has], [($seen = $visit('map.shop.test', [CURLOPT_HTTPHEADER => ['Accept-Language: de-AT,de;q=0.9,en;q=0.5']]))[0], str_contains($seen[1], 'Das Programm hinter dieser Adresse antwortet nicht')]);
    $is('says so', 'nothing', $send($full, 'GET', "$s/$map/answers") === 200 ? $json('answers') : null);
    $is('port of another server', 422, $do($full, 'PATCH', "$s/$map", ['allocation' => $spare[4]->id]));
    $is('back', 200, $do($full, 'PATCH', "$s/$map", ['allocation' => $port->id]));

    // Password and headers.
    $is('password needed', 422, $do($full, 'PATCH', "$s/$map", ['user' => 'friends']));
    $is('short password', 422, $do($full, 'PATCH', "$s/$map", ['user' => 'friends', 'password' => 'short']));
    $is('long password', 422, $do($full, 'PATCH', "$s/$map", ['user' => 'friends', 'password' => str_repeat('ü', 40)]));
    $is('bad user', 422, $do($full, 'PATCH', "$s/$map", ['user' => 'a:b', 'password' => 'only-for-this-test']));
    $is('password', 200, $do($full, 'PATCH', "$s/$map", ['user' => 'friends', 'password' => 'only-for-this-test', 'headers' => ['X-Frame-Options' => 'DENY']]));
    $is('never sent back', [true, false, false], [$json('password'), str_contains($last->getContent(), 'only-for'), str_contains($last->getContent(), '$2y$')]);
    $is('asks', 401, $visit('map.shop.test')[0]);
    $is('wrong password', 401, $visit('map.shop.test', [CURLOPT_USERPWD => 'friends:wrong'])[0]);
    [$status, $body] = $visit('map.shop.test', [CURLOPT_USERPWD => 'friends:only-for-this-test']);
    $is('right password', [200, true, true], [$status, str_contains($body, 'auth=none'), stripos($body, 'x-frame-options: DENY') !== false]);
    $is('user again, password stays', 200, $do($full, 'PATCH', "$s/$map", ['user' => 'crew']));
    $is('new user', 200, $visit('map.shop.test', [CURLOPT_USERPWD => 'crew:only-for-this-test'])[0]);
    foreach ([['Connection' => 'close'], ['X-A' => "a\r\nB: c"], ['X-A' => '{env.HOME}'], ['X-A' => ' '], ['X-A' => "a\u{2028}b"], ['X-A' => "a\u{2029}b"], ['X A' => 'b'], ['X-A' => ['b']]] as $headers) {
        $is('header '.json_encode($headers), 422, $do($full, 'PATCH', "$s/$map", ['headers' => $headers]));
    }
    $is('password off', 200, $do($full, 'PATCH', "$s/$map", ['user' => null, 'headers' => []]));
    $is('open again', [200, false], [$visit('map.shop.test')[0], $json('password')]);

    // Pause.
    $is('pause', 'paused', $do($full, 'PATCH', "$s/$map", ['paused' => true]) === 200 ? $json('state') : null);
    $is('off', [$has ? 503 : 0, $has, false], [($seen = $visit('map.shop.test'))[0], str_contains($seen[1], 'This page is paused'), str_contains($seen[1], 'hello')]);
    $is('in another language', $has, str_contains($visit('map.shop.test', [CURLOPT_HTTPHEADER => ['Accept-Language: ar']])[1], 'dir="rtl"'));
    $asks = DB::table('proxy_asks')->count();
    $is('resume', 'on', $do($full, 'PATCH', "$s/$map", ['paused' => false]) === 200 ? $settle($map)->state : null);
    $is('no new certificate for that', $asks, DB::table('proxy_asks')->count());

    // Whose is it?
    $is('another server wants it', 201, $add('map.shop.test', ['allocation' => $spare[4]->id], at: $s2));
    $thief = $json('id');
    $is('and waits', ['waiting', 'taken'], $state($thief));
    $is('the first one keeps it', ['on', 200], [$settle($map)->state, $visit('map.shop.test')[0]]);
    $text = Domain::query()->find($thief)->text();
    $know(['_bloxent.map.shop.test' => ['TXT' => ['v=spf1', 'bloxent=wrong']]]);
    $is('a wrong text', ['waiting', 'taken'], [$settle($thief)->state, $state($thief)[1]]);
    $know(['_bloxent.map.shop.test' => ['TXT' => ['v=spf1', $text]]]);
    $settle($thief);
    $is('and the person is told', true, $until(fn (): bool => str_contains((string) shell_exec('cat /app/storage/logs/*.log'), 'The domain map.shop.test went to another server')));
    $is('the right text wins', ['on', 'taken'], [$settle($thief)->state, $state($map)[1]]);
    $is('nothing behind it there', 502, $visit('map.shop.test')[0]);
    $settle($map);
    $is('the old one does not come back', ['waiting', 'taken'], $state($map));
    $is('both prove it', ['taken', 'on'], (function () use ($know, $map, $thief, $text, $settle, $state): array {
        $know(['_bloxent.map.shop.test' => ['TXT' => [$text, Domain::query()->find($map)->text()]]]);
        $settle($map);

        return [$state($map)[1], $state($thief)[0]];
    })());
    $is('it goes', 202, $do($full, 'DELETE', "$s2/$thief"));
    $settle($map);
    $is('and is free again', 'on', $settle($map)->state);
    $know(['_bloxent.map.shop.test' => null]);

    // The record as it was called until 1.0.2.
    $is('asked for by its new name', ['_bloxent.map.shop.test', true], [Domain::query()->find($map)->record(), str_starts_with(Domain::query()->find($map)->text(), 'bloxent=')]);
    $is('somebody wants it again', 201, $add('map.shop.test', ['allocation' => $spare[4]->id], at: $s2));
    $thief = $json('id');
    $code = Domain::query()->find($thief)->code;
    $know(['_byteprint.map.shop.test' => ['TXT' => ["bloxent=$code", 'byteprint=wrong']]]);
    $is('old name and new text are not one record', ['waiting', 'taken'], [$settle($thief)->state, $state($thief)[1]]);
    $know(['_byteprint.map.shop.test' => ['TXT' => ["byteprint=$code"]]]);
    $settle($thief);
    $is('the record from before still proves it', ['on', 'txt', 'right'], [$settle($thief)->state, Domain::query()->find($thief)->proof, Domain::query()->find($thief)->look['text']]);
    $settle($map);
    $is('and keeps it', ['on', 'taken'], [$settle($thief)->state, $state($map)[1]]);
    $is('it goes too', 202, $do($full, 'DELETE', "$s2/$thief"));
    $know(['_byteprint.map.shop.test' => null]);
    $settle($map);
    // Somebody else had it for a while: that the domain leads here is not enough any more.
    $is('it has to be proven again', ['waiting', 'before'], [$settle($map)->state, Domain::query()->find($map)->needs]);
    $know(['_bloxent.map.shop.test' => ['TXT' => [Domain::query()->find($map)->text()]]]);
    $is('and is free once more', 'on', $settle($map)->state);
    $know(['_bloxent.map.shop.test' => null]);

    // www.
    $shop = $new('shop.test', ['www' => true]);
    $is('with www', 'points', Domain::query()->find($shop)?->proof);
    $is('without its record', ['on', false], [$settle($shop)->state, (bool) $settle($shop)->hosts->firstWhere('host', 'www.shop.test')?->ready]);
    $know(['www.shop.test' => ['CNAME' => ['shop.test']]]);
    $is('www by an alias', true, $until(fn (): bool => (bool) $settle($shop)->hosts->firstWhere('host', 'www.shop.test')?->ready));
    [$status, $body] = $visit('www.shop.test');
    $is('www leads on', [308, true], [$status, (bool) preg_match('#location: https://shop\.test(:8443)?/x\?y=1#i', $body)]);
    $is('www off', 200, $do($full, 'PATCH', "$s/$shop", ['www' => false]));
    $is('gone', [0, 200, 1], [$visit('www.shop.test')[0], $visit('shop.test')[0], Host::query()->where('domain_id', $shop)->count()]);
    $is('www again', 200, $do($full, 'PATCH', "$s/$shop", ['www' => true]));

    // A proxy in front needs the text.
    $know(['cdn.test' => ['A' => ['104.21.3.4']]]);
    $is('behind a proxy', 201, $add('cdn.test'));
    $cdn = $json('id');
    $is('waits for the text', ['waiting', null], $state($cdn));
    $know(['_bloxent.cdn.test' => ['TXT' => [Domain::query()->find($cdn)->text()]]]);
    $is('goes on with it', 'on', $settle($cdn)->state);
    $is('limit', [201, 422, 'limit'], [$add('four.test'), $add('five.test'), $json('reason')]);
    $four = Domain::query()->where('name', 'four.test')->value('id');

    // Names below a domain of the owner.
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'own' => [['name' => 'owner.test', 'open' => false], ['name' => 'play.test', 'open' => true]]] + $rules);
    $know(['fun.play.test' => ['A' => [$here]], 'x.owner.test' => ['A' => [$here]]]);
    $is('own open', [201, 'own'], [$add('fun.play.test', ['www' => true]), $json('proof')]);
    $fun = $json('id');
    $is('without www', false, $json('www'));
    $is('first come', [409, 'taken'], [$add('fun.play.test', ['allocation' => $spare[4]->id], at: $s2), $json('reason')]);
    $is('nothing stays of it', 0, Domain::query()->where('server_id', $two->id)->count());
    $is('own closed, for an administrator', [201, 'own'], [$add('x.owner.test', as: $admin), $json('proof')]);

    // Limits of certificates.
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'weekly' => 1] + $rules);
    $is('first certificate', true, in_array($state($new('a.many.test'))[0], ['on', 'starting'], true));
    $is('one too many', ['waiting', 'weekly'], $state($many = $new('b.many.test')));
    $asks = DB::table('proxy_asks')->where('owner_id', $admin->id)->where('at', '>', now()->subHour())->count();
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'person_hour' => $asks] + $rules);
    $settle($many);
    $is('too many of this person in an hour', ['waiting', 'person_full'], $state($many));
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'person_hour' => $asks + 1, 'person_day' => $asks] + $rules);
    $settle($many);
    $is('and in a day', ['waiting', 'person_full'], $state($many));
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'person_hour' => 100, 'person_day' => 100, 'node_hour' => $asks] + $rules);
    $settle($many);
    $is('and on this node', ['waiting', 'node_full'], $state($many));
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'person_hour' => $asks, 'person_day' => $asks] + $rules);
    $is('another person still may', true, in_array($state($free2 = $new('free.more.test', ['allocation' => $spare[4]->id], $s2))[0], ['on', 'starting'], true));
    $do($full, 'DELETE', "$s2/$free2");
    $send($admin, 'PUT', "$base/rules", ['limit' => 0] + $rules);

    // Whose is it, when a record alone does not say so?
    $needs = fn (int $id): array => [$state($id)[0], Domain::query()->find($id)?->proof, Domain::query()->find($id)?->needs];
    $know(['there.test' => ['A' => [$here]]]);
    $is('it led here already', [201, 'already', null], [$add('there.test'), $json('needs'), $json('proof')]);
    $there = $json('id');
    $settle($there);
    $is('and still waits', ['waiting', null, 'already'], $needs($there));
    $know(['_bloxent.there.test' => ['TXT' => [], 'old' => ['TXT' => [Domain::query()->find($there)->text()]]]]);
    $settle($there);
    $is('a text only a resolver knows is no proof', ['waiting', null, 'already'], $needs($there));
    $know(['_bloxent.there.test' => ['TXT' => [...array_map(fn (int $i): string => "something=$i".str_repeat('x', 40), range(1, 30)), Domain::query()->find($there)->text()]]]);
    $is('the text at its own name servers is one, also a long answer', ['on', 'txt'], [$settle($there)->state, Domain::query()->find($there)->proof]);
    $do($full, 'DELETE', "$s/$there");
    $know(['there.test' => null, '_bloxent.there.test' => null]);
    $after = $new('there.test', ['allocation' => $spare[4]->id], $s2);
    $is('somebody else after 30 days or less', ['waiting', null, 'before'], $needs($after));
    $do($full, 'DELETE', "$s2/$after");
    $after = $new('there.test');
    $is('the same person', ['on', 'points', null], [$settle($after)->state, ...array_slice($needs($after), 1)]);
    $do($full, 'DELETE', "$s/$after");
    DB::table('proxy_used')->update(['at' => now()->subDays(31)]);
    $after = $new('there.test', ['allocation' => $spare[4]->id], $s2);
    $is('somebody else after 31 days', ['on', 'points', null], [$settle($after)->state, ...array_slice($needs($after), 1)]);
    $do($full, 'DELETE', "$s2/$after");
    $know(['quiet.test' => ['silent' => true]]);
    $add('quiet.test');
    $quiet = $json('id');
    $know(['quiet.test' => ['A' => [$here]]]);
    $settle($quiet);
    $is('nobody could tell where it led', ['waiting', null, 'unsure'], $needs($quiet));
    $do($full, 'DELETE', "$s/$quiet");
    $add('one.wild.test');
    $wild = $json('id');
    $know(['*.wild.test' => ['A' => [$here]]]);
    $settle($wild);
    $is('a record for all names', ['waiting', null, 'unsure'], $needs($wild));
    $do($full, 'DELETE', "$s/$wild");
    $add('both.test');
    $first = $json('id');
    $add('both.test', ['allocation' => $spare[4]->id], at: $s2);
    $later = $json('id');
    $know(['both.test' => ['A' => [$here]]]);
    [$settle($first), $settle($later)];
    $is('two wait for the same change', [['waiting', null, 'several'], ['waiting', null, 'several']], [$needs($first), $needs($later)]);
    [$do($full, 'DELETE', "$s/$first"), $do($full, 'DELETE', "$s2/$later")];
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'txt' => true] + $rules);
    $always = $new('always.test');
    $is('the owner always asks', [['waiting', null, null], 'always'], [$needs($always), $send($full, 'GET', $s) === 200 ? collect($json('domains'))->firstWhere('id', $always)['needs'] : null]);
    $send($admin, 'PUT', "$base/rules", ['limit' => 0] + $rules);
    $do($full, 'DELETE', "$s/$always");

    // Below a domain of somebody else.
    $below = $new('sub.shop.test', ['allocation' => $spare[4]->id], $s2);
    $is('needs his word', ['waiting', null, '_bloxent.shop.test'], [$state($below)[0], Domain::query()->find($below)->proof, Domain::query()->find($below)->record()]);
    $is('is asked', [['id' => $below, 'shown' => 'sub.shop.test', 'server' => 'Webdom two', 'allowed' => false]], $send($full, 'GET', $s) === 200 ? collect($json('domains'))->firstWhere('id', $shop)['below'] : null);
    $is('nobody else may say it', [403, 404, 404, 422], [$send($viewer, 'PUT', "$s/$shop/below/$below", ['allow' => true]), $send($full, 'PUT', "$s2/$below/below/$below", ['allow' => true]), $send($full, 'PUT', "$s/$map/below/$shop", ['allow' => true]), $send($full, 'PUT', "$s/$shop/below/$below")]);
    $do($full, 'PUT', "$s/$shop/below/$below", ['allow' => true]);
    $is('allowed', ['on', 'holder'], [$settle($below)->state, Domain::query()->find($below)->proof]);
    $do($full, 'PUT', "$s/$shop/below/$below", ['allow' => false]);
    $settle($below);
    $is('taken back', ['waiting', null, 0], [$state($below)[0], Domain::query()->find($below)->proof, $visit('sub.shop.test')[0]]);
    $know(['_bloxent.sub.shop.test' => ['TXT' => [Domain::query()->find($below)->text()]]]);
    $settle($below);
    $is('a text below is not enough', 'waiting', $state($below)[0]);
    $know(['_bloxent.shop.test' => ['TXT' => [Domain::query()->find($below)->text()]]]);
    $is('the text at the domain is', ['on', 'txt'], [$settle($below)->state, Domain::query()->find($below)->proof]);
    $do($full, 'DELETE', "$s2/$below");
    $know(['_bloxent.shop.test' => null]);

    // No certificate: off the node, a rest, and only then again.
    $failing = $settle($map);
    Program::of($one)->removeName('map.shop.test');
    $failing->started_at = now()->subHour();
    $failing->setRelation('server', $one);
    (new ReflectionMethod(Keeper::class, 'readCertificates'))->invoke(app(Keeper::class), $failing, Program::of($one));
    $is('no certificate', ['problem', 'certificate'], $state($map));
    $is('an hour of rest', true, abs(Domain::query()->find($map)->due_at->diffInMinutes(now()->addHour())) < 2);
    $settle($map);
    $is('rests', [['problem', 'certificate'], 0], [$state($map), $visit('map.shop.test')[0]]);
    Cache::forget("proxy:again:$map");
    $is('a person may try', 'on', $do($full, 'POST', "$s/$map/check", ['again' => true]) === 200 ? $settle($map)->state : null);
    DB::table('proxy_domains')->where('id', $map)->update(['state' => 'problem', 'problem' => 'certificate']);
    $is('once an hour', [429, 'rest'], [$do($full, 'POST', "$s/$map/check", ['again' => true]), $json('reason')]);
    DB::table('proxy_domains')->where('id', $map)->update(['due_at' => now()->subMinute()]);
    $is('after the rest', 'on', $settle($map)->state);

    // The domain leads elsewhere.
    $know(['map.shop.test' => ['A' => ['198.51.100.7']]]);
    $is('stays for a while', ['on', true], [$settle($map)->state, Domain::query()->find($map)->astray_at !== null]);
    $know(['map.shop.test' => ['silent' => true]]);
    DB::table('proxy_domains')->where('id', $map)->update(['astray_at' => now()->subDays(4)]);
    $is('no answer is no reason', 'on', $settle($map)->state);
    $know(['map.shop.test' => ['A' => ['198.51.100.7']]]);
    $settle($map);
    $is('off after three days', [['problem', 'astray'], 0], [$state($map), $visit('map.shop.test')[0]]);
    $know(['map.shop.test' => ['A' => [$here]]]);
    $is('comes back', 'on', $settle($map)->state);
    DB::table('proxy_domains')->where('id', $shop)->update(['created_at' => now()->subYear(), 'astray_at' => now()->subDays(4)]);
    $know(['shop.test' => ['A' => ['198.51.100.7']]]);
    $settle($shop);
    $settle($shop);
    $is('one that only led here is nobody\'s then', [['problem', 'astray'], null, 0], [$state($shop), Domain::query()->find($shop)->proof, Host::query()->where('domain_id', $shop)->count()]);
    $know(['shop.test' => ['A' => [$here]]]);
    $is('and leads here again', ['on', 'points'], [$settle($shop)->state, Domain::query()->find($shop)->proof]);

    // The node lost a name, or has another port.
    Program::of($one)->removeName('map.shop.test');
    app(Keeper::class)->run(all: true, seconds: null);
    $is('repaired', 200, $visit('map.shop.test')[0]);
    Program::of($one)->setName('map.shop.test', $other->port);
    app(Keeper::class)->run(all: true, seconds: null);
    $is('port repaired', 200, $visit('map.shop.test')[0]);

    // Suspended.
    app(TogglesServerSuspension::class)->toggle($one->fresh());
    $is('suspended', [true, $has ? 503 : 0], [$until(fn (): bool => $settle($map)->state === 'suspended'), $visit('map.shop.test')[0]]);
    app(TogglesServerSuspension::class)->toggle($one->fresh(), 'unsuspend');
    $is('back again', true, $until(fn (): bool => $settle($map)->state === 'on'));

    // The port goes.
    $port->fresh()->update(['server_id' => null]);
    $is('port gone', [['problem', 'port'], 0], [(function () use ($settle, $state, $map): array {
        $settle($map);

        return $state($map);
    })(), $visit('map.shop.test')[0]]);
    $port->fresh()->update(['server_id' => $one->id]);
    $is('chosen again', 'on', $do($full, 'PATCH', "$s/$map", ['allocation' => $port->id]) === 200 ? $settle($map)->state : null);

    // The owner changes his mind.
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'blocked' => ['map.shop.test']] + $rules);
    $settle($map);
    $is('blocked later', [['problem', 'forbidden'], 0], [$state($map), $visit('map.shop.test')[0]]);
    $send($admin, 'PUT', "$base/rules", ['limit' => 0, 'open' => false] + $rules);
    $is('allowed again, although no new ones', ['on', 403], [$settle($map)->state, $add('new.test')]);
    $send($admin, 'PUT', "$base/rules", ['limit' => 0] + $rules);

    // Overview of the owner.
    $is('overview', 200, $send($admin, 'GET', "$base/domains", ['search' => 'MAP.shop']));
    $is('found', [1, 'map.shop.test', 'Webdom one', false], [$json('total'), $json('domains.0.name'), $json('domains.0.server'), str_contains($last->getContent(), '$2y$')]);
    $is('troubled', 200, $send($admin, 'GET', "$base/domains", ['troubled' => 1]));
    $is('page that is not there', 200, $send($admin, 'GET', "$base/domains", ['page' => 99]));
    $is('again', 200, $do($admin, 'POST', "$base/domains/$map/again"));
    $is('remove by the owner', [202, null], [$do($admin, 'DELETE', "$base/domains/$fun"), Domain::query()->find($fun)?->id]);
    $is('unproved for two weeks', null, (function () use ($four, $settle): ?Domain {
        // Its port is gone as well.
        $settle($four);
        DB::table('proxy_domains')->where('id', $four)->update(['created_at' => now()->subDays(15), 'allocation_id' => null]);

        return $settle($four);
    })());

    // What stays on a node without a row, after "forget it" or with an old state of the node. The name of another caller stays.
    $left = $new('left.test');
    $row = $settle($left);
    $is('on before it is forgotten', ['on', null], [$row?->state, $row?->reason ?? null]);
    Program::of($one)->setName('foreign.test', $port->port);
    $is('forgotten', 202, $send($admin, 'DELETE', "$base/domains/$left?force=1"));
    $is('still on the node', true, in_array('left.test', array_column(Program::of($one)->names(), 'name'), true));
    DB::table('proxy_placed')->where('host', 'left.test')->update(['at' => now()->subHour()]);
    app(Keeper::class)->run();
    $is('found and taken off', [false, true], [in_array('left.test', $names = array_column(Program::of($one)->names(), 'name'), true), in_array('foreign.test', $names, true)]);
    Program::of($one)->setName('left.test', $port->port);
    app(Keeper::class)->run(all: true, seconds: null);
    $is('also when an old state brings it back', [false, true], [in_array('left.test', $names = array_column(Program::of($one)->names(), 'name'), true), in_array('foreign.test', $names, true)]);
    Program::of($one)->removeName('foreign.test');

    // A job that comes after the extension was switched off.
    DB::table('extensions')->where('identifier', 'proxy')->update(['enabled' => false]);
    Program::of($one)->removeName('map.shop.test');
    DB::table('proxy_domains')->where('id', $map)->update(['done' => null]);
    (new WebDomains\SettleDomain($map))->handle(app(Keeper::class));
    app(Keeper::class)->run(all: true, seconds: null);
    $is('switches nothing on', false, in_array('map.shop.test', array_column(Program::of($one)->names(), 'name'), true));
    DB::table('extensions')->where('identifier', 'proxy')->update(['enabled' => true]);
    $is('and does when it is on again', 'on', $settle($map)->state);

    // Switched off, and on again.
    app(Keeper::class)->leave();
    $is('nothing stays on the node', [[], 0], [Program::of($one)->names(), Host::query()->whereNotNull('node_id')->count()]);
    $is('and a job on its way does nothing', false, app(Keeper::class)->settle(Domain::query()->firstOrFail()));
    Cache::forget(Keeper::LEFT);
    app(Keeper::class)->run(all: true, seconds: null);
    $is('all come back', 200, $visit('map.shop.test')[0]);

    // Removed while somebody else is at it: it stays removed.
    $busy = Domain::query()->findOrFail($cdn);
    DB::table('proxy_domains')->where('id', $cdn)->update(['state' => 'going', 'due_at' => now()]);
    (new ReflectionMethod(Keeper::class, 'finish'))->invoke(app(Keeper::class), $busy, 'on', null, 360);
    $is('removed stays removed', ['going', null], [$state($cdn)[0], $settle($cdn)?->id]);

    $is('looked at after it was taken away', true, app(Keeper::class)->settle($busy));

    // The server is deleted.
    $uuid = $one->uuid;
    app(DeletesServers::class)->delete($one->fresh());
    $is('server gone', true, $until(fn (): bool => Server::query()->whereKey($one->id)->doesntExist(), 60));
    $is('domains gone', true, $until(function (): bool {
        app(Keeper::class)->run(seconds: null);

        return Domain::query()->doesntExist() && Host::query()->doesntExist();
    }, 40));
    $ghost = (new Server)->forceFill(['uuid' => $uuid, 'node_id' => $two->node_id]);
    $is('and off the node', [[], 0], [Program::of($ghost)->names(), $visit('map.shop.test')[0]]);
    $one = null;

    // The log names nothing secret.
    $logged = ActivityLog::query()->where('event', 'like', '%proxy.%')->where('timestamp', '>', now()->subMinutes(30))->get();
    foreach (['server:proxy.create', 'server:proxy.update', 'server:proxy.pause', 'server:proxy.resume', 'server:proxy.lost', 'server:proxy.allow', 'server:proxy.disallow', 'server:proxy.delete', 'admin:proxy.settings', 'admin:proxy.delete'] as $event) {
        $is("logged $event", true, $logged->contains('event', $event));
    }
    $is('no password in the log', [false, false], [str_contains($logged->toJson(), 'only-for'), str_contains($logged->toJson(), '$2y')]);
} finally {
    $page && proc_terminate($page);
    @unlink('/tmp/webdom-page.php');
    foreach (Domain::query()->pluck('id') as $id) {
        DB::table('proxy_domains')->where('id', $id)->update(['state' => 'going']);
        $settle($id);
    }
    foreach (array_filter([$one, $two]) as $server) {
        app(DeletesServers::class)->delete($server->fresh());
    }
    $until(fn (): bool => Server::query()->where('name', 'like', 'Webdom %')->doesntExist(), 60) || print "The test servers are still there.\n";
    Allocation::query()->whereKey($spare->pluck('id'))->whereNull('server_id')->delete();
    Rules::save($rulesBefore);
    foreach (['proxy_asks', 'proxy_used', 'proxy_placed'] as $table) {
        DB::table($table)->where('host', 'like', '%.test')->delete();
    }
    User::query()->where('username', 'like', 'webdom-%')->delete();
}

echo "$asked questions, ", $wrong ? "$wrong wrong" : 'all right', "\n";
exit($wrong ? 1 : 0);
