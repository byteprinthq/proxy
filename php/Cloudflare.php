<?php

declare(strict_types=1);

namespace WebDomains;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** The part of Cloudflare's API we use (developers.cloudflare.com/api). The key of the owner stays in here: it goes into no answer and no log. */
final readonly class Cloudflare
{
    private const string API = 'https://api.cloudflare.com/client/v4';

    /** @param bool $isForPage somebody waits for a page: Cloudflare has a few seconds, and after a silence nobody asks for half a minute */
    public function __construct(private string $token, public string $account, public string $name, private bool $isForPage = false) {}

    /** The account the owner has connected; null without one. */
    public static function connected(bool $isForPage = false): ?self
    {
        $settings = new ExtensionSettings('proxy');
        $token = $settings->get('cloudflare_token');
        $account = $settings->get('cloudflare_account');

        return is_string($token) && $token !== '' && is_array($account) ? new self($token, (string) $account['id'], (string) $account['name'], $isForPage) : null;
    }

    /** @return list<array{id: string, name: string}> the accounts with domains this key may see */
    public static function accounts(string $token): array
    {
        $accounts = [];
        foreach ((new self($token, '', ''))->allZones() as $zone) {
            $accounts[$zone['account']['id']] = ['id' => (string) $zone['account']['id'], 'name' => (string) $zone['account']['name']];
        }

        return array_values($accounts);
    }

    /** Is the key good for everything we do? Only reads. Whether it may write shows with the first tunnel. */
    public function prove(): void
    {
        $this->ask('get', "/accounts/$this->account/cfd_tunnel", ['per_page' => 1]);
        $this->ask('get', '/zones/'.array_values($this->zones())[0].'/dns_records', ['per_page' => 1]);
    }

    public function keep(): void
    {
        (new ExtensionSettings('proxy'))->setManySecrets(['cloudflare_token' => $this->token, 'cloudflare_account' => ['id' => $this->account, 'name' => $this->name]], ['cloudflare_token']);
        $this->lookAgain();
    }

    public static function forget(): void
    {
        $settings = new ExtensionSettings('proxy');
        $settings->forget('cloudflare_token');
        $settings->forget('cloudflare_account');
    }

    public function lookAgain(): void
    {
        Cache::forget("proxy:zones:$this->account");
    }

    /** @return array<string, string> the domains that work at Cloudflare, by name, with their number there */
    public function zones(): array
    {
        return Cache::remember("proxy:zones:$this->account", 600, function (): array {
            $mine = array_filter($this->allZones(), fn (array $zone): bool => $zone['account']['id'] === $this->account);

            return array_column($mine, 'id', 'name') ?: throw new Refused('cf_zones');
        });
    }

    /** @return array{0: string, 1: string}|null the name and number of the domain this name lies in */
    public function zone(string $name): ?array
    {
        $found = array_filter($this->zones(), fn (string $zone): bool => Name::isAtOrBelow($name, $zone), ARRAY_FILTER_USE_KEY);
        uksort($found, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $found === [] ? null : [(string) array_key_first($found), (string) reset($found)];
    }

    /** A tunnel whose names are set from here, not from a file on the machine. */
    public function makeTunnel(string $name): string
    {
        return (string) $this->ask('post', "/accounts/$this->account/cfd_tunnel", ['name' => $name, 'config_src' => 'cloudflare'])['id'];
    }

    /** inactive (never ran), healthy, degraded or down. */
    public function state(string $tunnel): string
    {
        $there = $this->ask('get', "/accounts/$this->account/cfd_tunnel/$tunnel");

        // A deleted one is still shown for a while.
        return isset($there['deleted_at']) ? throw new Refused('cf_gone', status: 502) : (string) ($there['status'] ?? 'down');
    }

    /** What a machine needs to be this tunnel. Goes to the machine only. */
    public function key(string $tunnel): string
    {
        $key = $this->ask('get', "/accounts/$this->account/cfd_tunnel/$tunnel/token");

        return is_string($key) ? $key : throw new Refused('cloudflare', status: 502);
    }

    /** @param list<array{hostname?: string, service: string}> $names all of them, with what is said about any other name at the end */
    public function setNames(string $tunnel, array $names): void
    {
        $this->ask('put', "/accounts/$this->account/cfd_tunnel/$tunnel/configurations", ['config' => ['ingress' => $names]]);
    }

    /** @return list<array<string, mixed>>|null the names this tunnel really has; null when it was never told any */
    public function namesOf(string $tunnel): ?array
    {
        return $this->ask('get', "/accounts/$this->account/cfd_tunnel/$tunnel/configurations")['config']['ingress'] ?? null;
    }

    public function removeTunnel(string $tunnel): void
    {
        // It has to have no connections. The machine may still run.
        $this->ask('delete', "/accounts/$this->account/cfd_tunnel/$tunnel/connections", isGone: true);
        $this->ask('delete', "/accounts/$this->account/cfd_tunnel/$tunnel", isGone: true);
    }

    /** @return list<array{id: string, type: string, content: string, proxied: bool}> what says where this name leads */
    public function records(string $zone, string $name): array
    {
        $all = $this->ask('get', "/zones/$zone/dns_records", ['name.exact' => $name, 'per_page' => 100]);

        return array_values(array_filter($all, fn (array $one): bool => in_array($one['type'], ['A', 'AAAA', 'CNAME'], true)));
    }

    /** @param string|null $record the one to change; without it a new one is made */
    public function setRecord(string $zone, ?string $record, string $name, string $target): string
    {
        $body = ['type' => 'CNAME', 'name' => $name, 'content' => $target, 'proxied' => true, 'ttl' => 1, 'comment' => 'Web Domains of Bloxent'];

        return (string) ($record === null ? $this->ask('post', "/zones/$zone/dns_records", $body) : $this->ask('patch', "/zones/$zone/dns_records/$record", $body))['id'];
    }

    /** Only while it leads where we let it lead. When somebody has turned it to another end meanwhile, it is theirs. */
    public function removeRecord(string $zone, string $record, ?string $target): void
    {
        $there = $this->ask('get', "/zones/$zone/dns_records/$record", isGone: true);
        $leads = strtolower((string) ($there['content'] ?? ''));
        if ($there === null || ($target === null ? ! str_ends_with($leads, '.cfargotunnel.com') : $leads !== $target)) {
            return;
        }
        $this->ask('delete', "/zones/$zone/dns_records/$record", isGone: true);
    }

    /** @return list<array<string, mixed>> */
    private function allZones(): array
    {
        $all = [];
        for ($page = 1; $page <= 20; $page++) {
            $some = $this->ask('get', '/zones', ['status' => 'active', 'per_page' => 50, 'page' => $page]);
            $all = [...$all, ...$some];
            if (count($some) < 50) {
                break;
            }
        }

        return $all;
    }

    /**
     * @param  array<string, mixed>  $body  for get: what stands behind the ?
     * @param  bool  $isGone  it is just as well when there is no such thing any more
     */
    private function ask(string $how, string $path, array $body = [], bool $isGone = false): mixed
    {
        $quiet = "proxy:cloudflare-silent:$this->account";
        if ($this->isForPage && Cache::has($quiet)) {
            throw new Refused('cf_silent', status: 502);
        }
        try {
            $client = Http::withToken($this->token)->acceptJson()->timeout($this->isForPage ? 6 : 20)->connectTimeout($this->isForPage ? 4 : 8)->withoutRedirecting();
            $answer = $how === 'delete' ? $client->delete(self::API.$path) : $client->{$how}(self::API.$path, $body);
        } catch (ConnectionException) {
            Cache::put($quiet, true, 30);
            throw new Refused('cf_silent', status: 502);
        }
        // It is back, whoever noticed: the pages need not go on saying that it is silent.
        Cache::forget($quiet);
        if ($answer->successful() && $answer->json('success') === true) {
            return $answer->json('result');
        }
        if ($isGone && $answer->status() === 404) {
            return null;
        }
        if ($answer->status() === 404) {
            throw new Refused('cf_gone', status: 502);
        }
        if ($answer->status() === 429 || $answer->serverError()) {
            throw new Refused('cf_silent', status: 502);
        }
        // The words of Cloudflare help the owner. Neither the key nor what we sent is in them.
        Log::warning('[extension proxy] Cloudflare refused '.strtoupper($how).' '.preg_replace('/[0-9a-f-]{32,36}/', '…', $path).': '.$answer->status().' '.mb_substr((string) json_encode($answer->json('errors.*.message')), 0, 300));
        throw new Refused(in_array($answer->status(), [400, 401, 403], true) && in_array($how, ['get'], true) || in_array($answer->status(), [401, 403], true) ? 'cf_key' : 'cloudflare', status: 502);
    }
}
