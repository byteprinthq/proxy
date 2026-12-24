<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Support\Facades\DB;
use Throwable;

/** The extension Subdomains, if it is there and on. It gives names on the owner's domains to servers, and the same server may use its name for the web. */
final class Subdomains
{
    public static function isThere(): bool
    {
        return class_exists(\Subdomains\SubdomainsProvider::class);
    }

    /** @return int|null the number of the server that has this name, 0 when it is somebody's who is gone */
    public static function owner(string $host): ?int
    {
        $found = self::ask(fn () => DB::table('subdomains_names')->join('subdomains_domains', 'subdomains_domains.id', '=', 'subdomains_names.domain_id')
            ->whereRaw("concat(subdomains_names.label, '.', subdomains_domains.name) = ?", [$host])->first(['subdomains_names.server_id', 'subdomains_names.state']));

        return $found === null ? null : ($found->state === 'going' ? 0 : (int) $found->server_id);
    }

    /** @return list<string> */
    public static function domains(): array
    {
        return self::ask(fn () => DB::table('subdomains_domains')->pluck('name')->all()) ?? [];
    }

    /** Another version of it may look different inside. Then it is as if it were not there. */
    private static function ask(callable $question): mixed
    {
        try {
            return self::isThere() ? $question() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
