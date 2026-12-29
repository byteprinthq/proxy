<?php

declare(strict_types=1);

namespace WebDomains;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The tunnel of one node, as Cloudflare knows it.
 *
 * @property int $id
 * @property int $node_id
 * @property string $account
 * @property string $tunnel
 * @property string|null $code
 * @property CarbonImmutable|null $code_until
 * @property string|null $sent
 */
final class Tunnel extends Model
{
    protected $table = 'proxy_tunnels';

    protected $guarded = [];

    protected $hidden = ['code'];

    protected $casts = ['node_id' => 'integer', 'code_until' => 'immutable_datetime'];

    /** What a DNS record has to lead to. */
    public function target(): string
    {
        return "$this->tunnel.cfargotunnel.com";
    }
}
