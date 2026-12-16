<?php

namespace Tests\Feature;

use App\Models\SalonSetting;
use App\Models\Service;
use App\Models\StaffDailyVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_storefront_workflows_render_and_submit(): void
    {
        $service = Service::query()->where('slug', 'haircut')->firstOrFail();

        $this->get(route('home'))->assertOk()->assertSee('5 Star Newlook A/C');
        $this->get(route('services.index'))->assertOk()->assertSee('Haircut');
        $this->get(route('services.index', ['search' => 'Hair']))->assertOk()->assertSee('Haircut');
        $this->get(route('services.show', $service))
            ->assertOk()
            ->assertSee($service->name)
            ->assertSee($service->name.' in Vandalur | 5 Star Newlook A/C', false);
        $this->get(route('gallery'))->assertOk();
        $this->get(route('about'))->assertOk();
        $this->get(route('contact'))->assertOk()->assertSee('Send Enquiry');
        $this->get(route('appointments.book'))->assertOk()->assertSee('Book Appointment');

        $this->post(route('contact.store'), [
            'name' => 'QA Customer',
            'mobile' => '9876543210',
            'email' => 'qa@example.com',
            'subject' => 'Appointment request',
            'message' => 'Appointment request for Haircut',
            'consent' => '1',
            'website' => '',
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_homepage_uses_the_canonical_business_identity_in_metadata_and_schema(): void
    {
        SalonSetting::putValue('salon_name', '5 Star New Look Saloon');
        $response = $this->get(route('home'))->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('Hair &amp; Beauty Salon in Vandalur, Chennai', $html);
        $this->assertStringContainsString('<meta property="og:site_name" content="5 Star Newlook A/C">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.rtrim(config('app.url'), '/').'/">', $html);
        $this->assertStringNotContainsString('5 Star New Look Saloon', $html);

        $schemas = [];
        $schemaCount = preg_match_all('/<script type="application\\/ld\\+json">(.*?)<\\/script>/s', $html, $matches);
        $this->assertSame(2, $schemaCount);
        foreach ($matches[1] as $json) {
            $schema = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $schemas[$schema['@type']] = $schema;
        }

        $this->assertSame('5 Star Newlook A/C', $schemas['BeautySalon']['name']);
        $this->assertSame('5 Star New Look Salon', $schemas['BeautySalon']['alternateName']);
        $this->assertSame('5 Star Newlook A/C', $schemas['WebSite']['name']);
        $this->assertSame('5 Star New Look Salon', $schemas['WebSite']['alternateName']);
    }

    public function test_dandruff_service_page_has_specific_metadata_and_description(): void
    {
        $service = Service::query()
            ->publiclyVisible()
            ->where('name', 'like', '%Dandruff%')
            ->first();

        if (! $service) {
            $category = \App\Models\ServiceCategory::query()->firstOrCreate(
                ['slug' => 'others'],
                ['name' => 'Others', 'is_active' => true]
            );
            $service = Service::query()->create([
                'category_id' => $category->id,
                'name' => 'Hair Dandruff Removal',
                'slug' => 'hair-dandruff-removal',
                'service_code' => 'SVC-DANDRUFF',
                'short_description' => 'Scalp care service',
                'price_type' => 'fixed',
                'price' => '449.00',
                'duration_minutes' => 30,
                'status' => 'active',
                'is_salon_service_available' => true,
            ]);
        }

        $response = $this->get(route('services.show', $service))->assertOk();
        $response->assertSee('Hair dandruff removal service at 5 Star Newlook A/C in Vandalur, Chennai.', false);

        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $response->getContent(), $matches);
        $schemas = array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
        $serviceSchema = collect($schemas)->firstWhere('@type', 'Service');

        $this->assertSame('Hair dandruff removal service at 5 Star Newlook A/C in Vandalur, Chennai.', $serviceSchema['description']);
        $this->assertSame('5 Star Newlook A/C', $serviceSchema['provider']['name']);
    }

    public function test_admin_and_staff_major_workflows_render(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'must_change_password' => false]);
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);
        $verification = StaffDailyVerification::query()->create([
            'staff_id' => $staff->id,
            'business_date' => now(config('app.timezone'))->toDateString(),
            'camera_captured_at' => now(),
            'verification_method' => 'camera',
        ]);
        $this->withSession([
            'staff_login_date' => now(config('app.timezone'))->toDateString(),
            'staff_selfie_attendance_id' => $verification->id,
        ]);

        foreach ([
            route('admin.dashboard'),
            route('admin.billing.create'),
            route('admin.customers.index'),
            route('admin.customers.create'),
            route('admin.services.index'),
            route('admin.services.create'),
            route('admin.attendance.index'),
            route('admin.reports.index'),
            route('admin.reports.sales'),
            route('admin.backdated-billing.create'),
            route('admin.settings.edit'),
            route('admin.staff.index'),
            route('admin.staff.create'),
        ] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }

        foreach ([
            route('staff.dashboard'),
            route('staff.billing.create'),
        ] as $url) {
            $this->actingAs($staff)->get($url)->assertOk();
        }
    }
}
