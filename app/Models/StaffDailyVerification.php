<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffDailyVerification extends Model
{
    protected $fillable = [
        'staff_id', 'business_date', 'selfie_path', 'camera_captured_at',
        'verification_method', 'manual_fallback_reason', 'manual_fallback_at', 'manual_review_status',
        'manual_reviewed_by', 'manual_reviewed_at', 'manual_review_reason',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'camera_captured_at' => 'datetime', 'manual_fallback_at' => 'datetime', 'manual_reviewed_at' => 'datetime'];
    }

    public function staff() { return $this->belongsTo(User::class, 'staff_id'); }
    public function manualReviewer() { return $this->belongsTo(User::class, 'manual_reviewed_by'); }
}
