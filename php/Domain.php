<?php

declare(strict_types=1);

namespace WebDomains;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * What a person asked for: this domain in front of this port.
 *
 * @property int $id
 * @property string $name
 * @property bool $www
 * @property int|null $server_id
 * @property string $server_name
 * @property int|null $allocation_id
 * @property int $port
 * @property bool $main
 * @property string $code
 * @property string|null $proof
 * @property bool $based
 * @property string|null $needs
 * @property string|null $under
 * @property int|null $allowed_by
 * @property CarbonImmutable|null $unproved_at
 * @property bool $paused
 * @property string $state
 * @property string|null $problem
 * @property string|null $said
 * @property string $via
 * @property int|null $tunnel_id
 * @property string|null $carried
 * @property string|null $zone
 * @property string|null $record_id
 * @property array<string, mixed>|null $look
 * @property string|null $user
 * @property string|null $hash
 * @property array<string, string>|null $headers
 * @property string|null $done
 * @property int $tries
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $astray_at
 * @property CarbonImmutable|null $looked_at
 * @property CarbonImmutable|null $due_at
 * @property Server|null $server
 * @property Allocation|null $allocation
 */
final class Domain extends Model
{
    protected $table = 'proxy_domains';

    protected $guarded = [];

    protected $hidden = ['hash'];

    protected $attributes = ['via' => 'node'];

    protected $casts = [
        'tunnel_id' => 'integer',         'based' => 'boolean', 'allowed_by' => 'integer', 'unproved_at' => 'immutable_datetime', 'www' => 'boolean', 'main' => 'boolean', 'paused' => 'boolean', 'port' => 'integer', 'tries' => 'integer', 'server_id' => 'integer', 'allocation_id' => 'integer',
        'look' => 'array', 'headers' => 'array', 'hash' => 'encrypted', 'started_at' => 'immutable_datetime', 'astray_at' => 'immutable_datetime', 'looked_at' => 'immutable_datetime', 'due_at' => 'immutable_datetime',
    ];

    protected static function booted(): void
    {
        // One by one, so that each says whose it was.
        self::deleting(function (Domain $domain): void {
            $domain->hosts()->get()->each->delete();
            // Whoever deletes it without waiting for Cloudflare: what lies there is not forgotten.
            Tunnels::leaveBehind($domain);
        });
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Allocation, $this> */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<Host, $this> */
    public function hosts(): HasMany
    {
        return $this->hasMany(Host::class);
    }

    /** @return list<string> the name itself first; the one with www leads to it */
    public function names(): array
    {
        return $this->www ? [$this->name, "www.$this->name"] : [$this->name];
    }

    /** Below a proved domain of somebody else, the record has to be there. */
    public function record(): string
    {
        return '_bloxent.'.($this->under ?? $this->name);
    }

    public function text(): string
    {
        return "bloxent=$this->code";
    }

    /**
     * The record as the page shows it, and as it was shown until 1.0.2. Whoever set that one has nothing to change.
     *
     * @return list<array{string, string}> name and text
     */
    public function records(): array
    {
        return [[$this->record(), $this->text()], ['_byteprint.'.($this->under ?? $this->name), "byteprint=$this->code"]];
    }

    /** Changes when something changed that the node has to know. */
    public function sum(): string
    {
        return sha1((string) json_encode([$this->names(), $this->server?->uuid, $this->server?->node_id, $this->server?->isSuspended(), $this->allocation_id, $this->allocation?->server_id, $this->allocation?->port, $this->paused, $this->user, $this->hash, $this->headers, ...($this->via === 'tunnel' ? ['tunnel'] : [])]));
    }
}
