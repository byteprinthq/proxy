<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proxy_domains', function (Blueprint $table): void {
            // Whether we saw where it led when it was added, and why a TXT record is needed: already, before, unsure, several.
            $table->boolean('based')->default(false);
            $table->string('needs', 10)->nullable();
            // The proved domain of somebody else it lies below, and the person who allowed it.
            $table->string('under', 191)->nullable()->index();
            $table->unsignedInteger('allowed_by')->nullable();
            // Since when nobody has proved it, if it was proved before.
            $table->timestamp('unproved_at')->nullable();
        });
        // The owner of the server it belongs to.
        Schema::table('proxy_hosts', fn (Blueprint $table) => $table->unsignedInteger('owner_id')->nullable());
        Schema::table('proxy_asks', fn (Blueprint $table) => $table->unsignedInteger('owner_id')->nullable()->index());
        DB::table('proxy_hosts')->orderBy('id')->each(fn (object $host) => DB::table('proxy_hosts')->where('id', $host->id)
            ->update(['owner_id' => DB::table('proxy_domains')->join('servers', 'servers.id', '=', 'proxy_domains.server_id')->where('proxy_domains.id', $host->domain_id)->value('servers.owner_id')]));
        // Names that belonged to somebody, for the 30 days after.
        Schema::create('proxy_used', function (Blueprint $table): void {
            $table->id();
            $table->string('host', 195)->index();
            $table->unsignedInteger('owner_id')->nullable();
            $table->timestamp('at')->nullable()->index();
        });
        // Every name we have set on a node. Written before it is set and kept after it was taken off, so that one that comes back is known as ours.
        Schema::create('proxy_placed', function (Blueprint $table): void {
            $table->id();
            $table->string('host', 195);
            $table->unsignedInteger('node_id');
            $table->string('server_uuid', 36);
            $table->timestamp('at')->nullable();
            $table->timestamp('gone_at')->nullable()->index();
            $table->unique(['node_id', 'server_uuid', 'host']);
        });
        DB::table('proxy_hosts')->whereNotNull('node_id')->whereNotNull('server_uuid')->orderBy('id')
            ->each(fn (object $host) => DB::table('proxy_placed')->insert(['host' => $host->host, 'node_id' => $host->node_id, 'server_uuid' => $host->server_uuid, 'at' => now()]));
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_placed');
        Schema::dropIfExists('proxy_used');
        Schema::table('proxy_asks', fn (Blueprint $table) => $table->dropColumn('owner_id'));
        Schema::table('proxy_hosts', fn (Blueprint $table) => $table->dropColumn('owner_id'));
        Schema::table('proxy_domains', fn (Blueprint $table) => $table->dropColumn(['based', 'needs', 'under', 'allowed_by', 'unproved_at']));
    }
};
