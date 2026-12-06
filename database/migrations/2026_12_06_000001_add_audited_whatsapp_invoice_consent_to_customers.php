<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->timestamp('whatsapp_invoice_consent_at')->nullable();
            $table->string('whatsapp_invoice_consent_mobile', 20)->nullable();
            $table->string('whatsapp_invoice_consent_source', 40)->nullable();
        });

        Schema::create('customer_whatsapp_invoice_consent_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mobile', 20);
            $table->boolean('consented');
            $table->string('source', 40);
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->index(['customer_id', 'recorded_at'], 'cust_wa_consent_customer_recorded_idx');
        });

        // Preserve the legacy permission flag without claiming to know when the
        // customer originally consented. recorded_at below is the date this
        // legacy state was imported, while consent_at intentionally stays null.
        $importedAt = now();
        DB::table('customers')
            ->where('whatsapp_invoice_opt_in', true)
            ->orderBy('id')
            ->chunkById(500, function ($customers) use ($importedAt): void {
                foreach ($customers as $customer) {
                    $mobile = (string) $customer->mobile;

                    DB::table('customers')->where('id', $customer->id)->update([
                        'whatsapp_invoice_consent_at' => null,
                        'whatsapp_invoice_consent_mobile' => $mobile,
                        'whatsapp_invoice_consent_source' => 'legacy_preserved',
                    ]);

                    DB::table('customer_whatsapp_invoice_consent_events')->insert([
                        'customer_id' => $customer->id,
                        'recorded_by' => null,
                        'mobile' => $mobile,
                        'consented' => true,
                        'source' => 'legacy_preserved',
                        'recorded_at' => $importedAt,
                        'created_at' => $importedAt,
                        'updated_at' => $importedAt,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_whatsapp_invoice_consent_events');
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['whatsapp_invoice_consent_at', 'whatsapp_invoice_consent_mobile', 'whatsapp_invoice_consent_source']);
        });
    }
};
