<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class RepairCommand extends Command
{
    protected $signature = 'proxy:repair {--all : Look at every domain and node, not only at what is due}';

    protected $description = 'Bring the web domains of the servers in order.';

    public function handle(Keeper $keeper): int
    {
        $all = (bool) $this->option('all');
        Dns::askCloudflare();
        $count = $keeper->run($all, $all ? null : 50);
        // Only after it: a run that was cut short is started again in the next minute.
        Cache::put(Keeper::LOOKED, true, 290);
        $this->info("{$count['looked']} domains, {$count['settled']} of them compared with DNS and their node.");

        return self::SUCCESS;
    }
}
