<?php

// Web addresses through a tunnel, against a Cloudflare of our own in memory that answers as its documentation says.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use WebDomains\Domain;
use WebDomains\Keeper;
use WebDomains\Rules;
use WebDomains\Tunnel;
use WebDomains\Tunnels;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
require __DIR__.'/world.php';

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".json_encode($want, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).', got '.substr((string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500)."\n";
    }
};
Notification::fake();
$app->instance('request', Illuminate\Http\Request::create('http://panel.test'));
const KEY = 'secret-key-of-the-owner';
const TUNNEL_KEY = 'eyJ0dW5uZWwiOiJrZXkifQ==';
$account = str_repeat('a', 32);
$cloud = (object) ['zones' => [['id' => str_repeat('1', 32), 'name' => 'play.test', 'account' => ['id' => $account, 'name' => 'Owner']], ['id' => str_repeat('2', 32), 'name' => 'else.test', 'account' => ['id' => $account, 'name' => 'Owner']]], 'tunnels' => [], 'records' => [], 'down' => false, 'calls' => [], 'told' => []];
Http::fake(function (Sent $sent) use ($cloud) {
    $path = (string) parse_url($sent->url(), PHP_URL_PATH);
    parse_str((string) parse_url($sent->url(), PHP_URL_QUERY), $query);
    $cloud->calls[] = $sent->method()." $path";
    $good = fn (mixed $result) => Http::response(['success' => true, 'errors' => [], 'messages' => [], 'result' => $result]);
    $bad = fn (int $status, string $text = 'no') => Http::response(['success' => false, 'errors' => [['code' => 1, 'message' => $text]], 'messages' => [], 'result' => null], $status);
    if (parse_url($sent->url(), PHP_URL_HOST) !== 'api.cloudflare.com') {
        return Http::response('', 500);
    }
    if ($cloud->down) {
        return $bad(503);
    }
    if ($sent->header('Authorization') !== ['Bearer '.KEY]) {
        return $bad(403, 'Invalid access token');
    }
    $body = $sent->method() === 'GET' ? [] : (array) $sent->data();
    if ($path === '/client/v4/zones') {
        return $good($cloud->zones);
    }
    if (preg_match('~^/client/v4/zones/(\w+)/dns_records(?:/(\w+))?$~', $path, $found)) {
        $id = $found[2] ?? null;

        return match ($sent->method()) {
            'GET' => $id !== null ? (isset($cloud->records[$id]) ? $good($cloud->records[$id]) : $bad(404)) : $good(array_values(array_filter($cloud->records, fn (array $one): bool => $one['zone'] === $found[1] && (! isset($query['name_exact']) || $one['name'] === $query['name_exact'])))),
            'POST' => $good($cloud->records[$new = md5((string) count($cloud->calls))] = ['id' => $new, 'zone' => $found[1]] + $body),
            'PATCH' => isset($cloud->records[$id]) ? $good($cloud->records[$id] = $body + $cloud->records[$id]) : $bad(404),
            'DELETE' => isset($cloud->records[$id]) ? (function () use ($cloud, $id, $good) { unset($cloud->records[$id]); return $good(['id' => $id]); })() : $bad(404),
        };
    }
    if (preg_match('~^/client/v4/accounts/a{32}/cfd_tunnel(?:/([\w-]{36})(?:/(\w+))?)?$~', $path, $found)) {
        [$id, $part] = [$found[1] ?? null, $found[2] ?? null];
        if ($id === null) {
            if ($sent->method() === 'GET') {
                return $good(array_values($cloud->tunnels));
            }
            $new = (string) Illuminate\Support\Str::uuid();

            return $good($cloud->tunnels[$new] = ['id' => $new, 'status' => 'inactive', 'ingress' => []] + $body);
        }
        if (! isset($cloud->tunnels[$id])) {
            return $bad(404);
        }
        if ($part === 'configurations' && $sent->method() === 'GET') {
            return $good(['config' => ['ingress' => $cloud->tunnels[$id]['ingress']]]);
        }
        if ($part === 'configurations') {
            $cloud->told[] = [$id, $body['config']['ingress'][0]['service']];
            $cloud->tunnels[$id]['ingress'] = $body['config']['ingress'];

            return $good([]);
        }
        if ($part === 'connections') {
            $cloud->tunnels[$id]['status'] = 'down';

            return $good(null);
        }
        if ($part === 'token') {
            return $good(TUNNEL_KEY);
        }
        if ($sent->method() === 'DELETE') {
            if (in_array($cloud->tunnels[$id]['status'], ['healthy', 'degraded'], true)) {
                return $bad(400, 'has active connections');
            }
            unset($cloud->tunnels[$id]);

            return $good(null);
        }

        return $good($cloud->tunnels[$id]);
    }

    return $bad(400, 'no such route');
});

$w = new World($app, $kernel);
Rules::save(['own' => [['name' => 'play.test', 'open' => true], ['name' => 'else.test', 'open' => false], ['name' => 'deep.else.test', 'open' => true], ['name' => 'away.test', 'open' => true]], 'limit' => 0] + Rules::now()->all);
$admin = '/api/admin/extensions/proxy';
$own = "/api/client/servers/{$w->server->uuid}/extensions/proxy";
$data = fn ($answer): mixed => json_decode((string) $answer->getContent(), true);
$tell = fn ($answer): string => $answer->getStatusCode().' '.($data($answer)['reason'] ?? '');
$root = fn (string $method, string $path, array $body = []) => $w->ask($w->root, $method, $path, $body);
$ask = fn (string $method, string $path = '', array $body = []) => $w->ask($w->owner, $method, $own.$path, $body);
$names = fn (Tunnel $tunnel): array => array_map(fn (array $one): string => ($one['hostname'] ?? '*').' '.$one['service'], $cloud->tunnels[$tunnel->tunnel]['ingress']);

// The key of the owner.
$is('not for customers', 403, $w->ask($w->owner, 'PUT', "$admin/tunnel", ['token' => KEY])->getStatusCode());
$is('nothing yet', null, $data($root('GET', "$admin/tunnel"))['account']);
config()->set('app.url', 'https://panel.test');
$is('no tunnel without a key', '409 tunnel_none', $tell($root('POST', "$admin/tunnel/nodes/{$w->node->id}")));
$is('a wrong key', '502 cf_key', $tell($root('PUT', "$admin/tunnel", ['token' => 'wrong'])));
$is('and it is not kept', null, (new ExtensionSettings('proxy'))->get('cloudflare_token'));
$cloud->zones[1]['account'] = ['id' => str_repeat('b', 32), 'name' => 'Second'];
$is('two accounts: which one', ['Owner', 'Second'], array_column($data($root('PUT', "$admin/tunnel", ['token' => KEY]))['accounts'], 'name'));
$cloud->zones[1]['account'] = $cloud->zones[0]['account'];
$answer = $root('PUT', "$admin/tunnel", ['token' => KEY]);
$is('connected', [200, 'Owner', ['play.test', 'else.test']], [$answer->getStatusCode(), $data($answer)['account'], $data($answer)['zones']]);
$row = DB::table('extension_settings')->where('key', 'cloudflare_token')->first();
$is('kept encrypted', [true, false], [(bool) $row->is_secret, str_contains((string) $row->value, KEY)]);
$is('never shown again', false, str_contains($answer->getContent().$root('GET', "$admin/tunnel")->getContent().$root('GET', $admin)->getContent().json_encode(ActivityLog::query()->get()), KEY));

// Before the node has a tunnel.
$first = $w->server->allocation_id;
$is('no tunnel at this node', '422 tunnel_none', $tell($ask('POST', '', ['name' => 'map.play.test', 'allocation' => $first, 'via' => 'tunnel'])));
$is('the page does not offer it', [], $data($ask('GET'))['ways']);

// Without https nobody gets a command that root is to run.
config()->set('app.url', 'http://panel.test');
$is('no command without https', ['409 tunnel_https', 0], [$tell($root('POST', "$admin/tunnel/nodes/{$w->node->id}")), Tunnel::query()->count()]);
config()->set('app.url', 'http://localhost:8080');
$is('the machine itself is no way', 1, preg_match('~curl -fsSL -o "\$d/s" "http://localhost:8080/~', $data($root('POST', "$admin/tunnel/nodes/{$w->node->id}"))['command'] ?? ''));
config()->set('app.url', 'http://localhost.evil.test');
$is('a name that only looks like it', '409 tunnel_https', $tell($root('POST', "$admin/tunnel/nodes/{$w->node->id}")));
config()->set('app.url', 'https://panel.test');
$away = $data($root('GET', "$admin/tunnel"))['remove'];
$is('taking it off needs no download', [false, false, true], [str_contains($away, 'http'), str_contains($away, 'curl'), str_starts_with($away, "sudo sh -c '")]);

// One for the node, and the machine that comes with a code.
$command = $data($root('POST', "$admin/tunnel/nodes/{$w->node->id}"));
$tunnel = Tunnel::query()->sole();
$is('made at Cloudflare, set from here', ['cloudflare'], array_column($cloud->tunnels, 'config_src'));
$is('one command', 1, preg_match('~^echo ([A-Za-z0-9]{40}) \| sudo sh -c \'set -e; .*curl -fsSL --proto =https --proto-redir =https -o "\$d/s" "https://panel\.test/extensions/proxy/tunnel\.sh"; .*\'$~', $command['command'], $code));
// As root of the machine runs it, with a curl that gives the script or another one. There is no systemd here, so the real one stops at once.
@mkdir('/tmp/bin');
file_put_contents('/tmp/bin/curl', "#!/bin/sh\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = -o ] && cp /tmp/given \"\$2\"; shift; done\n");
chmod('/tmp/bin/curl', 0755);
$start = function (string $script) use ($command): string {
    file_put_contents('/tmp/given', $script);
    exec('PATH="/tmp/bin:$PATH" sh -c '.escapeshellarg(str_replace('| sudo sh', '| sh', $command['command'])).' 2>&1', $said);

    return implode(' ', $said);
};
$folders = glob('/tmp/tmp.*');
$is('the script of the panel is run', 'This machine has no systemd, so nothing was changed.', $start($w->ask(null, 'GET', '/extensions/proxy/tunnel.sh')->getContent()));
$is('another one is not', [true, false], [str_contains($said = $start("echo HURT\n"), 'Nothing was run.'), str_contains($said, 'HURT')]);
$is('and nothing is left of either', $folders, glob('/tmp/tmp.*'));
$is('the code is not kept', false, str_contains(json_encode(DB::table('proxy_tunnels')->get()), $code[1]));
$fetch = fn (?string $code) => $w->ask(null, 'POST', '/extensions/proxy/tunnel', ['code' => $code]);
$is('a wrong code', 403, $fetch(str_repeat('x', 40))->getStatusCode());
$is('no code', 403, $fetch(null)->getStatusCode());
$answer = $fetch($code[1]);
$is('the key for the machine', [200, TUNNEL_KEY."\n"], [$answer->getStatusCode(), $answer->getContent()]);
$is('only once', 403, $fetch($code[1])->getStatusCode());
preg_match('/^echo (\w+) /', $data($root('POST', "$admin/tunnel/nodes/{$w->node->id}"))['command'], $old);
preg_match('/^echo (\w+) /', $data($root('POST', "$admin/tunnel/nodes/{$w->node->id}"))['command'], $new);
$is('a new code ends the one before', 403, $fetch($old[1])->getStatusCode());
Tunnel::query()->update(['code_until' => now()->subMinute()]);
$is('too late', 403, $fetch($new[1])->getStatusCode());
$is('still one tunnel', 1, count($cloud->tunnels));
$script = $w->ask(null, 'GET', '/extensions/proxy/tunnel.sh');
$is('the script is whole, and holds no secret', [200, false, false, false], [$script->getStatusCode(), str_contains($script->getContent(), '@PANEL@') || str_contains($script->getContent(), '@SUM_') || str_contains($script->getContent(), '@VERSION@'), str_contains($script->getContent(), KEY), str_contains($script->getContent(), TUNNEL_KEY)]);

// A name.
$page = $data($ask('GET'));
$is('the page offers it, on the domains that can', [['tunnel'], ['play.test'], null], [$page['ways'], $page['tunnel'], $page['why']]);
$cloud->tunnels[$tunnel->tunnel]['status'] = 'healthy';
Cache::flush();
$answer = $ask('POST', '', ['name' => 'map.play.test', 'allocation' => $first, 'via' => 'tunnel']);
$is('a name is added', 201, $answer->getStatusCode());
$domain = Domain::query()->where('name', 'map.play.test')->sole();
$port = $w->server->allocation->port;
$is('and works at once', ['on', null, 'open'], [$domain->state, $domain->problem, $domain->carried]);
$is('the tunnel leads to the port of the server and nowhere else', ["map.play.test http://10.0.0.1:$port", '* http_status:404'], $names($tunnel));
$record = array_values($cloud->records)[0];
$is('the record', ['CNAME', 'map.play.test', "$tunnel->tunnel.cfargotunnel.com", true], [$record['type'], $record['name'], $record['content'], $record['proxied']]);
$shown = $data($ask('GET'))['domains'][0];
$is('shown as working', ['tunnel', true, true], [$shown['via'], $shown['hosts'][0]['on'], $shown['hosts'][0]['ready']]);
$is('the numbers of Cloudflare stay here', false, str_contains($ask('GET')->getContent(), $tunnel->tunnel) || str_contains($ask('GET')->getContent(), $record['id']));

// What is refused.
$add = fn (string $name, int $allocation = 0): string => $tell($ask('POST', '', ['name' => $name, 'allocation' => $allocation ?: $first, 'via' => 'tunnel']));
$is('a domain of somebody else', '422 tunnel_zone', $add('map.foreign.test'));
$is('a domain that is open but not at Cloudflare', '422 tunnel_zone', $add('map.away.test'));
$is('two parts before the domain', '422 tunnel_deep', $add('map.deep.else.test'));
$is('a closed domain', '422 own', $add('map.else.test'));
$is('a port of another server', '422 allocation', $add('two.play.test', $w->far->allocation_id));
$is('a password', '422 tunnel_plain', $tell($ask('PATCH', "/$domain->id", ['user' => 'a', 'password' => 'long enough'])));
$is('own headers', '422 tunnel_plain', $tell($ask('PATCH', "/$domain->id", ['headers' => ['X-A' => 'b']])));
$is('no other way than the two', 422, $ask('PATCH', "/$domain->id", ['via' => 'else'])->getStatusCode());
$cloud->records['theirs'] = ['id' => 'theirs', 'zone' => str_repeat('1', 32), 'type' => 'A', 'name' => 'shop.play.test', 'content' => '192.0.2.1', 'proxied' => true];
$ask('POST', '', ['name' => 'shop.play.test', 'allocation' => $first, 'via' => 'tunnel']);
$shop = Domain::query()->where('name', 'shop.play.test')->sole();
$is('a record of somebody else is left alone', ['problem', 'tunnel_record', '192.0.2.1', null], [$shop->state, $shop->problem, $cloud->records['theirs']['content'], $shop->carried]);
$is('and the tunnel does not know the name', 2, count($names($tunnel)));

// Pause, port, suspension.
$ask('PATCH', "/$domain->id", ['paused' => true]);
$is('paused', ['map.play.test http_status:503', '* http_status:404'], $names($tunnel));
$is('says so', 'paused', $domain->fresh()->state);
$ask('PATCH', "/$domain->id", ['paused' => false]);
$is('on again', "map.play.test http://10.0.0.1:$port", $names($tunnel)[0]);
$w->server->update(['status' => 'suspended']);
(new Keeper)->run();
$is('suspended', ['suspended', 'map.play.test http_status:503'], [$domain->fresh()->state, $names($tunnel)[0]]);
$w->server->update(['status' => null]);
(new Keeper)->run();
$is('and back', ['on', "map.play.test http://10.0.0.1:$port"], [$domain->fresh()->state, $names($tunnel)[0]]);
$way = fn (string $ip): string => Tunnels::service((new Pterodactyl\Models\Allocation)->forceFill(['ip' => $ip, 'port' => 8100]), '172.18.0.1');
$is('where Docker has a port', ['http://127.0.0.1:8100', 'http://172.18.0.1:8100', 'http://192.0.2.7:8100', 'http://[::1]:8100', 'http://[2001:db8::1]:8100'], array_map($way, ['0.0.0.0', '127.0.0.1', '192.0.2.7', '::', '2001:db8::1']));

// The machine or Cloudflare is away.
$cloud->tunnels[$tunnel->tunnel]['status'] = 'down';
Cache::flush();
(new Keeper)->settle($domain->fresh());
$is('the machine is away', ['problem', 'tunnel_down', 'open'], [$domain->fresh()->state, $domain->fresh()->problem, $domain->fresh()->carried]);
$cloud->down = true;
(new Keeper)->settle($domain->fresh());
$is('Cloudflare is away', ['problem', 'cf_silent', 'open'], [$domain->fresh()->state, $domain->fresh()->problem, $domain->fresh()->carried]);
Cache::flush(); // What was heard a moment ago is over.
$is('the page of the owner says it', true, $data($root('GET', "$admin/tunnel"))['why'] !== null);
$ask('DELETE', "/$domain->id");
$is('removed while it is away: not forgotten', 'going', $domain->fresh()?->state);
$cloud->down = false;
$cloud->tunnels[$tunnel->tunnel]['status'] = 'healthy';
Cache::flush();
(new Keeper)->run(true);
$is('removed as soon as it answers', [null, ['* http_status:404'], ['theirs']], [$domain->fresh(), $names($tunnel), array_keys($cloud->records)]);

// Another node takes the name along.
$root('POST', "$admin/tunnel/nodes/{$w->other->id}");
$second = Tunnel::query()->where('node_id', $w->other->id)->sole();
$cloud->tunnels[$second->tunnel]['status'] = 'healthy';
$ask('POST', '', ['name' => 'move.play.test', 'allocation' => $first, 'via' => 'tunnel']);
$new = $w->address($w->other, $w->server->id);
$cloud->told = [];
$w->server->update(['node_id' => $w->other->id, 'allocation_id' => $new->id]);
(new Keeper)->run(true);
$is('the name goes along', [['* http_status:404'], "move.play.test http://10.0.0.1:$new->port"], [$names($tunnel), $names($second)[0]]);
$is('the old one lets go first', [[$tunnel->tunnel, 'http_status:404'], [$second->tunnel, "http://10.0.0.1:$new->port"]], $cloud->told);
$is('its record, too', "$second->tunnel.cfargotunnel.com", collect($cloud->records)->firstWhere('name', 'move.play.test')['content']);

// Somebody changes the tunnel at Cloudflare: it is put right.
$right = $cloud->tunnels[$second->tunnel]['ingress'];
array_unshift($cloud->tunnels[$second->tunnel]['ingress'], ['hostname' => 'old.play.test', 'service' => 'http://10.0.0.1:1']);
(new Keeper)->run(true);
$is('an entry nobody here knows goes', $right, $cloud->tunnels[$second->tunnel]['ingress']);

// Deleted by force while Cloudflare is away: noted, and taken away later.
$ask('POST', '', ['name' => 'force.play.test', 'allocation' => $new->id, 'via' => 'tunnel']);
$forced = Domain::query()->where('name', 'force.play.test')->sole();
$record = fn (string $name): ?array => collect($cloud->records)->firstWhere('name', $name);
$is('there', true, $record('force.play.test') !== null);
$cloud->down = true;
$is('gone by force', [202, null, 1], [$root('DELETE', "$admin/domains/$forced->id", ['force' => true])->getStatusCode(), $forced->fresh(), DB::table('proxy_left')->count()]);
(new Keeper)->run(true);
$is('still noted', 1, DB::table('proxy_left')->count());
$cloud->down = false;
(new Keeper)->run(true);
$is('taken away later, the entry as well', [null, 0, false], [$record('force.play.test'), DB::table('proxy_left')->count(), str_contains(json_encode($cloud->tunnels[$second->tunnel]['ingress']), 'force.')]);
$ask('POST', '', ['name' => 'force.play.test', 'allocation' => $new->id, 'via' => 'tunnel']);
$root('DELETE', "$admin/domains/".Domain::query()->where('name', 'force.play.test')->value('id'), ['force' => true]);
$is('by force while it answers: gone at once', [null, 0], [$record('force.play.test'), DB::table('proxy_left')->count()]);

// A record the owner has turned elsewhere is his.
$ask('POST', '', ['name' => 'mine.play.test', 'allocation' => $new->id, 'via' => 'tunnel']);
$cloud->records[$record('mine.play.test')['id']]['content'] = 'elsewhere.example.com';
$root('DELETE', "$admin/domains/".Domain::query()->where('name', 'mine.play.test')->value('id'), ['force' => true]);
$is('not deleted', 'elsewhere.example.com', $record('mine.play.test')['content'] ?? null);
unset($cloud->records[$record('mine.play.test')['id'] ?? '']);

// Paused, and the tunnel is no longer there at Cloudflare.
$move = Domain::query()->where('name', 'move.play.test')->sole();
$kept = $cloud->tunnels[$second->tunnel];
unset($cloud->tunnels[$second->tunnel]);
$move->update(['paused' => true, 'due_at' => now()]);
Cache::flush();
(new Keeper)->run(true);
(new Keeper)->run(true);
$is('a lost tunnel: no record stays', ['paused', null, null, null], [$move->fresh()->state, $move->fresh()->carried, $move->fresh()->record_id, $record('move.play.test')]);
$is('and the node has none', 0, Tunnel::query()->where('node_id', $w->other->id)->count());
$move->fresh()->update(['paused' => false]);
$root('POST', "$admin/tunnel/nodes/{$w->other->id}");
$second = Tunnel::query()->where('node_id', $w->other->id)->sole();
$cloud->tunnels[$second->tunnel]['status'] = 'healthy';
Cache::flush();
(new Keeper)->run(true);
$is('set up again: it is back', ['on', "move.play.test http://10.0.0.1:$new->port"], [$move->fresh()->state, $names($second)[0]]);

// Paused at a domain that has left the account.
$zones = $cloud->zones;
$cloud->zones = [$zones[1]];
$move->fresh()->update(['paused' => true, 'due_at' => now()]);
Cache::flush();
(new Keeper)->run(true);
$is('no place any more: nothing stays', ['paused', null, null], [$move->fresh()->state, $move->fresh()->carried, $record('move.play.test')]);
$cloud->zones = $zones;
$move->fresh()->update(['paused' => false, 'due_at' => now()]);
Cache::flush();
(new Keeper)->run(true);
$is('back as well', 'on', $move->fresh()->state);

// The owner closes his domain, takes a tunnel away, disconnects.
$rules = Rules::now()->all;
Rules::save(['blocked' => ['move.play.test']] + $rules);
(new Keeper)->run(true);
$is('blocked by the owner', ['problem', 'forbidden', null], [($move = Domain::query()->where('name', 'move.play.test')->sole())->state, $move->problem, $move->carried]);
Rules::save($rules);
(new Keeper)->run(true);
$is('allowed again', 'on', $move->fresh()->state);
$is('no node of that number', 404, $root('DELETE', "$admin/tunnel/nodes/99999")->getStatusCode());
$is('not for customers either', 403, $w->ask($w->owner, 'DELETE', "$admin/tunnel")->getStatusCode());
$root('DELETE', "$admin/tunnel/nodes/{$w->other->id}");
(new Keeper)->run(true);
$is('a tunnel is gone with its names', [1, ['theirs'], 'tunnel_none'], [count($cloud->tunnels), array_keys($cloud->records), $move->fresh()->problem]);
$cloud->down = true;
$is('not disconnected while nobody answers', '502 cf_silent', $tell($root('DELETE', "$admin/tunnel")));
$cloud->down = false;
// By force: what stays there goes when the same account comes back.
$root('POST', "$admin/tunnel/nodes/{$w->other->id}");
$cloud->down = true;
$is('by force', [200, null, 0], [($answer = $root('DELETE', "$admin/tunnel", ['force' => true]))->getStatusCode(), $data($answer)['account'], Tunnel::query()->count()]);
$cloud->down = false;
$root('PUT', "$admin/tunnel", ['token' => KEY]);
(new Keeper)->run(true);
$is('connected again: cleaned up', 0, DB::table('proxy_left')->count());
$is('disconnected', [200, null], [($answer = $root('DELETE', "$admin/tunnel"))->getStatusCode(), $data($answer)['account']]);
$is('nothing is left there or here', [[], ['theirs'], 0, null], [$cloud->tunnels, array_keys($cloud->records), Tunnel::query()->count(), (new ExtensionSettings('proxy'))->get('cloudflare_token')]);

// Switched off and removed.
$root('PUT', "$admin/tunnel", ['token' => KEY]);
$root('POST', "$admin/tunnel/nodes/{$w->other->id}");
$cloud->tunnels[Tunnel::query()->sole()->tunnel]['status'] = 'healthy';
Cache::flush();
(new Keeper)->run(true);
$is('on once more', 'on', $move->fresh()->state);
(new Keeper)->leave();
$is('switched off: nothing leads here', [['theirs'], null], [array_keys($cloud->records), $move->fresh()->carried]);
Cache::flush();
(new Keeper)->run(true);
$is('switched on: it comes back', 'on', $move->fresh()->state);
(new Keeper)->leave();
(new Keeper)->leaveCloudflare();
$is('removed: nothing is left', [[], ['theirs'], 0], [$cloud->tunnels, array_keys($cloud->records), Tunnel::query()->count()]);

// Switched off and removed while Cloudflare is away: nobody waits for every name.
Cache::flush();
$root('PUT', "$admin/tunnel", ['token' => KEY]);
$root('POST', "$admin/tunnel/nodes/{$w->other->id}");
$cloud->tunnels[Tunnel::query()->sole()->tunnel]['status'] = 'healthy';
foreach (['one', 'two', 'three'] as $name) {
    $ask('POST', '', ['name' => "leave-$name.play.test", 'allocation' => $new->id, 'via' => 'tunnel']);
}
$is('four names lead here', 4, Domain::query()->whereNotNull('carried')->count());
$cloud->down = true;
$cloud->calls = [];
(new Keeper)->leave();
(new Keeper)->leaveCloudflare();
$is('asked once for the names and once for the tunnel', 2, count($cloud->calls));
$cloud->down = false;
$is('the key is in no entry of the log', false, str_contains(json_encode(ActivityLog::query()->get()), KEY));

echo $wrong === 0 ? "cloudflare: all $asked right\n" : "cloudflare: $wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
