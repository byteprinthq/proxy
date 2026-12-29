<?php

// The panel's side of machine.sh. machine.php up: an account, a tunnel domain and a name on the server with the port after it. command: what the page
// of the owner gives. remove: the command that takes the program away. state: how the node and the name stand. down: all of it away again.
declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use WebDomains\Domain;
use WebDomains\Keeper;
use WebDomains\Rules;
use WebDomains\Tunnel;
use WebDomains\TunnelController;
use WebDomains\Tunnels;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
[, $do, $cloud] = $argv + ['', '', ''];
$owner = app(TunnelController::class);
$node = Node::query()->orderBy('id')->firstOrFail();
if ($do === 'up') {
    $account = ['id' => str_repeat('a', 32), 'name' => 'Owner'];
    Http::withBody((string) json_encode(['mode' => '', 'deny' => '', 'records' => (object) [], 'tunnels' => (object) [], 'tokens' => ['made-up' => ['accounts' => [$account['id']]]], 'zones' => [['id' => md5('play.test'), 'name' => 'play.test', 'account' => $account]]]))->post("http://$cloud:8054/")->throw();
    Rules::save(['inside' => '127.0.0.1', 'own' => [['name' => 'play.test', 'open' => true]]] + Rules::now()->all);
    $owner->connect(Request::create('/', 'PUT', ['token' => 'made-up']));
    app(Tunnels::class)->make($node);
    $server = Server::query()->where('node_id', $node->id)->orderBy('id')->firstOrFail();
    Domain::query()->forceCreate(['name' => 'map.play.test', 'via' => 'tunnel', 'www' => false, 'server_id' => $server->id, 'server_name' => $server->name, 'allocation_id' => $server->allocation_id, 'port' => $server->allocation->port, 'main' => true, 'proof' => 'own', 'code' => bin2hex(random_bytes(8)), 'state' => 'starting']);
    echo $server->allocation->port;
} elseif ($do === 'command') {
    echo $owner->make(Request::create('/'), app(Tunnels::class), $node)->getData()->command;
} elseif ($do === 'remove') {
    echo $owner->index()->getData()->remove;
} elseif ($do === 'state') {
    Cache::forget('proxy:tunnel-state:'.Tunnel::query()->value('id'));
    $domain = Domain::query()->where('name', 'map.play.test')->first();
    $domain && app(Keeper::class)->settle($domain, 10);
    echo collect($owner->index()->getData()->nodes)->firstWhere('id', $node->id)->up ? 'up' : 'down', ' ', $domain?->fresh()->state;
} elseif ($do === 'down') {
    foreach (Domain::query()->where('name', 'map.play.test')->get() as $domain) {
        DB::table('proxy_domains')->where('id', $domain->id)->update(['state' => 'going']);
        app(Keeper::class)->settle($domain, 10);
    }
    $owner->disconnect(Request::create('/', 'DELETE', ['force' => true]), app(Tunnels::class));
}
