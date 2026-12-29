<?php

declare(strict_types=1);

namespace WebDomains;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Node\Program;
use Node\Trouble;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;

final readonly class ServerController
{
    /** Refused by the program on the node, because they belong to the connection or to Caddy. */
    private const array KEPT_HEADERS = ['connection', 'content-encoding', 'content-length', 'content-range', 'content-type', 'date', 'keep-alive', 'location', 'trailer', 'transfer-encoding', 'upgrade', 'www-authenticate'];

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $rules = Rules::now();
        $why = Program::of($server)->whyNot('proxy');
        $offers = $why === null ? Nodes::offers($server) : null;
        $domains = $this->domains($server)->with(['hosts', 'allocation'])->orderBy('id')->get();
        $seesPorts = $request->user()->can('allocation.read', $server);
        $limit = self::limit($server, $rules);
        // Through Cloudflare nothing is needed on the node but the tunnel.
        $held = $offers === null ? null : Nodes::held($offers);
        $tunnel = $rules->coversNode($server->node_id) && Tunnels::of($server->node_id) !== null ? Tunnels::open($rules) : null;
        $ways = [...($why === null && $held === null ? ['node'] : []), ...($tunnel === null ? [] : ['tunnel'])];

        return new JsonResponse([
            'domains' => $domains->map(fn (Domain $domain): array => $this->show($domain, $seesPorts)),
            'why' => $ways !== [] ? null : ($why === null ? (string) $held : (new Trouble($why))->getMessage()),
            'ways' => $ways, 'tunnel' => $tunnel ?? [],
            // Whether new ones may be made: by the owner's rules, and how many.
            'open' => $rules->covers($server),
            'limit' => $limit ?: null,
            'left' => $limit === 0 ? null : max(0, $limit - $domains->where('state', '!=', 'going')->count()),
            'own' => array_values(array_column(array_filter($rules->get('own'), fn (array $one): bool => $one['open']), 'name')),
            'offers' => $offers['options'] ?? [],
            'internal' => ($offers['certificates'] ?? '') === 'internal',
            'allocations' => $seesPorts ? $server->allocations()->orderBy('port')->get()->map(fn (Allocation $one): array => ['id' => $one->id, 'address' => "$one->alias:$one->port", 'main' => $one->id === $server->allocation_id]) : [],
            'can' => ['update' => $this->can($request, $server, 'update')],
        ]);
    }

    /** Only on a domain of the owner that lies in the connected account: nobody else's record could lead into this tunnel. */
    private static function mayLead(string $name, Server $server, ?string $proof): void
    {
        $why = in_array($proof, ['own', 'subdomain'], true) ? Tunnels::whyNot($name, $server) : 'tunnel_zone';
        $why === null || throw new Refused($why);
    }

    /** Domains this server may have: the setting of Web Domains or the plan of the server, whichever is less. 0: no limit. */
    private static function limit(Server $server, Rules $rules): int
    {
        $limits = array_filter([(int) $rules->get('limit'), (int) Allowed::limit($server, 'domains', 0)]);

        return $limits === [] ? 0 : min($limits);
    }

    public function store(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'update');
        $asked = $request->validate(['name' => 'required|string|max:255', 'www' => 'boolean', 'allocation' => 'required|integer', 'via' => 'in:node,tunnel']);
        $isTunnel = ($asked['via'] ?? 'node') === 'tunnel';
        $rules = Rules::now();
        $rules->covers($server) || throw new Refused('closed', status: 403);
        if (! $isTunnel) {
            if ($why = Program::of($server)->whyNot('proxy')) {
                throw new Trouble($why);
            }
            // Looked at afresh: the owner of the machine may just have made the ports free, or have started something on them.
            cache()->forget("proxy:offers:$server->node_id");
            ($held = Nodes::held(Nodes::offers($server))) === null || throw $held;
        }
        $name = Name::read($asked['name']);
        $proof = $rules->look($name, $server, (bool) $request->user()->root_admin);
        if ($proof !== null && Host::query()->where('host', $name)->whereHas('domain', fn ($domain) => $domain->where('server_id', '!=', $server->id))->exists()) {
            throw new Refused('taken', status: 409);
        }
        $isTunnel && self::mayLead($name, $server, $proof);
        if (! $isTunnel && Name::isInside($name) && Nodes::offers($server)['certificates'] !== 'internal') {
            throw new Refused('inside');
        }
        $allocation = $this->allocation($server, (int) $asked['allocation']);
        // A name below a domain of the owner is one name. www in front of it would be another.
        $www = $proof === null && ($asked['www'] ?? false) && ! str_starts_with($name, 'www.');

        $domain = Cache::lock("proxy:server:$server->id", 10)->block(5, function () use ($request, $server, $rules, $name, $www, $allocation, $proof, $isTunnel): Domain {
            $limit = self::limit($server, $rules);
            if ($limit > 0 && $this->domains($server)->whereNot('state', 'going')->count() >= $limit) {
                throw new Refused('limit', ['count' => $limit]);
            }
            try {
                return Domain::query()->create([
                    'name' => $name, 'via' => $isTunnel ? 'tunnel' : 'node', 'www' => $www, 'server_id' => $server->id, 'server_name' => $server->name, 'allocation_id' => $allocation->id, 'port' => $allocation->port, 'main' => $allocation->id === $server->allocation_id,
                    'user_id' => $request->user()->id, 'code' => Str::random(32), 'proof' => $proof, 'due_at' => now()->addMinute(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new Refused('here', status: 409);
            }
        });
        // Should it not answer now, the job looks instead.
        $proof === null && rescue(fn () => app(Keeper::class)->glance($domain->setRelation('server', $server), $rules));
        Keeper::ask($domain);
        Activity::event('server:proxy.create')->subject($server)->property(['name' => Name::shown($name), 'address' => "$allocation->alias:$allocation->port"])->log();

        return new JsonResponse($this->show($domain->refresh()->load(['hosts', 'allocation']), true), 201);
    }

    public function update(Request $request, Server $server, int $domain): JsonResponse
    {
        $this->may($request, $server, 'update');
        $domain = $this->domains($server)->whereNot('state', 'going')->findOrFail($domain);
        $asked = $request->validate([
            'via' => 'in:node,tunnel', 'allocation' => 'integer', 'www' => 'boolean', 'paused' => 'boolean',
            'user' => ['nullable', 'string', 'max:60', 'regex:/^[^:{}\p{C}]+$/u'],
            // bcrypt reads 72 bytes and no more.
            'password' => ['nullable', 'string', 'min:8', function (string $field, mixed $value, Closure $fail): void {
                is_string($value) && strlen($value) > 72 && $fail((string) trans('ext-proxy::ui.why.long_password'));
            }],
            'headers' => 'array|max:20', 'headers.*' => 'string|max:1000',
        ]);
        $offers = Nodes::offers($server)['options'];
        $changed = [];
        if (isset($asked['allocation']) && (int) $asked['allocation'] !== $domain->allocation_id) {
            $allocation = $this->allocation($server, (int) $asked['allocation']);
            $domain->fill(['allocation_id' => $allocation->id, 'port' => $allocation->port, 'main' => $allocation->id === $server->allocation_id]);
            $changed[] = 'port';
        }
        if (isset($asked['via']) && $asked['via'] !== $domain->via) {
            if ($asked['via'] === 'tunnel') {
                self::mayLead($domain->name, $server, $domain->proof);
                // Cloudflare would show the page to everybody.
                $domain->hash === null || array_key_exists('user', $asked) || throw new Refused('tunnel_password');
            } elseif ($why = Program::of($server)->whyNot('proxy')) {
                throw new Trouble($why);
            }
            $domain->fill(['via' => $asked['via'], 'headers' => $asked['via'] === 'tunnel' ? null : $domain->headers]);
            $changed[] = 'way';
        }
        $domain->via === 'tunnel' && (filled($asked['user'] ?? null) || ! empty($asked['headers'])) && throw new Refused('tunnel_plain');
        if (isset($asked['www']) && $request->boolean('www') !== $domain->www) {
            if ($asked['www'] && (str_starts_with($domain->name, 'www.') || in_array($domain->proof, ['own', 'subdomain'], true))) {
                throw new Refused('no_www');
            }
            $domain->www = $request->boolean('www');
            $changed[] = 'www';
        }
        if (isset($asked['paused']) && $request->boolean('paused') !== $domain->paused) {
            $domain->paused = $request->boolean('paused');
            $changed[] = $asked['paused'] ? 'pause' : 'resume';
        }
        if (array_key_exists('user', $asked)) {
            if (blank($asked['user'])) {
                $domain->hash !== null && $changed[] = 'password';
                $domain->fill(['user' => null, 'hash' => null]);
            } else {
                in_array('password', $offers, true) || throw new Refused('not_offered');
                if (blank($asked['password'] ?? null) && $domain->hash === null) {
                    throw new Refused('password_needed');
                }
                if (filled($asked['password'] ?? null)) {
                    $domain->hash = password_hash($asked['password'], PASSWORD_BCRYPT, ['cost' => 10]);
                }
                $domain->user = $asked['user'];
                $domain->isDirty(['user', 'hash']) && $changed[] = 'password';
            }
        }
        if (isset($asked['headers'])) {
            $headers = $this->headers($asked['headers']);
            $headers === [] || in_array('headers', $offers, true) || throw new Refused('not_offered');
            if ($headers !== ($domain->headers ?? [])) {
                $domain->headers = $headers ?: null;
                $changed[] = 'headers';
            }
        }
        if ($changed !== []) {
            $domain->due_at = now();
            $domain->save();
            Keeper::ask($domain);
            foreach (array_intersect(['pause', 'resume'], $changed) as $what) {
                Activity::event("server:proxy.$what")->subject($server)->property('name', Name::shown($domain->name))->log();
            }
            // Which part was changed. A password is never written down.
            if ($rest = array_values(array_diff($changed, ['pause', 'resume']))) {
                Activity::event('server:proxy.update')->subject($server)->property(['name' => Name::shown($domain->name), 'changed' => implode(', ', $rest)])->log();
            }
        }

        return new JsonResponse($this->show($domain->refresh()->load(['hosts', 'allocation']), true));
    }

    /** Has it looked at now. `again`: also after a certificate failed, but not more than once an hour. */
    public function check(Request $request, Server $server, int $domain): JsonResponse
    {
        $this->may($request, $server, 'update');
        $domain = $this->domains($server)->findOrFail($domain);
        if ($request->boolean('again') && $domain->problem === 'certificate') {
            if (! Cache::add("proxy:again:$domain->id", true, 3600)) {
                throw new Refused('rest', status: 429);
            }
            $domain->update(['due_at' => now()->subSecond()]);
        }
        if ($request->boolean('again') || $domain->looked_at === null || $domain->looked_at->lt(now()->subSeconds(5))) {
            Keeper::isLooking($domain) || Keeper::ask($domain);
        }

        return new JsonResponse($this->show($domain->load(['hosts', 'allocation']), true));
    }

    public function answers(Request $request, Server $server, int $domain): JsonResponse
    {
        $this->may($request, $server, 'view');
        $domain = $this->domains($server)->with('server.node')->where('state', 'on')->findOrFail($domain);

        return new JsonResponse(['answers' => Cache::remember("proxy:answers:$domain->id:$domain->port", 10, fn (): string => Nodes::answers($domain))]);
    }

    public function destroy(Request $request, Server $server, int $domain): JsonResponse
    {
        $this->may($request, $server, 'update');
        $domain = $this->domains($server)->findOrFail($domain);
        if ($domain->state !== 'going') {
            $domain->update(['state' => 'going', 'due_at' => now()]);
            Activity::event('server:proxy.delete')->subject($server)->property('name', Name::shown($domain->name))->log();
        }
        Keeper::ask($domain);

        return new JsonResponse(status: 202);
    }

    /** The word of the person who has a domain about a name below it that somebody else asks for. */
    public function allow(Request $request, Server $server, int $domain, int $other): JsonResponse
    {
        $this->may($request, $server, 'update');
        $allow = $request->validate(['allow' => 'required|boolean'])['allow'];
        $domain = $this->domains($server)->whereNotNull('proof')->with(['hosts', 'allocation'])->findOrFail($domain);
        $other = $this->below($domain)->findOrFail($other);
        $other->update(['allowed_by' => $allow ? $server->owner_id : null, 'due_at' => now()]);
        Activity::event('server:proxy.'.($allow ? 'allow' : 'disallow'))->subject($server)->property(['name' => Name::shown($other->name), 'server' => $other->server_name])->log();
        Keeper::ask($other);

        return new JsonResponse($this->show($domain, true));
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Domain> names below this domain that need its word */
    private function below(Domain $domain)
    {
        return Domain::query()->whereIn('under', $domain->hosts->pluck('host'))->where(fn ($either) => $either->whereNull('proof')->orWhere('proof', 'holder'))->whereNot('state', 'going');
    }

    /**
     * @param  array<mixed>  $typed
     * @return array<string, string>
     */
    private function headers(array $typed): array
    {
        $headers = [];
        foreach ($typed as $name => $value) {
            $name = trim((string) $name);
            if (! preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/', $name) || in_array(strtolower($name), self::KEPT_HEADERS, true)) {
                throw new Refused('header', ['name' => mb_substr($name, 0, 64)]);
            }
            // {} are placeholders of Caddy; signs that nobody sees and line ends of any kind could make a second header of it.
            $value = trim((string) $value);
            if (! preg_match('/^[^\p{C}\p{Zl}\p{Zp}{}]+$/u', $value)) {
                throw new Refused('header_value', ['name' => $name]);
            }
            $headers[$name] = $value;
        }

        return $headers;
    }

    private function can(Request $request, Server $server, string $right): bool
    {
        $user = $request->user();

        // Whoever decides where a domain leads has to see the ports of the server.
        return $user->can('ext.proxy.view', $server) && ($right === 'view' || ($user->can("ext.proxy.$right", $server) && $user->can('allocation.read', $server)));
    }

    private function may(Request $request, Server $server, string $right): void
    {
        abort_unless($this->can($request, $server, $right), 403);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Domain> */
    private function domains(Server $server)
    {
        return Domain::query()->where('server_id', $server->id);
    }

    private function allocation(Server $server, int $id): Allocation
    {
        return $server->allocations()->find($id) ?? throw new Refused('allocation');
    }

    /** @return array<string, mixed> */
    private function show(Domain $domain, bool $seesPorts): array
    {
        $way = $domain->allocation;

        return Shown::of($domain) + [
            'below' => $domain->proof === null ? [] : $this->below($domain)->orderBy('id')->limit(50)->get()->map(fn (Domain $one): array => ['id' => $one->id, 'shown' => Name::shown($one->name), 'server' => $one->server_name, 'allowed' => $one->allowed_by === $domain->server?->owner_id]),
            'allocation' => $seesPorts ? $domain->allocation_id : null, 'address' => $seesPorts && $way !== null ? "$way->alias:$way->port" : null,
        ];
    }
}
