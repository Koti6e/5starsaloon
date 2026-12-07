<?php

namespace Tests\Feature;

use App\Models\StaffDailyVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffDailyVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_camera_verification_is_saved_once_per_staff_and_business_day_without_location_data(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);
        $this->actingAs($staff)->post(route('staff.selfie.store'), $this->selfieSubmission())->assertRedirect(route('staff.dashboard', ['attendance_checkin' => 'saved'], absolute: false));
        $verification = StaffDailyVerification::query()->where('staff_id', $staff->id)->firstOrFail();
        $this->assertSame('camera', $verification->verification_method);
        $this->assertNotNull($verification->camera_captured_at);
        $this->assertNull($verification->manual_fallback_at);
        Storage::disk('local')->assertExists($verification->selfie_path);
        $this->from(route('staff.selfie.create'))->post(route('staff.selfie.store'), $this->selfieSubmission())->assertSessionHasErrors('attendance');
        $this->assertSame($verification->selfie_path, $verification->fresh()->selfie_path);
        $this->post(route('staff.attendance.manual-fallback'), $this->fallbackSubmission());
        $this->assertNull($verification->fresh()->manual_fallback_at);
    }

    public function test_camera_verification_resumes_the_staff_intended_destination(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);
        $destination = route('staff.billing.create');

        $this->withSession(['url.intended' => $destination])
            ->post('/login', ['username' => 'staff1', 'password' => 'password'])
            ->assertRedirect(route('staff.selfie.create', absolute: false));

        $this->from(route('staff.selfie.create'))
            ->post(route('staff.selfie.store'), $this->selfieSubmission())
            ->assertRedirect($destination);
    }

    public function test_manual_fallback_records_reason_and_pending_review_without_faking_camera(): void
    {
        $staff = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);
        $this->actingAs($staff)->post(route('staff.attendance.manual-fallback'), $this->fallbackSubmission())->assertRedirect(route('staff.dashboard'));
        $row = StaffDailyVerification::query()->where('staff_id', $staff->id)->firstOrFail();
        $this->assertSame('manual_fallback', $row->verification_method);
        $this->assertSame('pending', $row->manual_review_status);
        $this->assertSame('Camera permission denied by browser.', $row->manual_fallback_reason);
        $this->assertNotNull($row->manual_fallback_at);
        $this->assertNull($row->camera_captured_at);
        $this->assertDatabaseHas('staff_attendances', ['staff_id' => $staff->id, 'verification_method' => 'manual_fallback', 'manual_review_status' => 'pending', 'selfie_path' => null]);
        $this->post(route('staff.selfie.store'), $this->selfieSubmission())->assertSessionHasErrors('attendance');
    }

    public function test_repeated_manual_fallback_submission_is_idempotent_and_does_not_return_conflict(): void
    {
        $staff = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);

        $this->actingAs($staff)->post(route('staff.attendance.manual-fallback'), $this->fallbackSubmission())
            ->assertRedirect(route('staff.dashboard'));
        $verification = StaffDailyVerification::query()->where('staff_id', $staff->id)->firstOrFail();
        $firstTimestamp = $verification->manual_fallback_at;

        $this->post(route('staff.attendance.manual-fallback'), $this->fallbackSubmission())
            ->assertRedirect(route('staff.dashboard'))
            ->assertSessionHas('status', 'Attendance verification was already completed today.');

        $this->assertSame($firstTimestamp->toDateTimeString(), $verification->fresh()->manual_fallback_at->toDateTimeString());
        $this->assertSame(1, StaffDailyVerification::query()->where('staff_id', $staff->id)->count());
        $this->assertDatabaseCount('staff_attendances', 1);
    }

    public function test_camera_failure_is_retryable_and_staff_have_independent_daily_cycles(): void
    {
        Storage::fake('local');
        $staff1 = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);
        $staff2 = User::factory()->create(['username' => 'staff2', 'role' => 'staff', 'status' => 'active']);
        $invalid = $this->selfieSubmission(); $invalid['selfie_image'] = 'not-an-image';
        $this->actingAs($staff1)->from(route('staff.selfie.create'))->post(route('staff.selfie.store'), $invalid)->assertSessionHasErrors('attendance');
        $this->assertNull(StaffDailyVerification::query()->where('staff_id', $staff1->id)->value('camera_captured_at'));
        $this->post(route('staff.selfie.store'), $this->selfieSubmission());
        $this->assertNotNull(StaffDailyVerification::query()->where('staff_id', $staff1->id)->value('camera_captured_at'));
        $this->actingAs($staff2)->post(route('staff.attendance.manual-fallback'), $this->fallbackSubmission());
        $this->assertSame('manual_fallback', StaffDailyVerification::query()->where('staff_id', $staff2->id)->value('verification_method'));
    }

    public function test_daily_eligibility_resets_at_midnight_in_salon_timezone(): void
    {
        $staff = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);
        $this->travelTo(Carbon::parse('2026-12-02 20:00:00', config('app.timezone')));
        $this->actingAs($staff)->post(route('staff.attendance.manual-fallback'), $this->fallbackSubmission());
        $this->post('/logout');
        $this->travelTo(Carbon::parse('2026-12-03 00:01:00', config('app.timezone')));
        $this->post('/login', ['username' => 'staff1', 'password' => 'password'])->assertRedirect(route('staff.selfie.create', absolute: false));
        $this->get(route('staff.selfie.create'))->assertOk();
        $this->assertDatabaseHas('staff_daily_verifications', ['staff_id' => $staff->id, 'business_date' => '2026-12-02']);
        $this->assertDatabaseHas('staff_daily_verifications', ['staff_id' => $staff->id, 'business_date' => '2026-12-03']);
        $this->assertNull(StaffDailyVerification::query()->where('staff_id', $staff->id)->whereDate('business_date', '2026-12-03')->value('manual_fallback_at'));
    }

    public function test_admin_reviews_and_audits_manual_fallback_separately(): void
    {
        $staff = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($staff)->post(route('staff.attendance.manual-fallback'), $this->fallbackSubmission());
        $verification = StaffDailyVerification::query()->where('staff_id', $staff->id)->firstOrFail();
        $this->actingAs($admin)->get(route('admin.attendance.index'))->assertOk()
            ->assertSee('Manual Attendance Fallback Review')->assertSee($staff->name)->assertSee('Manual fallback');
        $this->post(route('admin.attendance.manual-fallback.review', $verification), [
            'decision' => 'approved', 'review_reason' => 'Confirmed on the attendance register.',
        ])->assertRedirect();
        $this->assertDatabaseHas('staff_daily_verifications', [
            'id' => $verification->id, 'manual_review_status' => 'approved', 'manual_reviewed_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('staff_attendances', [
            'staff_id' => $staff->id, 'verification_method' => 'manual_fallback', 'manual_review_status' => 'approved',
            'verification_status' => 'verified',
        ]);
        $this->assertDatabaseHas('staff_attendance_audits', [
            'staff_id' => $staff->id, 'admin_id' => $admin->id, 'action' => 'manual_fallback_approved',
        ]);
    }

    public function test_gps_verification_route_is_removed_from_active_attendance(): void
    {
        $staff = User::factory()->create(['username' => 'staff1', 'role' => 'staff', 'status' => 'active']);
        $this->actingAs($staff)->post('/staff/attendance/gps', ['latitude' => 12.8, 'longitude' => 80.0])->assertNotFound();
    }

    private function fallbackSubmission(): array { return ['confirmation' => 'I confirm that I am present at the salon today.', 'failure_reason' => 'Camera permission denied by browser.']; }
    private function selfieSubmission(): array
    {
        ob_start(); $image = imagecreatetruecolor(256, 256);
        for ($x = 0; $x < 256; $x++) for ($y = 0; $y < 256; $y++) imagesetpixel($image, $x, $y, imagecolorallocate($image, ($x * 13 + $y) % 256, ($x + $y * 7) % 256, ($x * 3 + $y * 5) % 256));
        imagejpeg($image, null, 85); imagedestroy($image); $jpeg = ob_get_clean();
        return ['selfie_image' => 'data:image/jpeg;base64,'.base64_encode($jpeg), 'device_key' => (string) Str::uuid(), 'consent' => '1'];
    }
}
