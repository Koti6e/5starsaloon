<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CameraOnlyStaffLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_login_requires_camera_verification_without_geolocation(): void
    {
        $this->get('/login')->assertOk()
            ->assertDontSee('navigator.geolocation')
            ->assertDontSee('latitude')
            ->assertDontSee('Location permission is required');

        User::factory()->create([
            'username' => 'staff1',
            'role' => 'staff',
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $response = $this->from('/staff/billing')->post('/login', [
            'username' => 'staff1',
            'password' => 'password',
        ]);
        $this->assertAuthenticated();
        $response->assertRedirect(route('staff.selfie.create'));

        $this->get(route('staff.selfie.create'))->assertOk()
            ->assertDontSee('navigator.geolocation')
            ->assertDontSee('GPS permission')
            ->assertSee('/build/assets/app-')
            ->assertSee('Switch Camera')
            ->assertSee('Record manual fallback');
    }

    public function test_staff_https_login_redirect_uses_configured_proxy_scheme(): void
    {
        User::factory()->create([
            'username' => 'staff1',
            'role' => 'staff',
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->post('/login', ['username' => 'staff1', 'password' => 'password'])
            ->assertRedirect('https://localhost/staff/login-selfie');
    }

    public function test_untrusted_client_cannot_spoof_staff_https_login_redirect(): void
    {
        User::factory()->create([
            'username' => 'staff1',
            'role' => 'staff',
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->post('/login', ['username' => 'staff1', 'password' => 'password'])
            ->assertRedirect('http://localhost/staff/login-selfie');
    }
}
