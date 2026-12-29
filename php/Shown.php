<?php

declare(strict_types=1);

namespace WebDomains;

use Node\Trouble;

/** A domain as the pages get it. The hash of the password never leaves the panel. */
final class Shown
{
    /** @return array<string, mixed> */
    public static function of(Domain $domain): array
    {
        $hosts = $domain->hosts->keyBy('host');

        return [
            'id' => $domain->id, 'name' => $domain->name, 'shown' => Name::shown($domain->name), 'www' => $domain->www,
            'state' => $domain->state, 'problem' => $domain->problem, 'said' => $domain->problem === 'node' && $domain->said !== null ? (new Trouble($domain->said))->getMessage() : null,
            'via' => $domain->via,
            'proof' => $domain->proof, 'record' => ['name' => $domain->record(), 'short' => Name::short($domain->record()), 'text' => $domain->text(), 'verdict' => $domain->look['text'] ?? 'unknown'],
            // Why a record that leads here is not enough, and whose domain it lies below.
            'needs' => $domain->proof !== null ? null : ($domain->under !== null ? 'below' : ($domain->needs ?? (Rules::now()->get('txt') ? 'always' : null))), 'under' => $domain->under === null ? null : Name::shown($domain->under),
            'looking' => Keeper::isLooking($domain),
            'wanted' => $domain->look['wanted'] ?? [],
            'hosts' => array_map(fn (string $name): array => [
                'name' => $name, 'short' => Name::short($name), 'shown' => Name::shown($name), 'verdict' => $domain->via === 'tunnel' ? 'right' : ($domain->look['hosts'][$name]['verdict'] ?? 'unknown'), 'found' => $domain->look['hosts'][$name]['found'] ?? [],
                'on' => $domain->via === 'tunnel' ? $domain->carried === 'open' : $hosts->get($name)?->node_id !== null, 'ready' => $domain->via === 'tunnel' ? $domain->state === 'on' : (bool) $hosts->get($name)?->ready, 'until' => $hosts->get($name)?->until?->toIso8601String(),
                // Proved for this domain, but the one with www belongs to another server.
                'taken' => $domain->proof !== null && ! $hosts->has($name) && in_array($domain->state, ['on', 'starting'], true),
            ], $domain->names()),
            'user' => $domain->user, 'password' => $domain->hash !== null, 'headers' => (object) ($domain->headers ?? []),
            'astray' => $domain->astray_at?->addHours(72)->toIso8601String(), 'looked' => $domain->looked_at?->toIso8601String(), 'due' => $domain->due_at?->toIso8601String(), 'made' => $domain->created_at->toIso8601String(),
        ];
    }
}
