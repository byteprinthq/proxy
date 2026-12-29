<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Node;

/** Cloudflare Tunnel: the key of the owner, a tunnel for each node, and what a machine asks once with a code. */
final readonly class TunnelController
{
    /** The release of cloudflared the script gets, and its sums as GitHub gives them for it. */
    private const string CLOUDFLARED = '2026.12.2';

    /** Takes the program off a machine. */
    private const string REMOVE = "sudo sh -c 'systemctl disable --now bloxent-tunnel.service; rm -f /etc/systemd/system/bloxent-tunnel.service; rm -rf /usr/local/lib/bloxent-tunnel /etc/bloxent-tunnel; systemctl daemon-reload'";

    private const array SUMS = ['amd64' => '758796d8fdea3c095a6899865e50a7a80b99d12d63a6e0e881ac14dcb1da51c2', 'arm64' => '4dcab96c353485a9b7f3919c2762f2875560553469460c821a696b6f16e2d947'];

    public function index(): JsonResponse
    {
        $cloud = Cloudflare::connected(true);
        $why = null;
        $zones = [];
        try {
            $zones = array_keys($cloud?->zones() ?? []);
        } catch (Refused $refused) {
            $why = (string) $refused;
        }
        $tunnels = $cloud === null ? collect() : Tunnel::query()->where('account', $cloud->account)->get()->keyBy('node_id');
        $counts = Domain::query()->whereNotNull('carried')->groupBy('tunnel_id')->selectRaw('tunnel_id, count(*) as many')->pluck('many', 'tunnel_id');

        $nodes = Node::query()->orderBy('name')->get()->map(function (Node $node) use ($tunnels, $counts, &$why): array {
            $tunnel = $tunnels->get($node->id);
            $up = null;
            try {
                $up = $tunnel === null || $why !== null ? null : Tunnels::isUp($tunnel, true);
            } catch (Refused $refused) {
                if ($refused->reason === 'tunnel_none') {
                    // Somebody deleted it at Cloudflare. That is about this node alone.
                    $tunnel = null;
                } else {
                    // Cloudflare is away, which says nothing about the machine.
                    $why = (string) $refused;
                }
            }

            return ['id' => $node->id, 'name' => $node->name, 'made' => $tunnel !== null, 'up' => $up, 'names' => $tunnel === null ? 0 : (int) ($counts[$tunnel->id] ?? 0)];
        })->all();

        return new JsonResponse([
            'account' => $cloud?->name, 'zones' => $zones, 'why' => $why, 'nodes' => $nodes,
            // Nothing is fetched for this: root only runs what stands here.
            'remove' => self::REMOVE,
        ]);
    }

    /** The key is looked at, kept encrypted, and never shown again. */
    public function connect(Request $request): JsonResponse
    {
        $asked = $request->validate(['token' => ['required', 'string', 'max:300', 'regex:/^[\x21-\x7e]+$/D'], 'account' => ['nullable', 'string', 'regex:/^[0-9a-f]{32}$/D']]);
        $accounts = Cloudflare::accounts($asked['token']);
        $accounts === [] && throw new Refused('cf_zones');
        $chosen = $asked['account'] ?? (count($accounts) === 1 ? $accounts[0]['id'] : null);
        $account = collect($accounts)->firstWhere('id', $chosen);
        if ($account === null) {
            return new JsonResponse(['accounts' => $accounts]);
        }
        if (Tunnel::query()->where('account', '!=', $account['id'])->exists()) {
            throw new Refused('cf_other', status: 409);
        }
        $cloud = new Cloudflare($asked['token'], $account['id'], $account['name']);
        $cloud->lookAgain();
        $cloud->prove();
        $cloud->keep();
        Activity::event('admin:proxy.cloudflare')->property('name', $account['name'])->log();

        return $this->index();
    }

    /** `force`: forget the key although Cloudflare does not answer. What is there then goes when the same account is connected again, or by hand. */
    public function disconnect(Request $request, Tunnels $tunnels): JsonResponse
    {
        $cloud = Cloudflare::connected();
        foreach (Tunnel::query()->get() as $tunnel) {
            try {
                $tunnels->remove($tunnel);
            } catch (Refused $refused) {
                $request->boolean('force') || throw $refused;
                $tunnels->abandon($tunnel);
            }
        }
        Cloudflare::forget();
        self::settle();
        $cloud === null || Activity::event('admin:proxy.cloudflare-end')->property('name', $cloud->name)->log();

        return $this->index();
    }

    /**
     * One command for the machine. Root gets the script into a new folder nobody else can open, compares it with its sum, and only then runs it.
     * `echo` is a part of the shell and no program, so the code stands in no list of programs.
     */
    public function make(Request $request, Tunnels $tunnels, Node $node): JsonResponse
    {
        $panel = self::panel();
        $isLocal = self::isLocal($panel);
        if (! $isLocal && ! str_starts_with($panel, 'https://')) {
            // A root shell would run whatever somebody on the way puts there, and the key would pass by openly.
            throw new Refused('tunnel_https', status: 409);
        }
        $isNew = Tunnels::of($node->id) === null;
        $code = Tunnels::newCode($tunnels->make($node));
        $isNew && self::settle();
        $isNew && Activity::event('admin:proxy.tunnel')->subject($node)->property('name', $node->name)->log();
        // Also a redirect may not lead away from https.
        $only = $isLocal ? '' : '--proto =https --proto-redir =https ';

        $sum = hash('sha256', self::text());

        return new JsonResponse(['command' => "echo $code | sudo sh -c 'set -e; read -r c; d=\$(mktemp -d); trap \"rm -rf \\\"\$d\\\"\" EXIT; curl -fsSL $only-o \"\$d/s\" \"$panel/extensions/proxy/tunnel.sh\"; "
            ."echo \"$sum  \$d/s\" | sha256sum -c - >/dev/null || { echo \"That is not the script of the panel. Nothing was run.\" >&2; exit 1; }; tunnel_code=\$c sh \"\$d/s\"'", 'minutes' => Tunnels::MINUTES]);
    }

    public function remove(Tunnels $tunnels, Node $node): JsonResponse
    {
        $tunnel = Tunnels::of($node->id);
        if ($tunnel !== null) {
            $tunnels->remove($tunnel);
            self::settle();
            Activity::event('admin:proxy.tunnel-end')->subject($node)->property('name', $node->name)->log();
        }

        return $this->index();
    }

    /** Open to everybody, and the same for all: there is no secret in it. */
    public function script(): Response
    {
        return new Response(self::text(), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private static function text(): string
    {
        $panel = self::panel();
        abort_unless(preg_match('~^https?://[A-Za-z0-9.\-\[\]:]+(/[A-Za-z0-9._\-/]*)?$~D', $panel) === 1, 500, 'The address of the panel (APP_URL) cannot be used in a script.');
        return strtr((string) file_get_contents(dirname(__DIR__).'/resources/tunnel.sh'), ['@PANEL@' => $panel, '@VERSION@' => self::CLOUDFLARED, '@SUM_amd64@' => self::SUMS['amd64'], '@SUM_arm64@' => self::SUMS['arm64']]);
    }

    /** The key of the tunnel, once, for the machine that has the code. */
    public function key(Request $request): Response
    {
        $code = $request->input('code');
        $plain = ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'];
        $tunnel = is_string($code) && preg_match('/^[A-Za-z0-9]{40}$/D', $code) === 1 ? Tunnels::redeem($code) : null;
        $cloud = Cloudflare::connected();
        if ($tunnel === null || $cloud?->account !== $tunnel->account) {
            return new Response("This code was used already, or has run out. Copy a new command from the page Web Domains of the panel.\n", 403, $plain);
        }
        try {
            $key = $cloud->key($tunnel->tunnel);
        } catch (Refused) {
            return new Response("Cloudflare did not give the key of the tunnel. Copy a new command from the page Web Domains of the panel and try again.\n", 502, $plain);
        }
        $node = Node::query()->find($tunnel->node_id);
        $node === null || Activity::event('admin:proxy.tunnel-key')->subject($node)->property(['name' => $node->name, 'ip' => $request->ip()])->log();

        return new Response("$key\n", 200, $plain);
    }

    /** The names of a tunnel that came or went say so at once. What is more than a page full waits for the minute. */
    private static function settle(): void
    {
        Keeper::nudge(fn ($names) => $names->where('via', 'tunnel')->where('due_at', '<=', now())->orderBy('id')->limit(200));
    }

    /** The panel under a name that never leaves the machine itself. */
    private static function isLocal(string $panel): bool
    {
        return in_array(parse_url($panel, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private static function panel(): string
    {
        return rtrim(config()->string('app.url'), '/');
    }
}
