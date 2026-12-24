<?php

declare(strict_types=1);

namespace WebDomains;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A name that was proved, and where it is switched on.
 *
 * @property int $domain_id
 * @property int|null $owner_id
 * @property string $host
 * @property int|null $node_id
 * @property string|null $server_uuid
 * @property bool $ready
 * @property CarbonImmutable|null $until
 * @property Domain $domain
 */
final class Host extends Model
{
    protected $table = 'proxy_hosts';

    protected $guarded = [];

    protected $casts = ['node_id' => 'integer', 'domain_id' => 'integer', 'owner_id' => 'integer', 'ready' => 'boolean', 'until' => 'immutable_datetime'];

    protected static function booted(): void
    {
        // Whose it was. For 30 days somebody else needs more than a record that leads here.
        self::deleting(function (Host $host): void {
            DB::table('proxy_used')->insert(['host' => $host->host, 'owner_id' => $host->owner_id, 'at' => now()]);
        });
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
