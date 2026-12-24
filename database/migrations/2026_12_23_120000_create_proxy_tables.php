<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proxy_domains', function (Blueprint $table): void {
            $table->id();
            // As DNS writes it. Several servers may ask for the same one; who proves it gets it (proxy_hosts).
            $table->string('name', 191);
            $table->boolean('www')->default(false);
            $table->unsignedInteger('server_id')->nullable();
            // Known after the server is gone.
            $table->string('server_name', 191);
            $table->unsignedInteger('allocation_id')->nullable();
            // Remembered, to find the way again after a move to another node.
            $table->unsignedInteger('port');
            $table->boolean('main')->default(false);
            $table->unsignedInteger('user_id')->nullable();
            // What the TXT record has to say.
            $table->string('code', 40);
            // points, txt, own, subdomain. Empty: nobody has proved anything yet.
            $table->string('proof', 10)->nullable();
            $table->boolean('paused')->default(false);
            // waiting, starting, on, paused, suspended, problem, going
            $table->string('state', 10)->default('waiting');
            $table->string('problem', 20)->nullable();
            $table->string('said', 40)->nullable();
            // What DNS answered the last time.
            $table->json('look')->nullable();
            $table->string('user', 60)->nullable();
            // A bcrypt hash, encrypted with the key of the panel.
            $table->text('hash')->nullable();
            $table->json('headers')->nullable();
            // What was wanted when everything was right the last time.
            $table->string('done', 40)->nullable();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('astray_at')->nullable();
            $table->timestamp('looked_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamps();
            $table->unique(['server_id', 'name']);
            $table->index('due_at');
            $table->index('name');
            $table->foreign('server_id')->references('id')->on('servers')->nullOnDelete();
            $table->foreign('allocation_id')->references('id')->on('allocations')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        // A name that was proved. One line per name over all nodes: this index decides whose it is.
        Schema::create('proxy_hosts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('domain_id')->constrained('proxy_domains')->cascadeOnDelete();
            $table->string('host', 195)->unique();
            // Where it was switched on. Kept without a foreign key: it is needed after the server is gone.
            $table->unsignedInteger('node_id')->nullable();
            $table->string('server_uuid', 36)->nullable();
            $table->boolean('ready')->default(false);
            $table->timestamp('until')->nullable();
            $table->timestamps();
        });
        // Every time a new certificate was asked for, so that the limits of Let's Encrypt are kept.
        Schema::create('proxy_asks', function (Blueprint $table): void {
            $table->id();
            $table->string('host', 195)->index();
            $table->string('base', 191)->index();
            $table->unsignedInteger('node_id');
            $table->timestamp('at')->nullable()->index();
            // The certificate lies on that node until then.
            $table->timestamp('until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_asks');
        Schema::dropIfExists('proxy_hosts');
        Schema::dropIfExists('proxy_domains');
    }
};
