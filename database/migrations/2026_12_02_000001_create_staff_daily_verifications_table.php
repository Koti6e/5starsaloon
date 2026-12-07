<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('staff_daily_verifications')) {
            Schema::create('staff_daily_verifications', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('staff_id')->constrained('users')->cascadeOnUpdate()->cascadeOnDelete();
                $table->date('business_date');
                $table->string('selfie_path')->nullable();
                $table->timestamp('camera_captured_at')->nullable();
                $table->timestamps();
                $table->unique(['staff_id', 'business_date']);
            });
        }

        if (! Schema::hasColumn('staff_daily_verifications', 'selfie_path')) {
            Schema::table('staff_daily_verifications', fn (Blueprint $table) => $table->string('selfie_path')->nullable());
        }
        if (! Schema::hasColumn('staff_daily_verifications', 'camera_captured_at')) {
            Schema::table('staff_daily_verifications', fn (Blueprint $table) => $table->timestamp('camera_captured_at')->nullable());
        }

        // Preserve previous camera verifications so this release does not ask
        // staff to repeat a selfie already captured today.
        if (! Schema::hasTable('staff_attendances')
            || ! Schema::hasColumn('staff_attendances', 'selfie_path')
            || ! Schema::hasColumn('staff_attendances', 'selfie_captured_at')) {
            return;
        }

        $attendances = DB::table('staff_attendances')
            ->whereDate('attendance_date', now(config('app.timezone', 'Asia/Kolkata'))->toDateString())
            ->whereNotNull('selfie_captured_at')
            ->get();
        foreach ($attendances as $attendance) {
            $cameraCapturedAt = $attendance->selfie_path !== null && $attendance->selfie_captured_at !== null
                ? $attendance->selfie_captured_at
                : null;
            if ($cameraCapturedAt === null) continue;

            DB::table('staff_daily_verifications')->insertOrIgnore([
                'staff_id' => $attendance->staff_id,
                'business_date' => $attendance->attendance_date,
                'selfie_path' => $attendance->selfie_path,
                'camera_captured_at' => $cameraCapturedAt,
                'created_at' => $attendance->created_at ?? now(),
                'updated_at' => $attendance->updated_at ?? now(),
            ]);
        }
    }

    public function down(): void
    {
        // Keep verification history intact if this compatibility migration is rolled back.
    }
};
