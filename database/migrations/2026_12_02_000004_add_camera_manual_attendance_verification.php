<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('staff_daily_verifications')) {
            Schema::table('staff_daily_verifications', function (Blueprint $table): void {
                if (! Schema::hasColumn('staff_daily_verifications', 'verification_method')) $table->string('verification_method', 24)->nullable()->index();
                if (! Schema::hasColumn('staff_daily_verifications', 'manual_fallback_reason')) $table->text('manual_fallback_reason')->nullable();
                if (! Schema::hasColumn('staff_daily_verifications', 'manual_fallback_at')) $table->timestamp('manual_fallback_at')->nullable();
                if (! Schema::hasColumn('staff_daily_verifications', 'manual_review_status')) $table->string('manual_review_status', 20)->nullable()->index();
                if (! Schema::hasColumn('staff_daily_verifications', 'manual_reviewed_by')) $table->foreignId('manual_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                if (! Schema::hasColumn('staff_daily_verifications', 'manual_reviewed_at')) $table->timestamp('manual_reviewed_at')->nullable();
                if (! Schema::hasColumn('staff_daily_verifications', 'manual_review_reason')) $table->text('manual_review_reason')->nullable();
            });
            if (Schema::hasColumn('staff_daily_verifications', 'camera_captured_at')) {
                DB::table('staff_daily_verifications')->whereNotNull('camera_captured_at')->update(['verification_method' => 'camera']);
            }
        }

        if (Schema::hasTable('staff_attendances')) {
            Schema::table('staff_attendances', function (Blueprint $table): void {
                if (! Schema::hasColumn('staff_attendances', 'verification_method')) $table->string('verification_method', 24)->nullable()->index();
                if (! Schema::hasColumn('staff_attendances', 'manual_fallback_reason')) $table->text('manual_fallback_reason')->nullable();
                if (! Schema::hasColumn('staff_attendances', 'manual_review_status')) $table->string('manual_review_status', 20)->nullable()->index();
            });
            if (Schema::hasColumn('staff_attendances', 'selfie_path')) {
                DB::table('staff_attendances')->whereNotNull('selfie_path')->update(['verification_method' => 'camera']);
            }
        }
    }

    public function down(): void
    {
        // Preserve attendance and review history if this compatibility migration is rolled back.
    }
};
