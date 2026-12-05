<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('monitor_store');
        $schema->create('monitor_price_requests', function (Blueprint $t) {
            $t->string('deployment', 100);
            $t->unsignedBigInteger('tenant');
            $t->uuid('generation');
            $t->char('roster', 64);
            $t->boolean('enabled')->default(false);
            $t->unsignedBigInteger('requested');
            $t->boolean('established')->default(false);
            $t->primary(['deployment', 'tenant']);
        });
        $schema->create('monitor_price_receipts', function (Blueprint $t) {
            $t->uuid('generation');
            $t->string('node', 64);
            $t->text('payload');
            $t->string('signature', 100);
            $t->primary(['generation', 'node']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('monitor_store');
        $schema->dropIfExists('monitor_price_receipts');
        $schema->dropIfExists('monitor_price_requests');
    }
};
