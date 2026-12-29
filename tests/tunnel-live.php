<?php

// A web address through the real Cloudflare, on a test panel. The owner of the account does two things first, on the page Web Domains of the admin
// area: puts in the token, and runs the command for the node of the server on its machine. The server has to be on and answer http on its main port.
//   php tunnel-live.php <folder> <short number of the server> <name in a domain of that account, without a record>
// It makes the name, opens it from outside, pauses it, takes it away again and looks that nothing of it is left. The token never appears.
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Server;
use WebDomains\Cloudflare;
use WebDomains\Domain;
use WebDomains\Keeper;
use WebDomains\Tunnel;
use WebDomains\Tunnels;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Kernel::class)->bootstrap();
[, , $short, $name] = $argv + ['', '', '', ''];
$server = Server::query()->where('uuidShort', $short)->first();
$cloud = Cloudflare::connected();
$tunnel = $server === null ? null : Tunnels::of($server->node_id);
match (true) {
    $server === null || $name === '' => exit("WRONG use: tunnel-live.php <folder> <server> <name>\n"), $cloud === null => exit("WRONG no token yet: Admin, Web Domains, Cloudflare\n"), ! $tunnel instanceof Tunnel => exit("WRONG the node of this server has no tunnel yet\n"),
    Domain::query()->where('name', $name)->exists() => exit("WRONG $name is on this panel already\n"), default => null,
};
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".json_encode($want).', got '.json_encode($got)."\n";
    }
};
$status = fn (): int => (int) rescue(fn (): int => Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->get("https://$name/")->status(), 0, false);
$until = function (callable $good) use ($status): int {
    for ($try = 0; $try < 24 && ! $good($now = $status()); $try++) {
        sleep(5);
    }

    return $now;
};
$zone = $cloud->zone($name);
$is('the name lies in this account', true, $zone !== null);
$is('the machine is connected', true, Tunnels::isUp($tunnel));
if ($wrong === 0) {
    $is('no record yet', [], $cloud->records($zone[1], $name));
    $domain = Domain::query()->forceCreate(['name' => $name, 'via' => 'tunnel', 'www' => false, 'server_id' => $server->id, 'server_name' => $server->name, 'allocation_id' => $server->allocation_id, 'port' => $server->allocation->port, 'main' => true, 'proof' => 'own', 'code' => bin2hex(random_bytes(8)), 'state' => 'starting']);
    try {
        (new Keeper)->settle($domain, 10);
        $is('switched on', ['on', null], [$domain->fresh()->state, $domain->fresh()->problem]);
        $is('opens from outside', true, in_array($until(fn (int $now): bool => $now >= 200 && $now < 500), range(200, 499), true));
        $domain->fresh()->update(['paused' => true]);
        (new Keeper)->settle($domain, 10);
        $is('paused', 503, $until(fn (int $now): bool => $now === 503));
    } finally {
        $domain->fresh()?->update(['state' => 'going']);
        (new Keeper)->settle($domain, 10);
    }
    $is('gone here', null, $domain->fresh());
    $is('gone there', [], $cloud->records($zone[1], $name));
}
echo $wrong === 0 ? "all $asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
