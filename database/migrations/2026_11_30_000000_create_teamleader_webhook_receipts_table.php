<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Webhook deliveries received on Route::teamleaderWebhooks(): what arrived on
 * which connection, and whether its listeners ran. Pruned daily by
 * `teamleader:webhooks:prune`. Unused when teamleader.webhooks.receipts.enabled
 * is false.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('teamleader_webhook_receipts')) {
            return;
        }

        Schema::create('teamleader_webhook_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('connection', 100);
            $table->string('type', 100);
            $table->string('subject_type', 50)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->string('account_id', 64)->nullable();
            $table->json('payload');
            $table->string('status', 20)->default('received');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['connection', 'type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teamleader_webhook_receipts');
    }
};
