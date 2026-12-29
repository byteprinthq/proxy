<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionDisabled;
use Pterodactyl\Events\Extensions\ExtensionDisabling;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;

final class WebDomainsProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $this->registerPermissions((string) trans('ext-proxy::rights.about'), ['view' => (string) trans('ext-proxy::rights.view'), 'update' => (string) trans('ext-proxy::rights.update')]);
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
            $this->registerWebRoutes($this->extensionPath('routes', 'web.php'));
        }
        $this->registerCommands([RepairCommand::class]);
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->command('proxy:repair')->everyMinute()->when(fn () => Keeper::waits())->withoutOverlapping(4)->runInBackground());

        // These only make it quick. The run of every minute would find the same changes by itself.
        $this->listenToServerOperations(function (OperationCompleted $done): void {
            if ($done->operation === 'delete') {
                Keeper::nudge(fn ($domains) => $domains->whereNull('server_id'));
            } elseif (in_array($done->operation, ['suspend', 'unsuspend', 'transfer'], true)) {
                Keeper::nudge(fn ($domains) => $domains->whereHas('server', fn ($server) => $server->where('uuid', $done->serverUuid)));
            }
        });
        Server::updated(function (Server $server): void {
            if ($server->wasChanged(['allocation_id', 'node_id'])) {
                Keeper::nudge(fn ($domains) => $domains->where('server_id', $server->id));
            }
        });
        Allocation::updated(function (Allocation $allocation): void {
            if ($allocation->wasChanged('server_id')) {
                Keeper::nudge(fn ($domains) => $domains->where('allocation_id', $allocation->id));
            }
        });
        // A name in Subdomains that is given back takes its web domain along.
        Event::listen('eloquent.deleted: Subdomains\Name', function (): void {
            Keeper::nudge(fn ($domains) => $domains->where('proof', 'subdomain'));
        });

        // Nobody looks after the nodes without us, so nothing of ours stays there.
        Event::listen(function (ExtensionDisabling $event): void {
            $event->manifest->id === 'proxy' && app(Keeper::class)->leave();
        });
        // From here on the panel says that it is off.
        Event::listen(function (ExtensionDisabled $event): void {
            $event->manifest->id === 'proxy' && Cache::forget(Keeper::LEFT);
        });
        Event::listen(function (ExtensionRemoving $event): void {
            if ($event->manifest->id === 'proxy' && Schema::hasTable('proxy_hosts')) {
                app(Keeper::class)->leave();
                Schema::hasTable('proxy_tunnels') && app(Keeper::class)->leaveCloudflare();
            }
        });
        Event::listen(function (ExtensionRemoved $event): void {
            if ($event->identifier === 'proxy') {
                Cache::forget(Keeper::LEFT);
                Schema::dropIfExists('proxy_placed');
                Schema::dropIfExists('proxy_used');
                Schema::dropIfExists('proxy_asks');
                Schema::dropIfExists('proxy_hosts');
                Schema::dropIfExists('proxy_domains');
                Schema::dropIfExists('proxy_left');
                Schema::dropIfExists('proxy_tunnels');
                DB::table('migrations')->whereIn('migration', ['2026_12_23_120000_create_proxy_tables', '2026_12_23_180000_ask_for_better_proofs_of_web_domains', '2026_12_29_090000_lead_web_domains_through_cloudflare'])->delete();
            }
        });
    }
}
