<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'monitor_store';

    public function up(): void
    {
        $schema = Schema::connection('monitor_store');
        $schema->create('monitor_api_nodes', function (Blueprint $t) {
            $t->string('source', 64)->primary();
            $t->string('epoch', 32)->nullable();
            $t->unsignedBigInteger('seq')->default(0);
            $t->text('snapshot')->nullable();
            $t->unsignedBigInteger('received')->nullable();
        });
        $schema->create('monitor_api_nonces', function (Blueprint $t) {
            $t->id();
            $t->string('source', 64);
            $t->string('nonce', 32);
            $t->unsignedBigInteger('at')->index();
            $t->unique(['source', 'nonce']);
            $t->index(['source', 'at']);
        });
        $schema->create('monitor_api_events', function (Blueprint $t) {
            $t->id();
            $t->string('source', 64);
            $t->string('epoch', 32);
            $t->unsignedBigInteger('seq');
            $t->unsignedBigInteger('at')->index();
            $t->unsignedBigInteger('received');
            $t->string('boot', 32);
            $t->string('attempt', 32)->nullable();
            $t->string('outcome', 24);
            $t->string('mode', 16)->nullable();
            $t->text('payload');
            $t->unique(['source', 'epoch', 'seq']);
            $t->index(['source', 'boot', 'mode', 'seq']);
            $t->index(['source', 'attempt', 'seq']);
            $t->index(['source', 'at', 'id']);
        });
        // One bounded vector per bucket, not one DB row per feature or HTTP request.
        $schema->create('monitor_api_windows', function (Blueprint $t) {
            $t->id();
            $t->string('source', 64);
            $t->unsignedInteger('seconds');
            $t->unsignedBigInteger('at');
            $t->unsignedBigInteger('received');
            $t->unsignedInteger('revision');
            $t->string('digest', 64);
            $t->mediumText('payload');
            $t->unique(['source', 'seconds', 'at']);
            $t->index(['seconds', 'at', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['windows', 'events', 'nonces', 'nodes'] as $name) {
            Schema::connection('monitor_store')->dropIfExists('monitor_api_'.$name);
        }
    }
};
