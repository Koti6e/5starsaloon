<?php

namespace Tests;

use App\Models\StaffDailyVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function actingAsStaffWithSelfie(User $staff): static
    {
        $now = now(config('app.timezone'));
        StaffDailyVerification::query()->updateOrCreate(
            ['staff_id' => $staff->id, 'business_date' => $now->toDateString()],
            ['camera_captured_at' => $now, 'verification_method' => 'camera'],
        );

        return $this->actingAs($staff);
    }

    protected function validSelfieSubmission(): array
    {
        ob_start();
        $image = imagecreatetruecolor(256, 256);
        for ($x = 0; $x < 256; $x++) {
            for ($y = 0; $y < 256; $y++) {
                imagesetpixel($image, $x, $y, imagecolorallocate($image, ($x * 13 + $y) % 256, ($x + $y * 7) % 256, ($x * 3 + $y * 5) % 256));
            }
        }
        imagejpeg($image, null, 85);
        imagedestroy($image);

        return [
            'selfie_image' => 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean()),
            'device_key' => (string) Str::uuid(),
            'consent' => '1',
        ];
    }
}
