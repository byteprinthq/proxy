<?php

declare(strict_types=1);

namespace WebDomains;

use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Throwable;

/** What the owner decided. Read fresh every time: the queue worker lives long. */
final readonly class Rules
{
    public const array START = [
        // People can add new domains.
        'open' => true,
        // Domains for one server. 0: as many as it likes.
        'limit' => 3,
        // Empty: all of them.
        'eggs' => [],
        'nodes' => [],
        // The public address of a node, by its number. Needed where its own name does not lead to it.
        'addresses' => [],
        // Domains nobody may use, with everything below them. * stands for anything.
        'blocked' => [],
        // Domains of the owner: [name, open]. Open: people take one name below it without a proof.
        'own' => [],
        // Every new domain needs a TXT record, also when it leads to the node.
        'txt' => false,
        // New certificates in seven days for one bought domain. Let's Encrypt allows 50.
        'weekly' => 40,
        // New certificates one person may cause in an hour and a day, over all servers.
        'person_hour' => 5,
        'person_day' => 15,
        // And one node. Let's Encrypt allows an account, which is a node, 300 in three hours.
        'node_hour' => 50,
        'node_day' => 300,
        // The name server that is asked. Empty: the one of the machine.
        'resolver' => '',
        // Where Docker has the ports of servers whose address is 127.0.0.1, for the tunnel. docker.network.interface in the config of Wings.
        'inside' => '172.18.0.1',
    ];

    /** Names below a domain of the owner that look official or that he will need himself. */
    private const array RESERVED = [
        'www', 'web', 'mail', 'email', 'smtp', 'imap', 'pop', 'mx', 'webmail', 'autodiscover', 'autoconfig', 'admin', 'root', 'panel', 'control', 'dashboard', 'client', 'clients', 'portal', 'login', 'signin', 'signup',
        'register', 'auth', 'sso', 'account', 'accounts', 'api', 'app', 'cdn', 'static', 'assets', 'files', 'download', 'ftp', 'sftp', 'ssh', 'vpn', 'proxy', 'git', 'db', 'database', 'mysql', 'phpmyadmin', 'backup', 'ns', 'dns',
        'node', 'nodes', 'wings', 'daemon', 'host', 'hosting', 'server', 'status', 'support', 'help', 'billing', 'pay', 'payment', 'payments', 'invoice', 'legal', 'security', 'verify', 'official', 'staff', 'team', 'docs', 'internal',
    ];

    /** @param array<string, mixed> $all */
    private function __construct(public array $all) {}

    public static function now(): self
    {
        $saved = (new ExtensionSettings('proxy'))->get('rules', []);

        return new self((is_array($saved) ? $saved : []) + self::START);
    }

    /** @param array<string, mixed> $all */
    public static function save(array $all): void
    {
        (new ExtensionSettings('proxy'))->set('rules', array_intersect_key($all, self::START) + self::START);
    }

    public function get(string $key): mixed
    {
        return $this->all[$key];
    }

    public function coversNode(int $node): bool
    {
        return $this->all['nodes'] === [] || in_array($node, $this->all['nodes'], true);
    }

    /** May this server get new domains? */
    public function covers(Server $server): bool
    {
        return $this->all['open'] && $this->coversNode($server->node_id) && ($this->all['eggs'] === [] || in_array($server->egg_id, $this->all['eggs'], true));
    }

    /**
     * Refuses what nobody or not this server may have. Returns `own` or `subdomain` when no proof is needed, else nothing.
     *
     * @param  bool  $isOwner  an administrator, who may use his own domains
     */
    public function look(string $name, Server $server, bool $isOwner): ?string
    {
        foreach (self::kept() as $kept) {
            if (Name::isAtOrBelow($name, $kept)) {
                throw new Refused('kept');
            }
        }
        foreach ($this->all['blocked'] as $blocked) {
            if (Name::isAtOrBelow($name, $blocked) || (str_contains($blocked, '*') && fnmatch($blocked, $name))) {
                throw new Refused('blocked');
            }
        }
        $subdomain = Subdomains::owner($name);
        if ($subdomain !== null) {
            return $subdomain === $server->id ? 'subdomain' : throw new Refused('taken', status: 409);
        }
        // The nearest one decides: play.example.com may be open although example.com is not.
        $own = array_map(fn (array $one): array => [$one['name'], (bool) $one['open']], $this->all['own']);
        foreach (Subdomains::domains() as $domain) {
            in_array($domain, array_column($own, 0), true) || $own[] = [$domain, false];
        }
        $own = array_filter($own, fn (array $one): bool => Name::isAtOrBelow($name, $one[0]));
        if ($own === []) {
            return null;
        }
        if ($isOwner) {
            return 'own';
        }
        usort($own, fn (array $a, array $b): int => strlen($b[0]) <=> strlen($a[0]));
        [$domain, $open] = $own[0];
        if (! $open || $name === $domain) {
            throw new Refused(Subdomains::isThere() ? 'own_subdomains' : 'own');
        }
        $label = substr($name, 0, -strlen($domain) - 1);
        if (str_contains($label, '.')) {
            throw new Refused('own_deep', ['domain' => $domain]);
        }
        if (strlen($label) < 3 || in_array(rtrim(str_replace('-', '', $label), '0123456789'), self::RESERVED, true)) {
            throw new Refused('reserved');
        }

        return 'own';
    }

    /** @return list<string> the names of the panel and of the nodes */
    public static function kept(): array
    {
        $names = [parse_url((string) config('app.url'), PHP_URL_HOST), ...Node::query()->pluck('fqdn')->all()];

        return array_values(array_unique(array_filter(array_map(fn (mixed $name): string => mb_strtolower(rtrim((string) $name, '.')), $names), fn (string $name): bool => str_contains($name, '.') && ! filter_var($name, FILTER_VALIDATE_IP))));
    }

    /** @return list<string> the addresses a domain has to point to for this node; empty: nobody knows */
    public function addresses(Node $node, ?Server $server = null): array
    {
        $typed = self::split((string) ($this->all['addresses'][$node->id] ?? ''));
        $dns = new Dns($this);
        if ($typed !== []) {
            $found = [];
            foreach ($typed as $one) {
                $found = [...$found, ...(filter_var($one, FILTER_VALIDATE_IP) ? [Dns::tidy($one)] : ($dns->addresses($one) ?? []))];
            }

            return array_values(array_unique($found));
        }
        try {
            $found = filter_var($node->fqdn, FILTER_VALIDATE_IP) ? [Dns::tidy($node->fqdn)] : ($dns->addresses($node->fqdn) ?? []);
        } catch (Throwable) {
            $found = [];
        }
        // Behind Cloudflare the name of the node does not say where it is.
        $found = array_values(array_filter($found, fn (string $one): bool => Dns::isPublic($one) && ! Dns::isCloudflare($one)));
        $own = (string) $server?->allocation?->ip;

        return $found !== [] ? $found : ($own !== '' && Dns::isPublic($own) ? [Dns::tidy($own)] : []);
    }

    /** Do other nodes have one of these addresses, too? Then a name that leads here may just as well be meant for them. */
    public function isShared(Node $node, array $addresses): bool
    {
        return Node::query()->whereKeyNot($node->id)->get()->contains(fn (Node $other): bool => array_intersect($this->addresses($other), $addresses) !== []);
    }

    /** @return list<string> */
    public static function split(string $text): array
    {
        return array_values(array_filter(array_map(fn (string $one): string => trim($one, " \t[]"), explode(',', mb_strtolower($text)))));
    }
}
