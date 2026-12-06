<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_invoice_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action_type', 20)->default('automatic');
            $table->string('provider', 30)->default('msg91');
            $table->string('recipient', 20);
            $table->string('template', 100);
            $table->string('template_id', 100)->nullable();
            $table->string('template_language', 20)->nullable();
            $table->string('template_namespace', 191)->nullable();
            $table->string('invoice_url_prefix', 255)->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->string('provider_request_id', 150)->nullable()->index();
            $table->string('provider_message_id', 191)->nullable()->index();
            $table->string('status', 20)->default('queued')->index();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->json('provider_response')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('status_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'submitted_at']);
            $table->index(['bill_id', 'created_at']);
        });

        Schema::create('whatsapp_invoice_notification_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('notification_id')->constrained('whatsapp_invoice_notifications')->cascadeOnDelete();
            $table->string('event', 30);
            $table->string('provider_status', 40)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['notification_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_invoice_notification_events');
        Schema::dropIfExists('whatsapp_invoice_notifications');
    }
};
