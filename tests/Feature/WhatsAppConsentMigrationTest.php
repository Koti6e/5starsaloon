<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsAppConsentMigrationTest extends TestCase
{
    private string $originalConnection;
    private string $testDatabase = 'salonos_consent_migration_test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = (string) config('database.default');
        DB::connection($this->originalConnection)->statement('CREATE DATABASE IF NOT EXISTS `'.$this->testDatabase.'`');

        $connection = config('database.connections.'.$this->originalConnection);
        $connection['database'] = $this->testDatabase;
        config(['database.connections.consent_migration_test' => $connection]);
        DB::purge('consent_migration_test');
        DB::setDefaultConnection('consent_migration_test');

        Schema::create('users', function ($table): void {
            $table->id();
        });
        Schema::create('customers', function ($table): void {
            $table->id();
            $table->string('mobile', 20);
            $table->boolean('whatsapp_invoice_opt_in')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->originalConnection);
        DB::purge('consent_migration_test');
        DB::connection($this->originalConnection)->statement('DROP DATABASE IF EXISTS `'.$this->testDatabase.'`');

        parent::tearDown();
    }

    public function test_legacy_opt_in_is_preserved_without_fabricating_its_original_consent_date(): void
    {
        $imported = now();
        $activeId = DB::table('customers')->insertGetId([
            'mobile' => '9876543210',
            'whatsapp_invoice_opt_in' => true,
            'created_at' => $imported,
            'updated_at' => $imported,
        ]);
        $withdrawnId = DB::table('customers')->insertGetId([
            'mobile' => '9123456789',
            'whatsapp_invoice_opt_in' => false,
            'created_at' => $imported,
            'updated_at' => $imported,
        ]);

        $migration = require database_path('migrations/2026_12_06_000001_add_audited_whatsapp_invoice_consent_to_customers.php');
        $migration->up();

        $active = Customer::query()->findOrFail($activeId);
        $this->assertTrue($active->hasCurrentWhatsAppInvoiceConsent());
        $this->assertNull($active->whatsapp_invoice_consent_at);
        $this->assertSame('legacy_preserved', $active->whatsapp_invoice_consent_source);
        $this->assertSame('9876543210', $active->whatsapp_invoice_consent_mobile);
        $this->assertDatabaseHas('customer_whatsapp_invoice_consent_events', [
            'customer_id' => $activeId,
            'mobile' => '9876543210',
            'consented' => 1,
            'source' => 'legacy_preserved',
            'recorded_by' => null,
        ]);
        $this->assertNotNull($active->whatsappInvoiceConsentEvents()->firstOrFail()->recorded_at);

        $withdrawn = Customer::query()->findOrFail($withdrawnId);
        $this->assertFalse($withdrawn->whatsapp_invoice_opt_in);
        $this->assertNull($withdrawn->whatsapp_invoice_consent_source);
        $this->assertDatabaseMissing('customer_whatsapp_invoice_consent_events', ['customer_id' => $withdrawnId]);
    }
}
