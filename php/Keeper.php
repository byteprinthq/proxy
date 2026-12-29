<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Extension;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Makes the nodes be what the table says: a domain is switched on when it is proved, leads to the node and may be used, and taken off
 * as soon as one of these is no longer so.
 */
final class Keeper
{
    /** Hours until a certificate is asked for again. After the last one only a person can say so. */
    private const array REST = [1, 6, 24];

    /** Minutes Caddy has for a certificate before the name is taken off again. */
    private const int PATIENCE = 20;

    /** Hours a domain may lead elsewhere before it is switched off. */
    private const int ASTRAY = 72;

    /** Days a domain nobody proved is kept. */
    private const int UNPROVED = 14;

    /** Days in which a name that belonged to somebody needs more than a record that leads here. */
    private const int REMEMBERED = 30;

    /** Set while the extension is being switched off. Afterwards the panel itself says that it is off. */
    public const string LEFT = 'proxy:left';

    /** When everything was looked at last: kept for a little under five minutes, so the fifth minute looks again. */
    public const string LOOKED = 'proxy:looked';

    /** Is it switched off, or about to be? A job or a run that was already on its way must not switch anything on again then. */
    public static function isOff(): bool
    {
        return Cache::has(self::LEFT) || ! Extension::query()->where(['identifier' => 'proxy', 'enabled' => true])->exists();
    }

    public function lock(Domain $domain): Lock
    {
        return Cache::lock("proxy:domain:$domain->id", 180);
    }

    /** Brings one domain in order. False when somebody else is at it for longer than the seconds to wait, or when everything was just switched off. */
    public function settle(Domain $domain, int $wait = 0): bool
    {
        $lock = $this->lock($domain);
        try {
            if (self::isOff() || ! ($wait > 0 ? $lock->block($wait) : $lock->get())) {
                return false;
            }
        } catch (LockTimeoutException) {
            return false;
        }
        // It may have been taken away while we waited.
        $id = $domain->id;
        try {
            $domain = Domain::query()->with(['server.node', 'server.allocation', 'allocation', 'hosts'])->find($id);
            if ($domain !== null) {
                $this->arrange($domain);
            }
        } catch (Trouble $trouble) {
            // The node does not answer. What is there stays, and we ask again; soon when it has to go.
            $isGoing = $domain->state === 'going' || $domain->server === null;
            $domain->update(['state' => $isGoing ? 'going' : 'problem', 'problem' => 'node', 'said' => mb_substr($trouble->reason, 0, 40), 'done' => null, 'due_at' => now()->addMinutes($isGoing ? 1 : 5)]);
        } catch (Refused $refused) {
            // Cloudflare does not answer, or did not take a change that removes something. We ask again.
            $isGoing = $domain->state === 'going' || $domain->server === null;
            $domain->update(['state' => $isGoing ? 'going' : 'problem', 'problem' => $refused->reason === 'cf_silent' ? 'cf_silent' : 'cloudflare', 'said' => null, 'done' => null, 'due_at' => now()->addMinutes(5)]);
        } finally {
            $lock->release();
            Cache::forget("proxy:looking:$id");
        }

        return true;
    }

    /** Has it settled by a job, at once. The page asks how it stands. */
    public static function ask(Domain $domain): void
    {
        Cache::put("proxy:looking:$domain->id", true, 60);
        SettleDomain::dispatch($domain->id);
    }

    public static function isLooking(Domain $domain): bool
    {
        return Cache::has("proxy:looking:$domain->id");
    }

    private function isStale(Domain $domain): bool
    {
        return $domain->proof === null && ($domain->unproved_at ?? $domain->created_at)->lt(now()->subDays(self::UNPROVED));
    }

    private function arrange(Domain $domain): void
    {
        $rules = Rules::now();
        $server = $domain->server;
        if ($server === null || $domain->state === 'going') {
            $this->takeOff($domain);
            $domain->delete();

            return;
        }
        $domain->server_name = $server->name;
        if ($domain->problem === 'node') {
            $domain->fill(['state' => 'waiting', 'problem' => null, 'said' => null]);
        }
        $hasWay = $this->findWay($domain);

        // The reasons to be off, whatever DNS says.
        $off = match (true) {
            $server->isSuspended() => ['suspended', null],
            $domain->paused => ['paused', null],
            ! $hasWay => ['problem', 'port'],
            ! $rules->coversNode($server->node_id) => ['problem', 'node_off'],
            $this->isForbidden($domain, $rules) => ['problem', 'forbidden'],
            default => null,
        };
        if ($off !== null) {
            in_array($off[0], ['suspended', 'paused'], true) && $this->close($domain) || $this->takeOff($domain);
            // Nobody ever showed that it is his: it does not stay for ever only because its port is gone as well.
            if ($off[0] === 'problem' && $this->isStale($domain)) {
                $domain->delete();

                return;
            }
            $this->finish($domain, $off[0], $off[1], match (true) {
                $off[1] === null => null,
                $off[1] === 'port' => $domain->proof === null ? 1440 : null,
                default => 60,
            });

            return;
        }

        if ($domain->via === 'tunnel') {
            $this->lead($domain, $rules);

            return;
        }
        // It came through Cloudflare until now.
        app(Tunnels::class)->takeOff($domain);

        // Another node: there it may only be switched on once the domain leads there.
        $this->takeOff($domain, fn (Host $host): bool => $host->node_id !== $server->node_id || $host->server_uuid !== $server->uuid || ! in_array($host->host, $domain->names(), true));

        $domain->hosts->each(fn (Host $host) => $host->owner_id === $server->owner_id || $host->update(['owner_id' => $server->owner_id]));
        $above = $this->above($domain);
        if ($domain->proof === null) {
            $domain->under = $above?->host;
        } elseif ($domain->proof === 'holder' && $above !== null && $above->owner_id !== $domain->allowed_by) {
            // Taken back, or the domain above has changed hands.
            $domain->fill(['proof' => null, 'under' => $above->host, 'unproved_at' => now()]);
        }
        $this->look($domain, $rules);
        if (! $this->claim($domain, $rules)) {
            return;
        }
        $this->switchOn($domain, $rules);
    }

    /** Through the tunnel of Cloudflare. DNS and certificate are made there, so there is nothing to wait for. */
    private function lead(Domain $domain, Rules $rules): void
    {
        // It may have been on the node itself until now.
        $this->takeOffNodes($domain);
        $server = $domain->server;
        $domain->hosts->each(fn (Host $host) => $host->owner_id === $server->owner_id || $host->update(['owner_id' => $server->owner_id]));
        $domain->fill(['look' => null, 'looked_at' => null, 'needs' => null, 'under' => null, 'unproved_at' => null, 'astray_at' => null, 'tries' => 0]);
        if (! in_array($domain->proof, ['own', 'subdomain'], true)) {
            app(Tunnels::class)->takeOff($domain);
            $this->finish($domain, 'problem', 'tunnel_zone', 60);

            return;
        }
        if (! $this->take($domain->name, $domain, $rules)) {
            app(Tunnels::class)->takeOff($domain);
            $this->finish($domain, 'waiting', 'taken', 5);

            return;
        }
        $domain->load('hosts');
        try {
            $tunnel = app(Tunnels::class)->carry($domain, 'open');
            $isUp = Tunnels::isUp($tunnel);
        } catch (Refused $refused) {
            // What is on may go on when Cloudflare only did not answer.
            in_array($refused->reason, Tunnels::FOR_GOOD, true) && app(Tunnels::class)->takeOff($domain);
            $this->finish($domain, 'problem', in_array($refused->reason, [...Tunnels::FOR_GOOD, 'cf_silent'], true) ? $refused->reason : 'cloudflare', $refused->reason === 'cf_silent' ? 2 : 30);

            return;
        }
        $domain->done = $domain->sum();
        $domain->started_at ??= now();
        $this->finish($domain, $isUp ? 'on' : 'problem', $isUp ? null : 'tunnel_down', $isUp ? 30 : 2);
    }

    /** Paused: visitors read so, where the program on the node can say it. False when the name has to go. */
    private function close(Domain $domain): bool
    {
        $server = $domain->server;
        if ($domain->via === 'tunnel') {
            if ($domain->carried === null) {
                return false;
            }
            try {
                app(Tunnels::class)->carry($domain, 'closed');
            } catch (Refused $refused) {
                // Without a place there it cannot say anything, so it goes. What may pass by itself is tried again.
                return in_array($refused->reason, Tunnels::FOR_GOOD, true) ? false : throw $refused;
            }

            return true;
        }
        $first = $domain->hosts->firstWhere('host', $domain->name);
        if ($first?->node_id !== $server->node_id || $first->server_uuid !== $server->uuid || $domain->hosts->contains(fn (Host $host): bool => ! in_array($host->host, $domain->names(), true)) || ! in_array('closed', Nodes::offers($server)['options'], true)) {
            return false;
        }
        try {
            $domain->done === $domain->sum() || Program::of($server)->setName($domain->name, $domain->port, ['closed' => Pages::of('paused')] + $this->mark($server));

            return true;
        } catch (Trouble $trouble) {
            if (in_array($trouble->reason, ['name_kept', 'port_kept', 'port_closed', 'not_found'], true)) {
                return false;
            }
            throw $trouble;
        }
    }

    /** @return array{by?: string} so that everybody sees who made a name */
    private function mark(Server $server): array
    {
        return in_array('by', Nodes::offers($server)['options'], true) ? ['by' => 'proxy'] : [];
    }

    /** Where the name leads. A port that was taken from the server is looked for again after a move to another node. */
    private function findWay(Domain $domain): bool
    {
        $server = $domain->server;
        if ($domain->allocation !== null && $domain->allocation->server_id === $server->id && $domain->allocation->node_id === $server->node_id) {
            $domain->port = $domain->allocation->port;
            $domain->main = $domain->allocation_id === $server->allocation_id;

            return true;
        }
        $moved = $domain->hosts->contains(fn (Host $host): bool => $host->node_id !== null && $host->node_id !== $server->node_id) || ($domain->allocation !== null && $domain->allocation->node_id !== $server->node_id);
        $new = $moved ? $server->allocations()->where('node_id', $server->node_id)->where('port', $domain->port)->first() : null;
        $new ??= $domain->main ? $server->allocation : null;
        if ($new === null) {
            $domain->allocation_id = null;
            $domain->unsetRelation('allocation');

            return false;
        }
        $domain->allocation()->associate($new);
        $domain->port = $new->port;
        Activity::event('server:proxy.moved')->subject($server)->property(['name' => Name::shown($domain->name), 'address' => "$new->alias:$new->port"])->log();

        return true;
    }

    /** What the owner decided after the domain was made. A subdomain that was given back counts, too. */
    private function isForbidden(Domain $domain, Rules $rules): bool
    {
        try {
            $proof = $rules->look($domain->name, $domain->server, $domain->proof === 'own');
        } catch (Refused) {
            return true;
        }

        return $domain->proof === 'subdomain' && $proof !== 'subdomain';
    }

    /** Asks DNS. */
    public function look(Domain $domain, Rules $rules): void
    {
        $dns = new Dns($rules);
        $wanted = $rules->addresses($domain->server->node, $domain->server);
        $hosts = [];
        foreach ($domain->names() as $name) {
            $hosts[$name] = $dns->look($name, $wanted);
        }
        $domain->look = ['wanted' => $wanted, 'hosts' => $hosts, 'text' => in_array($domain->proof, ['own', 'subdomain'], true) ? 'unknown' : $dns->proof($domain->records())];
        $domain->looked_at = now();
    }

    private function leadsHere(Domain $domain, string $name): bool
    {
        // Behind a proxy we cannot see where it leads. Whoever has proved the domain by a TXT record knows what he does.
        return in_array($domain->look['hosts'][$name]['verdict'] ?? '', $domain->proof === 'points' || $domain->proof === null ? ['right'] : ['right', 'cdn'], true);
    }

    /** Whose is it? True when it is this server's. */
    private function claim(Domain $domain, Rules $rules): bool
    {
        $hasText = ($domain->look['text'] ?? '') === 'right';
        if ($hasText && in_array($domain->proof, [null, 'points'], true)) {
            $domain->proof = 'txt';
        } elseif ($domain->proof === null) {
            $this->prove($domain, $rules);
        }
        if ($domain->proof === null) {
            // It may have been on until a moment ago.
            $this->takeOff($domain);
            $domain->hosts->each(fn (Host $host) => $host->delete());
            if ($this->isStale($domain)) {
                $domain->delete();

                return false;
            }
            $isAstray = $domain->astray_at !== null;
            $isTaken = Host::query()->where('host', $domain->name)->exists();
            $this->finish($domain, $isAstray && ! $isTaken ? 'problem' : 'waiting', $isTaken ? 'taken' : ($isAstray ? 'astray' : null), $domain->created_at->gt(now()->subHours(2)) ? 1 : 15);

            return false;
        }
        $domain->unproved_at = null;
        foreach ($domain->names() as $name) {
            if ($this->take($name, $domain, $rules) || $name !== $domain->name) {
                continue;
            }
            // Somebody else had it first. Not a proof any more, until the TXT record says so.
            $domain->fill(['proof' => null, 'unproved_at' => $domain->unproved_at ?? now()]);
            $this->finish($domain, 'waiting', 'taken', 5);

            return false;
        }
        $domain->load('hosts');

        return true;
    }

    /**
     * The first look, in the request that adds the domain: what the name led to before its owner could change anything for it. A job may
     * run a minute later, after the record was set, and would ask for a TXT record that nobody should have needed.
     */
    public function glance(Domain $domain, Rules $rules): void
    {
        $wanted = $rules->addresses($domain->server->node, $domain->server);
        $this->base($domain, (new Dns($rules))->look($domain->name, $wanted), $wanted, $rules);
        $domain->save();
    }

    /**
     * @param  array{verdict: string, sure: bool}  $look
     * @param  list<string>  $wanted
     */
    private function base(Domain $domain, array $look, array $wanted, Rules $rules): void
    {
        $domain->based = true;
        $domain->needs = match (true) {
            in_array($look['verdict'], ['right', 'extra'], true) => 'already',
            ! $look['sure'] || ! in_array($look['verdict'], ['missing', 'wrong'], true) || $rules->isShared($domain->server->node, $wanted) => 'unsure',
            default => null,
        };
    }

    /**
     * Without a TXT record: the change of a record, seen by us, or the word of the person who has the domain above. A name that led here before
     * anybody asked for it says nothing about who asks.
     */
    private function prove(Domain $domain, Rules $rules): void
    {
        $look = $domain->look['hosts'][$domain->name];
        $wanted = $domain->look['wanted'];
        $owner = $domain->server->owner_id;
        $wasUsed = DB::table('proxy_used')->whereIn('host', $domain->names())->where('at', '>', now()->subDays(self::REMEMBERED))->where(fn ($either) => $either->whereNull('owner_id')->orWhere('owner_id', '!=', $owner))->exists();
        $domain->based || $this->base($domain, $look, $wanted, $rules);
        if ($wasUsed) {
            $domain->needs = 'before';
        }
        if ($domain->under !== null) {
            if ($domain->allowed_by !== null && $domain->allowed_by === $this->above($domain)?->owner_id && in_array($look['verdict'], ['right', 'cdn'], true)) {
                $domain->proof = 'holder';
            }

            return;
        }
        if ($domain->needs !== null || $rules->get('txt')) {
            return;
        }
        $rivals = Domain::query()->where('name', $domain->name)->whereKeyNot($domain->id)->whereNull('proof')->whereNot('state', 'going')->whereHas('server', fn ($server) => $server->where('owner_id', '!=', $owner));
        if ((clone $rivals)->exists()) {
            // Two wait for the same change. It does not say whose it is.
            $domain->needs = 'several';
            $rivals->update(['needs' => 'several']);
        } elseif ($look['verdict'] === 'right' && $look['sure']) {
            (new Dns($rules))->isWild($domain->name, $wanted) ? $domain->needs = 'unsure' : $domain->proof = 'points';
        }
    }

    /** The nearest domain above this one that belongs to somebody else. */
    private function above(Domain $domain): ?Host
    {
        $above = Name::above($domain->name);

        return $above === [] ? null : Host::query()->whereIn('host', $above)->get()->sortByDesc(fn (Host $host): int => strlen($host->host))->first(fn (Host $host): bool => $host->owner_id !== $domain->server->owner_id);
    }

    private function take(string $name, Domain $domain, Rules $rules): bool
    {
        for ($try = 0; $try < 2; $try++) {
            $there = Host::query()->with('domain.server.node')->where('host', $name)->first();
            if ($there?->domain_id === $domain->id) {
                return true;
            }
            if ($there === null) {
                try {
                    Host::query()->create(['host' => $name, 'domain_id' => $domain->id, 'owner_id' => $domain->server->owner_id]);

                    return true;
                } catch (UniqueConstraintViolationException) {
                    // Two at the same moment: the other one was quicker, so look again.
                    continue;
                }
            }
            if (! $this->isStronger($domain, $there->domain, $rules)) {
                return false;
            }
            $other = $there->domain;
            Nodes::takeOff($there);
            $there->delete();
            if ($name === $other->name) {
                $other->hosts->each(fn (Host $host) => $host->is($there) || Nodes::takeOff($host));
                $other->update(['state' => 'problem', 'problem' => 'taken', 'proof' => null, 'unproved_at' => now(), 'needs' => 'before', 'done' => null, 'due_at' => null]);
                $other->hosts()->get()->each->delete();
                if ($other->server !== null) {
                    Activity::event('server:proxy.lost')->subject($other->server)->property('name', Name::shown($other->name))->log();
                    rescue(fn () => $other->server->user?->notify(new Letter(Name::shown($other->name), $other->server->name, url("/server/{$other->server->uuidShort}/web-domains"))));
                }
            }
        }

        return false;
    }

    /** A TXT record beats a domain that only leads here, because anybody on this node could have said that it is his. */
    private function isStronger(Domain $new, Domain $old, Rules $rules): bool
    {
        if (in_array($old->proof, ['own', 'subdomain'], true) || $old->server === null) {
            return false;
        }
        $this->look($old, $rules);
        $old->save();
        if (($old->look['text'] ?? '') !== 'missing') {
            return false;
        }

        return $new->proof === 'txt' || ! in_array($old->look['hosts'][$old->name]['verdict'], ['right', 'cdn', 'spreading', 'unknown', 'no_place'], true);
    }

    private function switchOn(Domain $domain, Rules $rules): void
    {
        $server = $domain->server;
        $isOn = $domain->hosts->contains(fn (Host $host): bool => $host->host === $domain->name && $host->node_id !== null);
        $leadsHere = $this->leadsHere($domain, $domain->name);
        if (! $leadsHere) {
            $verdict = $domain->look['hosts'][$domain->name]['verdict'];
            // An answer that did not come says nothing about the domain.
            if ($isOn && ! in_array($verdict, ['unknown', 'spreading', 'no_place'], true)) {
                $domain->astray_at ??= now();
                if ($domain->astray_at->lt(now()->subHours(self::ASTRAY))) {
                    $this->takeOff($domain);
                    $isOn = false;
                    if ($domain->proof === 'points') {
                        // The record was the proof. When it leads here again, it may be somebody else's.
                        $domain->fill(['proof' => null, 'unproved_at' => now()]);
                        $domain->hosts->each(fn (Host $host) => $host->delete());
                    }
                }
            }
            if (! $isOn) {
                $this->finish($domain, $domain->astray_at === null ? 'waiting' : 'problem', $domain->astray_at === null ? null : 'astray', $domain->created_at->gt(now()->subHours(2)) ? 1 : 15);

                return;
            }
        } else {
            $domain->astray_at = null;
        }
        if ($domain->problem === 'certificate' && ! $isOn && ($domain->due_at === null || $domain->due_at->isFuture())) {
            // Resting after a failure.
            $this->finish($domain, 'problem', 'certificate', $domain->due_at === null ? null : (int) ceil(now()->diffInMinutes($domain->due_at)));

            return;
        }

        $program = Program::of($server);
        if ($why = $program->whyNot('proxy')) {
            throw new Trouble($why);
        }
        $offers = Nodes::offers($server)['options'];
        if ($domain->hash !== null && ! in_array('password', $offers, true)) {
            // Never open a page that was meant to be closed.
            $this->takeOff($domain);
            $this->finish($domain, 'problem', 'no_password', 60);

            return;
        }
        // Asking would only fail, and every failure counts at Let's Encrypt.
        if (! $isOn && Nodes::offers($server)['certificates'] !== 'internal' && (new Dns($rules))->isForbiddenByCaa($domain->name)) {
            $this->takeOff($domain);
            $this->finish($domain, 'problem', 'caa', 15);

            return;
        }
        $there = array_column($program->names(), null, 'name');
        $sum = $domain->sum();
        foreach ($domain->names() as $name) {
            $host = $domain->hosts->firstWhere('host', $name);
            if ($host === null || ($host->node_id === null && ! $this->leadsHere($domain, $name))) {
                continue;
            }
            if ($host->node_id !== null && isset($there[$name]) && (int) $there[$name]['port'] === $domain->port && $domain->done === $sum && ($name !== $domain->name || ! in_array('silent', $offers, true) || ($there[$name]['silent'] ?? true))) {
                continue;
            }
            if ($host->node_id === null && ($full = $this->whyWait($name, $server, $rules)) !== null) {
                if ($name === $domain->name) {
                    $this->finish($domain, 'waiting', $full, $full === 'weekly' ? 360 : 30);

                    return;
                }

                continue;
            }
            $options = [];
            if ($domain->hash !== null) {
                $options['password'] = ['user' => (string) $domain->user, 'hash' => $domain->hash];
            }
            if ($domain->headers && in_array('headers', $offers, true)) {
                $options['headers'] = $domain->headers;
            }
            if (in_array('silent', $offers, true)) {
                $options['silent'] = Pages::of('silent');
            }
            if ($name !== $domain->name && in_array('to', $offers, true)) {
                $options = ['to' => $domain->name];
            }
            $options += $this->mark($server);
            if (self::isOff()) {
                return;
            }
            Names::placed($name, $server->node_id, $server->uuid);
            try {
                $options === [] ? $program->setName($name, $domain->port) : $program->setName($name, $domain->port, $options);
            } catch (Trouble $trouble) {
                $problem = ['name_kept' => 'forbidden', 'name_taken' => 'on_node', 'port_kept' => 'port_kept'][$trouble->reason] ?? null;
                if ($problem === null) {
                    throw $trouble;
                }
                $this->takeOff($domain);
                $this->finish($domain, 'problem', $problem, 60);

                return;
            }
            $host->update(['node_id' => $server->node_id, 'server_uuid' => $server->uuid]);
            if (self::isOff()) {
                // Switched off in this very moment.
                Nodes::takeOff($host);

                return;
            }
            if ($name === $domain->name && ! $isOn) {
                $domain->started_at = now();
            }
        }
        $domain->done = $sum;
        $this->readCertificates($domain, $program);
    }

    private function readCertificates(Domain $domain, Program $program): void
    {
        $there = array_column($program->names(), null, 'name');
        foreach ($domain->hosts as $host) {
            $now = $there[$host->host] ?? null;
            if ($host->node_id !== null) {
                $host->update(['ready' => (bool) ($now['ready'] ?? false), 'until' => isset($now['until']) ? now()->setTimestamp((int) $now['until']) : null]);
                $host->ready && DB::table('proxy_asks')->where(['host' => $host->host, 'node_id' => $host->node_id])->update(['until' => $host->until ?? now()->addDays(30)]);
            }
        }
        $first = $domain->hosts->firstWhere('host', $domain->name);
        if ($first?->ready) {
            $domain->tries = 0;
            // Something is not perfect yet, such as www: look again soon, but not for ever.
            $isWhole = $domain->hosts->every(fn (Host $host): bool => $host->ready) && count($domain->hosts) === count($domain->names());
            $this->finish($domain, 'on', null, $isWhole && $domain->astray_at === null ? 360 : ($domain->started_at?->gt(now()->subHours(2)) ? 2 : 60));

            return;
        }
        if ($domain->started_at?->gt(now()->subMinutes(self::PATIENCE))) {
            $this->finish($domain, 'starting', null, 1);

            return;
        }
        // Caddy would go on trying. Every failure counts at Let's Encrypt, so we take it off and rest.
        $this->takeOff($domain);
        $rest = self::REST[$domain->tries] ?? null;
        $domain->tries = min($domain->tries + 1, 1000);
        $this->finish($domain, 'problem', 'certificate', $rest === null ? null : $rest * 60);
    }

    /**
     * Within the limits of Let's Encrypt, so that nobody uses them up for all? Counts it when nothing is in the way. A certificate that is still good lies
     * on the node, so switching on again asks for nothing.
     */
    private function whyWait(string $name, Server $server, Rules $rules): ?string
    {
        return Cache::lock('proxy:asks', 10)->block(5, function () use ($name, $server, $rules): ?string {
            $asks = fn (string $column, mixed $value) => DB::table('proxy_asks')->where($column, $value);
            if ($asks('host', $name)->where('node_id', $server->node_id)->where('until', '>', now())->exists()) {
                return null;
            }
            [$hour, $day, $week] = [now()->subHour(), now()->subDay(), now()->subDays(7)];
            $base = Name::base($name);
            $why = match (true) {
                $asks('host', $name)->where('at', '>', $week)->count() >= 5, $asks('base', $base)->where('at', '>', $week)->distinct()->count('host') >= $rules->get('weekly') => 'weekly',
                $asks('owner_id', $server->owner_id)->where('at', '>', $hour)->count() >= $rules->get('person_hour'), $asks('owner_id', $server->owner_id)->where('at', '>', $day)->count() >= $rules->get('person_day') => 'person_full',
                $asks('node_id', $server->node_id)->where('at', '>', $hour)->count() >= $rules->get('node_hour'), $asks('node_id', $server->node_id)->where('at', '>', $day)->count() >= $rules->get('node_day') => 'node_full',
                default => null,
            };
            $why ?? DB::table('proxy_asks')->insert(['host' => $name, 'base' => $base, 'node_id' => $server->node_id, 'owner_id' => $server->owner_id, 'at' => now()]);

            return $why;
        });
    }

    /** @param (callable(Host): bool)|null $which */
    private function takeOff(Domain $domain, ?callable $which = null): void
    {
        $which === null && app(Tunnels::class)->takeOff($domain);
        $this->takeOffNodes($domain, $which);
    }

    /** @param (callable(Host): bool)|null $which */
    private function takeOffNodes(Domain $domain, ?callable $which = null): void
    {
        // The one with www first: it may lead to the other.
        foreach ($domain->hosts->sortByDesc(fn (Host $host): int => strlen($host->host)) as $host) {
            if ($host->node_id !== null && ($which === null || $which($host))) {
                Nodes::takeOff($host);
                $host->host === $domain->name && $domain->done = null;
            }
            if (! in_array($host->host, $domain->names(), true)) {
                $host->delete();
            }
        }
    }

    /** @param int|null $minutes until the next look; empty: only when something changes */
    private function finish(Domain $domain, string $state, ?string $problem, ?int $minutes): void
    {
        if ($domain->state !== 'going' && Domain::query()->whereKey($domain->id)->value('state') === 'going') {
            // Somebody removed it meanwhile. That stays so, and the next run does it.
            return;
        }
        if (in_array($state, ['paused', 'suspended', 'problem'], true) || $problem !== null) {
            $domain->done = $domain->sum();
        }
        $domain->fill(['state' => $state, 'problem' => $problem, 'said' => null, 'due_at' => $minutes === null ? null : now()->addMinutes($minutes)])->save();
    }

    /**
     * The run of every minute: what is due, and servers that changed without a word to us.
     *
     * @return array{looked: int, settled: int}
     */
    public function run(bool $all = false, ?int $seconds = 50): array
    {
        $count = ['looked' => 0, 'settled' => 0];
        if (self::isOff()) {
            return $count;
        }
        $end = $seconds === null ? null : microtime(true) + $seconds;
        rescue(fn () => Names::compare($all));
        rescue(fn () => app(Tunnels::class)->tidy($all));
        DB::table('proxy_used')->where('at', '<', now()->subDays(self::REMEMBERED))->delete();
        DB::table('proxy_asks')->where('at', '<', now()->subDays(120))->delete();
        foreach (Domain::query()->with(['server', 'allocation'])->orderByRaw("server_id is not null and state <> 'going', due_at is null, due_at")->orderBy('id')->get() as $domain) {
            $count['looked']++;
            $isDue = $domain->due_at !== null && $domain->due_at->isPast();
            $isNews = $domain->server === null || ($domain->done !== null && $domain->done !== $domain->sum());
            if (! $all && ! $isDue && ! $isNews) {
                continue;
            }
            try {
                $this->settle($domain) && $count['settled']++;
            } catch (Throwable $error) {
                report($error);
                $domain->newQuery()->whereKey($domain->id)->update(['due_at' => now()->addHour()]);
            }
            if ($end !== null && microtime(true) > $end) {
                break;
            }
        }

        return $count;
    }

    /** Takes everything off the nodes, because nobody will look after it. Comes back when the extension is switched on again. */
    public function leave(): void
    {
        Cache::put(self::LEFT, true, 900);
        // Somebody waits for this. Once Cloudflare is silent, the names there are not tried one by one.
        $isSilent = false;
        foreach (Domain::query()->with('hosts')->get() as $domain) {
            Cache::put(self::LEFT, true, 900);
            $lock = $this->lock($domain);
            try {
                // Whoever is at it right now may finish first.
                $lock->block(30);
                $domain->load('hosts');
                $isSilent ? $this->takeOffNodes($domain) : $this->takeOff($domain);
            } catch (Refused $refused) {
                $isSilent = $isSilent || $refused->reason === 'cf_silent';
                rescue(fn () => $this->takeOffNodes($domain));
            } catch (Throwable $error) {
                report($error);
            } finally {
                $lock->release();
            }
        }
        Domain::query()->whereIn('state', ['on', 'starting'])->update(['state' => 'waiting', 'done' => null, 'due_at' => now()]);
    }

    /** The extension goes for good: its tunnels and the key of the owner as well. The program on the machines is taken away there. */
    public function leaveCloudflare(): void
    {
        $isSilent = false;
        foreach (Tunnel::query()->get() as $tunnel) {
            try {
                $isSilent || app(Tunnels::class)->remove($tunnel);
            } catch (Refused $refused) {
                $isSilent = $refused->reason === 'cf_silent';
            }
            // The only place left to say it: our pages are gone in a moment.
            $tunnel->exists && Log::warning("[extension proxy] The tunnel $tunnel->tunnel and its records stay at Cloudflare, which did not let them go. Delete them there.");
        }
        Cloudflare::forget();
    }

    /**
     * Asked by the scheduler every minute, before anything is started: is there something to do? A domain is due, or the look at everything
     * is due, which finds what nobody told us about. False as well while the tables are not there.
     */
    public static function waits(): bool
    {
        return rescue(fn (): bool => DB::table('proxy_domains')->where('due_at', '<=', now())->exists()
            || (! Cache::has(self::LOOKED) && (DB::table('proxy_domains')->exists() || DB::table('proxy_placed')->exists() || DB::table('proxy_tunnels')->exists() || DB::table('proxy_left')->exists())), false, false);
    }

    /** @param callable(\Illuminate\Database\Eloquent\Builder<Domain>): \Illuminate\Database\Eloquent\Builder<Domain> $which */
    public static function nudge(callable $which): void
    {
        DB::afterCommit(function () use ($which): void {
            foreach ($which(Domain::query())->pluck('id') as $id) {
                SettleDomain::dispatch((int) $id);
            }
        });
    }
}
