<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/**
 * Names that come through a tunnel of Cloudflare: the machine calls out to Cloudflare, visitors come to Cloudflare, and no port of the machine
 * has to be open. Only on domains in the account of the owner: a tunnel in the account of somebody else would let that person choose any address
 * inside the machine as its end.
 */
final class Tunnels
{
    public const int MINUTES = 15;

    /** Refusals that do not pass by themselves: such a name has no place in a tunnel, and nothing of it may stay at Cloudflare. */
    public const array FOR_GOOD = ['tunnel_none', 'tunnel_zone', 'tunnel_deep', 'tunnel_record'];

    public static function of(int $node): ?Tunnel
    {
        $cloud = Cloudflare::connected();

        return $cloud === null ? null : Tunnel::query()->where(['node_id' => $node, 'account' => $cloud->account])->first();
    }

    /** Why this name cannot come through the tunnel of this server; null when it can. */
    public static function whyNot(string $name, Server $server): ?string
    {
        if (self::of($server->node_id) === null) {
            return 'tunnel_none';
        }
        $zone = Cloudflare::connected()?->zone($name);

        return match (true) {
            $zone === null => 'tunnel_zone',
            // The certificate of Cloudflare holds the domain and one name before it.
            substr_count($name, '.') > substr_count($zone[0], '.') + 1 => 'tunnel_deep',
            default => null,
        };
    }

    /** @return list<string> the domains of the owner people may take a name on, and that have their place at Cloudflare */
    public static function open(Rules $rules): array
    {
        $zones = rescue(fn (): array => Cloudflare::connected(true)?->zones() ?? [], [], false);

        return array_values(array_filter(array_column(array_filter($rules->get('own'), fn (array $one): bool => $one['open']), 'name'), fn (string $name): bool => isset($zones[$name])));
    }

    /** Makes the tunnel of a node, or gives the one there is. */
    public function make(Node $node): Tunnel
    {
        $cloud = Cloudflare::connected() ?? throw new Refused('tunnel_none', status: 409);

        return Cache::lock("proxy:tunnel-of:$node->id", 60)->block(20, function () use ($cloud, $node): Tunnel {
            $old = Tunnel::query()->where('node_id', $node->id)->first();
            if ($old !== null && $old->account === $cloud->account) {
                return $old;
            }
            $old?->delete();
            // Several panels may share an account, and a name may be there only once.
            $made = $cloud->makeTunnel('bloxent-'.Str::limit(Str::slug($node->name) ?: 'node', 40, '').'-'.Str::lower(Str::random(6)));
            $tunnel = Tunnel::query()->create(['node_id' => $node->id, 'account' => $cloud->account, 'tunnel' => $made]);
            Domain::query()->where('via', 'tunnel')->whereHas('server', fn ($server) => $server->where('node_id', $node->id))->update(['due_at' => now()]);

            return $tunnel;
        });
    }

    /** What the machine shows once to get its key. The one before it is worth nothing any more. */
    public static function newCode(Tunnel $tunnel): string
    {
        $code = Str::random(40);
        $tunnel->update(['code' => hash('sha256', $code), 'code_until' => now()->addMinutes(self::MINUTES)]);

        return $code;
    }

    /** Works once, also when two machines come at the same moment. */
    public static function redeem(string $code): ?Tunnel
    {
        $sum = hash('sha256', $code);
        $tunnel = Tunnel::query()->where('code', $sum)->where('code_until', '>', now())->first();

        return $tunnel !== null && Tunnel::query()->whereKey($tunnel->id)->where('code', $sum)->update(['code' => null, 'code_until' => null]) === 1 ? $tunnel : null;
    }

    public static function isUp(Tunnel $tunnel, bool $isForPage = false): bool
    {
        try {
            return in_array(Cache::remember("proxy:tunnel-state:$tunnel->id", 45, fn (): string => Cloudflare::connected($isForPage)?->state($tunnel->tunnel) ?? 'down'), ['healthy', 'degraded'], true);
        } catch (Refused $refused) {
            throw $refused->reason === 'cf_gone' ? self::lost($tunnel) : $refused;
        }
    }

    /** Somebody deleted it at Cloudflare. Its names find out that their node has none, and their records go. */
    private static function lost(Tunnel $tunnel): Refused
    {
        Domain::query()->where('tunnel_id', $tunnel->id)->whereNot('state', 'going')->update(['due_at' => now()]);
        Cache::forget("proxy:tunnel-state:$tunnel->id");
        $tunnel->delete();

        return new Refused('tunnel_none');
    }

    /** What a domain that is deleted here still has at Cloudflare. */
    public static function leaveBehind(Domain $domain): void
    {
        $account = Cloudflare::connected()?->account;
        $tunnel = $domain->tunnel_id === null ? null : Tunnel::query()->find($domain->tunnel_id);
        if ($domain->record_id !== null && $domain->zone !== null && ($tunnel !== null || $account !== null)) {
            DB::table('proxy_left')->insert(['account' => $tunnel->account ?? $account, 'zone' => $domain->zone, 'record_id' => $domain->record_id, 'target' => $tunnel?->target(), 'at' => now()]);
        }
    }

    /** Forgets a tunnel Cloudflare did not let us remove, but not what lies there: it goes when the same account is connected again. */
    public function abandon(Tunnel $tunnel): void
    {
        foreach (Domain::query()->where('tunnel_id', $tunnel->id)->get() as $domain) {
            self::leaveBehind($domain);
            $this->put($domain, ['tunnel_id' => null, 'carried' => null, 'zone' => null, 'record_id' => null, 'due_at' => now()]);
        }
        DB::table('proxy_left')->insert(['account' => $tunnel->account, 'tunnel' => $tunnel->tunnel, 'at' => now()]);
        $tunnel->delete();
    }

    /** Takes away what was left behind, and compares what every tunnel really leads to with what it should. */
    public function tidy(bool $all = false): void
    {
        $cloud = Cloudflare::connected();
        if ($cloud === null) {
            return;
        }
        foreach (DB::table('proxy_left')->where('account', $cloud->account)->orderBy('id')->get() as $left) {
            try {
                if ($left->tunnel !== null) {
                    $cloud->removeTunnel($left->tunnel);
                } elseif (! Domain::query()->where('record_id', $left->record_id)->exists()) {
                    $cloud->removeRecord($left->zone, $left->record_id, $left->target);
                }
                DB::table('proxy_left')->where('id', $left->id)->delete();
            } catch (Refused $refused) {
                if ($refused->reason === 'cf_silent') {
                    // The next one would not be heard either.
                    return;
                }
            }
        }
        $isTime = $all || Cache::add('proxy:tunnels-compared', true, 3600);
        foreach (Tunnel::query()->where('account', $cloud->account)->get() as $tunnel) {
            try {
                $this->tell($tunnel, $isTime);
            } catch (Refused) {
                // Not heard, or lost: then its names were told. The next run tries again.
                $isTime && Cache::forget('proxy:tunnels-compared');
            }
        }
    }

    /** Puts a name into the tunnel of its server, first the way inside, then the record that brings visitors. */
    public function carry(Domain $domain, string $how): Tunnel
    {
        $tunnel = self::of($domain->server->node_id);
        $why = self::whyNot($domain->name, $domain->server);
        if ($tunnel === null || $why !== null) {
            throw new Refused($why ?? 'tunnel_none');
        }
        $cloud = Cloudflare::connected();
        $zone = $cloud->zone($domain->name)[1];
        // Before anything is changed: is the name free at Cloudflare?
        $there = $how === 'open' || $domain->record_id === null ? $this->look($cloud, $domain, $zone) : null;
        $before = $domain->tunnel_id === null || $domain->tunnel_id === $tunnel->id ? null : Tunnel::query()->find($domain->tunnel_id);
        if ($before !== null) {
            // It has moved. The old machine lets go of the name before the new one takes it.
            $was = $domain->carried;
            $this->put($domain, ['tunnel_id' => null, 'carried' => null]);
            try {
                $this->tell($before);
            } catch (Refused $refused) {
                if ($refused->reason !== 'tunnel_none') {
                    $this->put($domain, ['tunnel_id' => $before->id, 'carried' => $was]);
                    throw $refused;
                }
            }
        }
        // The port as well: the names for Cloudflare are read from the table, and a server that has moved has another one.
        $this->put($domain, ['tunnel_id' => $tunnel->id, 'carried' => $how, 'allocation_id' => $domain->allocation_id]);
        $this->tell($tunnel);
        $there === null || $this->record($cloud, $domain, $zone, $tunnel, $there);

        return $tunnel;
    }

    /** The record goes first: a visitor never comes to a name that means nothing any more. */
    public function takeOff(Domain $domain): void
    {
        if ($domain->carried === null && $domain->record_id === null) {
            return;
        }
        $cloud = Cloudflare::connected();
        $tunnel = $domain->tunnel_id === null ? null : Tunnel::query()->find($domain->tunnel_id);
        // In an account that is not connected any more we can change nothing.
        if ($cloud !== null && ($tunnel === null || $tunnel->account === $cloud->account)) {
            if ($domain->record_id !== null && $domain->zone !== null) {
                $cloud->removeRecord($domain->zone, $domain->record_id, $tunnel?->target());
            }
        }
        $this->put($domain, ['tunnel_id' => null, 'carried' => null, 'zone' => null, 'record_id' => null]);
        if ($cloud !== null && $tunnel?->account === $cloud->account) {
            try {
                $this->tell($tunnel);
            } catch (Refused $refused) {
                // The record is gone, so nobody comes here any more. The name itself goes with the next look at all tunnels.
                $refused->reason === 'cf_silent' || $refused->reason === 'tunnel_none' || throw $refused;
            }
        }
    }

    /** Takes the tunnel of a node away, with every name in it. */
    public function remove(Tunnel $tunnel): void
    {
        foreach (Domain::query()->where('tunnel_id', $tunnel->id)->get() as $domain) {
            $this->takeOff($domain);
            Domain::query()->whereKey($domain->id)->whereNot('state', 'going')->update(['due_at' => now()]);
        }
        $cloud = Cloudflare::connected();
        $cloud?->account === $tunnel->account && $cloud->removeTunnel($tunnel->tunnel);
        Cache::forget("proxy:tunnel-state:$tunnel->id");
        $tunnel->delete();
    }

    /** Tells a tunnel all its names at once, when they are not what it was told last. `look`: ask Cloudflare what it has, somebody may have changed it there. */
    public function tell(Tunnel $tunnel, bool $look = false): void
    {
        $cloud = Cloudflare::connected();
        if ($cloud === null || $cloud->account !== $tunnel->account) {
            return;
        }
        try {
            Cache::lock("proxy:tunnel:$tunnel->id", 60)->block(25, function () use ($cloud, $tunnel, $look): void {
                $names = self::names($tunnel);
                $sum = sha1((string) json_encode($names));
                if (Tunnel::query()->whereKey($tunnel->id)->value('sent') === $sum && (! $look || self::isSame($names, $cloud->namesOf($tunnel->tunnel)))) {
                    return;
                }
                $cloud->setNames($tunnel->tunnel, $names);
                $tunnel->update(['sent' => $sum]);
            });
        } catch (Refused $refused) {
            throw $refused->reason === 'cf_gone' ? self::lost($tunnel) : $refused;
        }
    }

    /**
     * @param  list<array{hostname?: string, service: string}>  $ours
     * @param  list<array<string, mixed>>|null  $there
     */
    private static function isSame(array $ours, ?array $there): bool
    {
        $plain = fn (array $one): array => [$one['hostname'] ?? '', $one['path'] ?? '', $one['service'] ?? ''];

        return array_map($plain, $ours) === array_map($plain, $there ?? []);
    }

    /**
     * Only a port of the server the name belongs to is ever an end of it.
     *
     * @return list<array{hostname?: string, service: string}>
     */
    public static function names(Tunnel $tunnel): array
    {
        $inside = (string) Rules::now()->get('inside');
        $names = [];
        foreach (Domain::query()->with(['server', 'allocation'])->where('tunnel_id', $tunnel->id)->whereNotNull('carried')->orderBy('name')->get() as $domain) {
            $way = $domain->allocation;
            $isOpen = $domain->carried === 'open' && $way !== null && $domain->server !== null && $way->server_id === $domain->server_id && $way->node_id === $tunnel->node_id && ! $domain->paused && ! $domain->server->isSuspended();
            $names[] = ['hostname' => $domain->name, 'service' => $isOpen ? self::service($way, $inside) : 'http_status:503'];
        }

        return [...$names, ['service' => 'http_status:404']];
    }

    /** Where Docker has the port of a server on the machine itself. Wings puts 127.0.0.1 on the address of its own network. */
    public static function service(Allocation $way, string $inside): string
    {
        $address = match (true) {
            $way->ip === '0.0.0.0' => '127.0.0.1',
            $way->ip === '::' => '::1',
            $way->ip === '127.0.0.1' => $inside,
            default => $way->ip,
        };

        return 'http://'.(str_contains($address, ':') ? "[$address]" : $address).":$way->port";
    }

    /** @return list<array{id: string, type: string, content: string, proxied: bool}> our own records of this name */
    private function look(Cloudflare $cloud, Domain $domain, string $zone): array
    {
        $there = $cloud->records($zone, $domain->name);
        $ours = Tunnel::query()->get()->map(fn (Tunnel $one): string => $one->target())->all();
        foreach ($there as $one) {
            // Somebody made it for something else. It is not ours to change.
            if ($one['id'] !== $domain->record_id && ! in_array(strtolower($one['content']), $ours, true)) {
                throw new Refused('tunnel_record');
            }
        }

        return $there;
    }

    /** @param list<array{id: string, type: string, content: string, proxied: bool}> $there */
    private function record(Cloudflare $cloud, Domain $domain, string $zone, Tunnel $tunnel, array $there): void
    {
        $first = $there[0] ?? null;
        $isRight = $first !== null && $first['type'] === 'CNAME' && strtolower($first['content']) === $tunnel->target() && $first['proxied'];
        // Perhaps one that a deleted domain left behind: from now on it is in use again.
        $first === null || DB::table('proxy_left')->where('record_id', $first['id'])->delete();
        $this->put($domain, ['zone' => $zone, 'record_id' => $isRight ? $first['id'] : $cloud->setRecord($zone, $first['id'] ?? null, $domain->name, $tunnel->target())]);
    }

    /** Written at once, and nothing else with it: what lies at Cloudflare has to be known here also when the next step fails. */
    private function put(Domain $domain, array $values): void
    {
        Domain::query()->whereKey($domain->id)->update($values);
        $domain->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }
}
