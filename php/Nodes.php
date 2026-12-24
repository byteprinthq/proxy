<?php

declare(strict_types=1);

namespace WebDomains;

use Node\Program;
use Node\Trouble;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/** What the program on a node is asked. */
final class Nodes
{
    /** Takes a name off the node it was switched on at. */
    public static function takeOff(Host $host): void
    {
        if ($host->node_id !== null && $host->server_uuid !== null) {
            Names::takeOff($host->host, $host->node_id, $host->server_uuid);
        }
        $host->update(['node_id' => null, 'server_uuid' => null, 'ready' => false, 'until' => null]);
    }

    /** @return array{certificates: string, https_port: int, options: list<string>} what this version of the program offers */
    public static function offers(Server|Node $where): array
    {
        try {
            $program = $where instanceof Server ? Program::of($where) : Program::on($where);
            $node = $where instanceof Server ? $where->node : $where;
            $about = cache()->remember("proxy:offers:$node->id", 60, fn (): array => $program->info()['proxy'] ?? []);
        } catch (Trouble) {
            $about = [];
        }

        return ['certificates' => (string) ($about['certificates'] ?? 'public'), 'https_port' => (int) ($about['https_port'] ?? 443), 'options' => array_values($about['options'] ?? [])];
    }

    /**
     * Opens the page through the node, as a visitor would, and looks only whether something is behind it.
     *
     * @return 'yes'|'nothing'|'unknown'
     */
    public static function answers(Domain $domain): string
    {
        $node = $domain->server?->node;
        $address = $node === null ? '' : (filter_var($node->fqdn, FILTER_VALIDATE_IP) ? $node->fqdn : gethostbyname($node->fqdn));
        if ($node === null || ! filter_var($address, FILTER_VALIDATE_IP)) {
            return 'unknown';
        }
        $port = self::offers($domain->server)['https_port'];
        $curl = curl_init("https://$domain->name:$port/");
        curl_setopt_array($curl, [
            CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RESOLVE => ["$domain->name:$port:".(str_contains($address, ':') ? "[$address]" : $address)],
            // Nothing secret is sent and nothing is kept. Whether the certificate is good is the question of the program, not of this one.
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return match (true) {
            $status === 0 => 'unknown',
            in_array($status, [502, 503, 504], true) => 'nothing',
            // The question for the password comes before the server is asked.
            $status === 401 && $domain->user !== null => 'unknown',
            default => 'yes',
        };
    }
}
