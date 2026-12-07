<?php

namespace App\Http\Middleware;

use App\Models\StaffDailyVerification;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStaffLoginSelfieCaptured
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->requiresLoginSelfie()) {
            $now = now(config('app.timezone', 'Asia/Kolkata'));
            $verification = StaffDailyVerification::query()
                ->where('staff_id', $user->id)
                ->whereDate('business_date', $now->toDateString())
                ->first();

            if ($verification?->camera_captured_at || $verification?->manual_fallback_at) {
                $request->session()->put('staff_selfie_attendance_id', $verification->id);
            } elseif (! $request->routeIs('staff.selfie.*')) {
                return redirect()->route('staff.selfie.create');
            }
        }

        return $next($request);
    }
}
