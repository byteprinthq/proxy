<?php

// The command of every minute is only started when there is something to do. Needs the installed extension; everything is rolled back.
declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Events\Extensions\ExtensionDisabled;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use WebDomains\Keeper;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cache.default' => 'array']);
// The panel fills the schedule when its console starts.
$app->make(Kernel::class)->call('schedule:list');

$asked = $wrong = 0;
$event = array_values(array_filter($app->make(Schedule::class)->events(), fn ($one): bool => str_contains((string) $one->command, 'proxy:repair')))[0];
$is = function (string $what, bool $want) use (&$asked, &$wrong, $event, $app): void {
    $asked++;
    if ($want !== $event->filtersPass($app)) {
        $wrong++;
        echo "WRONG $what\n";
    }
};

DB::beginTransaction();
try {
    DB::table('proxy_domains')->delete();
    DB::table('proxy_placed')->delete();
    $is('nothing there', false);
    $domain = DB::table('proxy_domains')->insertGetId(['name' => 'when.example', 'server_name' => 'x', 'port' => 1, 'code' => 'x', 'due_at' => now()->addHour()]);
    $is('a domain that was not looked at', true);
    Cache::put(Keeper::LOOKED, true, 290);
    $is('just looked at, the domain waits for later', false);
    DB::table('proxy_domains')->where('id', $domain)->update(['due_at' => now()->subSecond()]);
    $is('due again', true);

    // A listener that gives something back ends the round for all after it, also those of other extensions.
    $reached = [];
    Event::listen(ExtensionDisabled::class, function () use (&$reached): void {
        $reached[] = 'disabled';
    });
    // Booted first: a model adds its own listeners then, and these have to come after them.
    new WebDomains\Domain;
    new WebDomains\Host;
    WebDomains\Domain::deleting(function () use (&$reached): void {
        $reached[] = 'domain';
    });
    WebDomains\Host::deleting(function () use (&$reached): void {
        $reached[] = 'host';
    });
    event(new ExtensionDisabled(app(ExtensionRepository::class)->enabled()->except('proxy')->first()));
    WebDomains\Host::query()->forceCreate(['domain_id' => $domain, 'host' => 'when.example', 'owner_id' => null]);
    WebDomains\Domain::query()->findOrFail($domain)->delete();
    $asked++;
    if ($reached !== ['disabled', 'host', 'domain']) {
        $wrong++;
        echo 'WRONG listeners after ours: ', json_encode($reached), "\n";
    }
} finally {
    DB::rollBack();
}
echo "$asked questions, ", $wrong ? "$wrong wrong" : 'all right', "\n";
exit($wrong ? 1 : 0);
