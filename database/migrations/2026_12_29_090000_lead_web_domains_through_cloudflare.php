<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One tunnel of Cloudflare for a node. Without a foreign key: it has to be taken away there after the node is gone here.
        Schema::create('proxy_tunnels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('node_id')->unique();
            $table->string('account', 32);
            $table->string('tunnel', 36);
            // What a machine shows once to get its key: only the hash, and until when.
            $table->string('code', 64)->nullable()->unique();
            $table->timestamp('code_until')->nullable();
            // The names it was told last.
            $table->string('sent', 40)->nullable();
            $table->timestamps();
        });
        // What still lies at Cloudflare although nothing here belongs to it any more. It is taken away as soon as Cloudflare lets us.
        Schema::create('proxy_left', function (Blueprint $table): void {
            $table->id();
            $table->string('account', 32)->index();
            // Either a record, with where it led, or a whole tunnel.
            $table->string('zone', 32)->nullable();
            $table->string('record_id', 32)->nullable()->index();
            $table->string('target', 60)->nullable();
            $table->string('tunnel', 36)->nullable();
            $table->timestamp('at');
        });
        Schema::table('proxy_domains', function (Blueprint $table): void {
            // node: visitors come to the machine itself. tunnel: through Cloudflare.
            $table->string('via', 6)->default('node');
            $table->unsignedBigInteger('tunnel_id')->nullable()->index();
            // open or closed (paused, suspended) in the tunnel; empty: it is not there.
            $table->string('carried', 6)->nullable();
            // The record made at Cloudflare.
            $table->string('zone', 32)->nullable();
            $table->string('record_id', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proxy_domains', function (Blueprint $table): void {
            $table->dropIndex(['tunnel_id']);
            $table->dropColumn(['via', 'tunnel_id', 'carried', 'zone', 'record_id']);
        });
        Schema::dropIfExists('proxy_left');
        Schema::dropIfExists('proxy_tunnels');
    }
};
