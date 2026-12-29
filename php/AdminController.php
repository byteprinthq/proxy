<?php

declare(strict_types=1);

namespace WebDomains;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;

final readonly class AdminController
{
    public function index(): JsonResponse
    {
        $all = Rules::now()->all;

        return new JsonResponse([
            'rules' => ['addresses' => (object) $all['addresses']] + $all,
            'eggs' => Egg::query()->orderBy('name')->get(['id', 'name']),
            'nodes' => Node::query()->orderBy('name')->get(['id', 'name']),
            'kept' => Rules::kept(),
            'subdomains' => Subdomains::isThere() ? Subdomains::domains() : null,
        ]);
    }

    /** The state of the program on every node. By itself, because a node that does not answer takes a moment. */
    public function nodes(): JsonResponse
    {
        $rules = Rules::now();
        $counts = DB::table('proxy_hosts')->whereNotNull('node_id')->groupBy('node_id')->selectRaw('node_id, count(*) as many')->pluck('many', 'node_id');

        return new JsonResponse(['nodes' => Node::query()->orderBy('name')->get()->map(function (Node $node) use ($rules, $counts): array {
            $why = Program::on($node)->lookAgain()->whyNot('proxy');
            cache()->forget("proxy:offers:$node->id");
            $offers = $why === null ? Nodes::offers($node) : null;

            return [
                'id' => $node->id, 'name' => $node->name, 'on' => $rules->coversNode($node->id), 'why' => $why === null ? (($held = Nodes::held($offers)) === null ? null : (string) $held) : (new Trouble($why))->getMessage(), 'missing' => $why === 'missing',
                'addresses' => $rules->addresses($node), 'internal' => ($offers['certificates'] ?? '') === 'internal', 'names' => (int) ($counts[$node->id] ?? 0),
            ];
        })]);
    }

    public function save(Request $request): JsonResponse
    {
        $domain = function (string $field, mixed $value, Closure $fail): void {
            if (is_string($value) && ! preg_match('/^(?=.{1,191}$)(?:[a-z0-9*](?:[a-z0-9*-]*[a-z0-9*])?\.)*[a-z0-9*](?:[a-z0-9*-]*[a-z0-9*])?$/', $value)) {
                $fail((string) trans('ext-proxy::ui.why.not_a_name'));
            }
        };
        $ending = function (string $field, mixed $value, Closure $fail): void {
            is_string($value) && Suffixes::isOne($value) && $fail((string) trans('ext-proxy::ui.why.ending'));
        };
        $numbers = ['limit', 'weekly', 'person_hour', 'person_day', 'node_hour', 'node_day'];
        $rules = $request->validate([
            'open' => 'required|boolean', 'limit' => 'required|integer|min:0|max:1000', 'weekly' => 'required|integer|min:1|max:50', 'txt' => 'required|boolean',
            // What Let's Encrypt allows an account: 300 in three hours.
            'person_hour' => 'required|integer|min:1|max:100', 'person_day' => 'required|integer|min:1|max:2400', 'node_hour' => 'required|integer|min:1|max:100', 'node_day' => 'required|integer|min:1|max:2400',
            'eggs' => 'present|array', 'eggs.*' => 'integer|exists:eggs,id', 'nodes' => 'present|array', 'nodes.*' => 'integer|exists:nodes,id',
            'addresses' => 'present|array', 'addresses.*' => ['nullable', 'string', 'max:300', function (string $field, mixed $value, Closure $fail): void {
                foreach (is_string($value) ? Rules::split($value) : [] as $one) {
                    if (! filter_var($one, FILTER_VALIDATE_IP) && ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', $one)) {
                        $fail((string) trans('ext-proxy::ui.why.bad_address'));

                        return;
                    }
                }
            }],
            'blocked' => 'present|array|max:2000', 'blocked.*' => ['string', $domain],
            'own' => 'present|array|max:100', 'own.*.name' => ['required', 'string', 'distinct', 'not_regex:/\*/', 'regex:/\./', $domain, $ending], 'own.*.open' => 'required|boolean',
            'resolver' => 'present|nullable|ip', 'inside' => 'nullable|ip',
        ], ['ip' => (string) trans('ext-proxy::ui.why.bad_ip')], array_map(fn (string $word): string => (string) trans("ext-proxy::ui.admin.$word"), [...array_combine($numbers, $numbers), 'resolver' => 'resolver', 'inside' => 'inside', 'own.*.name' => 'own', 'blocked.*' => 'blocked']));
        foreach (['eggs', 'nodes'] as $list) {
            $rules[$list] = array_values(array_map(intval(...), $rules[$list]));
        }
        $rules = [
            ...array_map(intval(...), array_intersect_key($rules, array_flip($numbers))), 'open' => (bool) $rules['open'], 'txt' => (bool) $rules['txt'], 'resolver' => (string) $rules['resolver'],
            'addresses' => array_filter(array_map(fn (?string $one): string => implode(', ', Rules::split((string) $one)), $rules['addresses'])),
            'blocked' => array_values(array_unique($rules['blocked'])), 'own' => array_map(fn (array $one): array => ['name' => $one['name'], 'open' => (bool) $one['open']], array_values($rules['own'])),
        ] + $rules;
        $before = Rules::now()->all;
        $rules['inside'] = (string) (($rules['inside'] ?? null) ?: Rules::START['inside']);
        $changed = array_keys(array_filter($rules, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            Rules::save($rules);
            Activity::event('admin:proxy.settings')->property('changed', implode(', ', $changed))->log();
            if (in_array('inside', $changed, true)) {
                foreach (Tunnel::query()->get() as $tunnel) {
                    rescue(fn () => app(Tunnels::class)->tell($tunnel));
                }
            }
            // Domains that may no longer be used, or may again.
            if (array_intersect(['nodes', 'blocked', 'own', 'addresses'], $changed)) {
                Domain::query()->whereNotIn('state', ['going', 'paused', 'suspended'])->whereNot(fn ($one) => $one->where('problem', 'certificate')->orWhere('problem', 'taken'))->update(['due_at' => now()]);
            }
        }

        return $this->index();
    }

    public function domains(Request $request): JsonResponse
    {
        $asked = $request->validate(['search' => 'nullable|string|max:191', 'troubled' => 'nullable|boolean', 'page' => 'nullable|integer|min:1|max:100000']);
        $search = mb_strtolower(trim($asked['search'] ?? ''));
        $page = Domain::query()->with(['hosts', 'allocation', 'server:id,uuid,uuidShort,name,node_id', 'server.node:id,name', 'maker:id,username'])
            ->when($request->boolean('troubled'), fn ($domains) => $domains->whereIn('state', ['problem', 'going']))
            ->when($search !== '', function ($domains) use ($search): void {
                $like = fn (string $text): string => '%'.addcslashes($text, '%_\\').'%';
                $domains->where(fn ($either) => $either->where('name', 'like', $like(idn_to_ascii($search) ?: $search))->orWhere('server_name', 'like', $like($search))->orWhereHas('maker', fn ($maker) => $maker->where('username', 'like', $like($search))));
            })
            ->orderBy('name')->orderBy('id')->paginate(25);

        return new JsonResponse(['total' => $page->total(), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'domains' => collect($page->items())->map(fn (Domain $domain): array => Shown::of($domain) + [
            'server' => $domain->server_name, 'server_id' => $domain->server_id, 'node' => $domain->server?->node?->name, 'maker' => $domain->maker?->username, 'maker_id' => $domain->user_id, 'address' => $domain->allocation === null ? null : "{$domain->allocation->alias}:{$domain->allocation->port}",
        ])]);
    }

    public function again(int $domain): JsonResponse
    {
        $domain = Domain::query()->findOrFail($domain);
        $domain->problem === 'certificate' && $domain->update(['due_at' => now()->subSecond()]);
        Keeper::ask($domain);

        return new JsonResponse(Shown::of($domain->load('hosts')));
    }

    /** `force`: forget it although the node does not answer. The name is taken off there as soon as it does. */
    public function destroy(Request $request, int $domain): JsonResponse
    {
        $domain = Domain::query()->with('server')->findOrFail($domain);
        $domain->update(['state' => 'going', 'due_at' => now()]);
        if ($request->boolean('force')) {
            // First what lies at Cloudflare. If it does not answer, a note stays, and the Keeper takes it away later.
            rescue(fn () => app(Tunnels::class)->takeOff($domain));
            $domain->delete();
        } else {
            Keeper::ask($domain);
        }
        $name = Name::shown($domain->name);
        $domain->server === null || Activity::event('server:proxy.delete')->subject($domain->server)->property('name', $name)->log();
        Activity::event('admin:proxy.delete')->property(['name' => $name, 'server' => $domain->server_name])->log();

        return new JsonResponse(status: 202);
    }
}
