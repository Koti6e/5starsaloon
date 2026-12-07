<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffAttendance extends Model
{
    protected $fillable = [
        'staff_id',
        'attendance_date',
        'status',
        'check_in_time',
        'check_out_time',
        'source',
        'login_session_id',
        'selfie_path',
        'selfie_captured_at',
        'latitude',
        'longitude',
        'gps_accuracy_meters',
        'distance_from_salon_meters',
        'verification_status',
        'verification_method',
        'manual_fallback_reason',
        'manual_review_status',
        'verification_reason',
        'face_verification_status',
        'device_id',
        'consent_at',
        'notes',
        'marked_by',
        'corrected_by',
        'correction_reason',
        'corrected_at',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'selfie_captured_at' => 'datetime',
            'consent_at' => 'datetime',
            'corrected_at' => 'datetime',
        ];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }
}
