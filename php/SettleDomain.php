<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One domain, soon after something changed. When it does not work, the run of every minute goes on with it. */
final class SettleDomain implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    public int $tries = 1;

    public int $timeout = 55;

    public string $queue = 'standard';

    public function __construct(private readonly int $domain) {}

    public function handle(Keeper $keeper): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $domain = Domain::query()->find($this->domain);
        $domain === null || $keeper->settle($domain, 10);
    }
}
