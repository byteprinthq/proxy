<?php

declare(strict_types=1);

namespace WebDomains;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/**
 * Every name we have ever set on a node, for 90 days after it was taken off. A name can stay behind when the node did not answer, or come back with an
 * old state of it. Then this list says that it is ours, and we take it off. Names that somebody else made are not in it and are never touched.
 */
final class Names
{
    /** Minutes in which a name that was written down may still be on its way. */
    private const int FRESH = 5;

    public static function placed(string $host, int $node, string $server): void
    {
        DB::table('proxy_placed')->upsert([['host' => $host, 'node_id' => $node, 'server_uuid' => $server, 'at' => now(), 'gone_at' => null]], ['node_id', 'server_uuid', 'host'], ['at', 'gone_at']);
    }

    /** Takes a name off a node. Fine when it is not there any more. */
    public static function takeOff(string $host, int $node, string $server): void
    {
        $where = Node::query()->find($node);
        if ($where !== null) {
            try {
                self::program($where, $server)->removeName($host);
            } catch (Trouble $trouble) {
                // No program on this node any more: nothing is left that could be taken off.
                if (! in_array($trouble->reason, ['not_found', 'missing'], true)) {
                    throw $trouble;
                }
            }
        }
        DB::table('proxy_placed')->where(['host' => $host, 'node_id' => $node, 'server_uuid' => $server])->update(['gone_at' => now()]);
    }

    /**
     * Compares the nodes with what we know. Each server is asked every ten minutes, or now.
     *
     * @return int how many names were taken off
     */
    public static function compare(bool $all = false): int
    {
        DB::table('proxy_placed')->where('gone_at', '<', now()->subDays(90))->delete();
        $count = 0;
        $silent = [];
        $nodes = [];
        foreach (DB::table('proxy_placed')->orderBy('id')->get()->groupBy(fn (object $one): string => "$one->node_id $one->server_uuid") as $place => $ours) {
            [$node, $server] = [(int) $ours[0]->node_id, (string) $ours[0]->server_uuid];
            $where = Node::query()->find($node);
            if ($where === null) {
                DB::table('proxy_placed')->where('node_id', $node)->delete();

                continue;
            }
            // Left behind for sure, or only to be looked at from time to time.
            $isLeft = $ours->contains(fn (object $one): bool => $one->gone_at === null && ! self::isKnown($one));
            if (isset($silent[$node]) || (! $isLeft && ! $all && ! Cache::add("proxy:compared:$place", true, 600))) {
                continue;
            }
            try {
                $program = self::program($where, $server);
                // One question for the whole node, where its program can answer it. The part of Node in the panel can be older than its program on the node.
                $nodes[$node] ??= method_exists(Program::class, 'allNames') && in_array('all', Nodes::offers($where)['options'], true) ? self::whole(fn (): array => Program::on($where)->allNames()) : false;
                $there = self::there($nodes[$node] === false ? null : array_filter($nodes[$node], fn (array $one): bool => $one['server'] === $server), $ours->pluck('host')->all(), $program->names(...));
                foreach ($ours as $one) {
                    if (self::isKnown($one)) {
                        // The way it had with an old state of the node: set it again.
                        isset($there[$one->host]) && Domain::query()->whereHas('hosts', fn ($hosts) => $hosts->where('host', $one->host))->whereNot('port', (int) $there[$one->host]['port'])->update(['done' => null, 'due_at' => now()]);
                        isset($there[$one->host]) || Domain::query()->whereIn('state', ['on', 'starting'])->whereHas('hosts', fn ($hosts) => $hosts->where('host', $one->host))->update(['due_at' => now()]);
                    } elseif (now()->subMinutes(self::FRESH)->gt($one->at) || $one->gone_at !== null) {
                        if (isset($there[$one->host])) {
                            self::takeOff($one->host, $node, $server);
                            $count++;
                        } elseif ($one->gone_at === null) {
                            DB::table('proxy_placed')->where('id', $one->id)->update(['gone_at' => now()]);
                        }
                    }
                }
            } catch (Trouble) {
                // It does not answer. The next run asks again.
                $silent[$node] = true;
                Cache::forget("proxy:compared:$place");
            }
        }

        return $count;
    }

    /**
     * The list of a whole node, or false where it is too long to be had in one answer: then each server is asked by itself.
     *
     * @param  Closure(): list<array<string, mixed>>  $ask
     * @return list<array<string, mixed>>|false
     */
    public static function whole(Closure $ask): array|false
    {
        try {
            return $ask();
        } catch (Trouble $trouble) {
            return $trouble->reason === 'too_many' ? false : throw $trouble;
        }
    }

    /**
     * The names of one server that are on the node, by name. A list of the whole node may have been cut (the program ends it at 4 MB, and an older part of
     * Node in the panel does not say so), so it never proves that a name is not there: only the server's own list does.
     *
     * @param  array<array<string, mixed>>|null  $listed  what the list of the node has of this server; null: there is none
     * @param  list<string>  $hosts  the names we look for
     * @param  Closure(): list<array<string, mixed>>  $own
     * @return array<string, array<string, mixed>>
     */
    public static function there(?array $listed, array $hosts, Closure $own): array
    {
        $there = array_column($listed ?? [], null, 'name');

        return $listed !== null && array_diff($hosts, array_keys($there)) === [] ? $there : $there + array_column($own(), null, 'name');
    }

    private static function isKnown(object $one): bool
    {
        return DB::table('proxy_hosts')->where(['host' => $one->host, 'node_id' => $one->node_id, 'server_uuid' => $one->server_uuid])->exists();
    }

    /** The server may be gone or live elsewhere; the program only needs its number and the node. */
    private static function program(Node $node, string $server): Program
    {
        return Program::of((new Server)->forceFill(['uuid' => $server, 'node_id' => $node->id])->setRelation('node', $node));
    }
}
