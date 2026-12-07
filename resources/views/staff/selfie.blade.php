<x-app-layout>
    <x-slot name="header"><h1 class="font-serif text-2xl text-[var(--app-primary)]">Attendance Check-in</h1></x-slot>
    <div class="py-8"><div class="mx-auto max-w-xl px-4 sm:px-6 lg:px-8">
        @if ($errors->any()) <div class="mb-5 rounded-lg border border-red-300/30 bg-red-500/10 p-4 text-sm text-red-100">{{ $errors->first() }}</div> @endif
        <div x-data="loginSelfie({cameraCaptured: @js($cameraCaptured), cameraFailure: @js(session('camera_failure'))})" class="space-y-4">
            <p class="rounded-lg border border-[var(--app-border)] bg-[var(--app-surface-elevated)] p-4 text-sm text-[var(--app-text)]" role="status">Camera verification: {{ $cameraCaptured ? 'complete for today' : 'pending' }}. Location is not collected.</p>
            @if ($errors->has('attendance')) <p class="rounded-lg border border-red-300/30 bg-red-500/10 p-4 text-sm text-red-100" role="alert">{{ $errors->first('attendance') }}</p> @endif
            <form x-ref="form" data-pwa-form method="POST" action="{{ route('staff.selfie.store') }}" @submit.prevent="submitCheckIn($event)" class="rounded-xl border border-[var(--app-border)] bg-[var(--app-surface-elevated)] p-4 shadow-xl">
                @csrf
                <input type="hidden" name="selfie_image" :value="photoData"><input type="hidden" name="device_key" :value="deviceKey">
                <div class="overflow-hidden rounded-lg border border-[#c8a24a]/20 bg-black">
                    <video x-ref="video" x-show="!photoData" class="aspect-[3/4] w-full object-cover" autoplay playsinline muted></video>
                    <img x-show="photoData" :src="photoData" alt="Captured attendance selfie" class="aspect-[3/4] w-full object-cover"><canvas x-ref="canvas" class="hidden"></canvas>
                </div>
                <p class="mt-4 rounded-md border border-[var(--app-border)] bg-[var(--app-bg)] p-3 text-sm text-[var(--app-text)]" x-text="message" role="status" aria-live="polite"></p>
                @unless ($cameraCaptured)
                    <div class="mt-4 grid gap-3 sm:grid-cols-3"><button type="button" @click="startCamera()" class="rounded-md border border-[var(--app-border)] px-4 py-3 text-sm font-semibold text-[var(--app-text)]">Enable Camera</button><button type="button" @click="switchCamera()" :disabled="!ready" class="rounded-md border border-[var(--app-border)] px-4 py-3 text-sm font-semibold text-[var(--app-text)] disabled:opacity-50">Switch Camera</button><button type="button" @click="capture()" :disabled="!ready" class="rounded-md bg-[var(--app-primary)] px-4 py-3 text-sm font-semibold text-[var(--on-accent)] disabled:opacity-50">Capture Selfie</button></div>
                    <label class="mt-4 flex items-start gap-3 rounded-lg border border-[var(--app-border)] p-3 text-sm text-[var(--app-text)]"><input type="checkbox" name="consent" value="1" x-model="consentChecked" required class="mt-1 rounded"><span>I consent to storing this attendance selfie for administrator review. Camera capture does not perform face matching or liveness detection.</span></label>
                    <div x-show="photoData" x-cloak class="mt-3 grid gap-3 sm:grid-cols-2"><button type="button" @click="retake()" class="rounded-md border border-[var(--app-border)] px-4 py-3 text-sm font-semibold">Retake</button><button type="submit" :disabled="submitting || !consentChecked" class="rounded-md bg-[var(--app-primary)] px-4 py-3 text-sm font-semibold text-[var(--on-accent)] disabled:opacity-50">Submit check-in</button></div>
                @else <p class="mt-4 rounded-lg border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-100">Camera photo securely saved for today.</p> @endunless
            </form>
            <section x-show="manualFallbackAvailable" x-cloak class="rounded-xl border border-amber-500/30 bg-[var(--app-surface-elevated)] p-4">
                <h2 class="font-semibold text-[var(--app-text)]">Camera unavailable?</h2><p class="mt-1 text-sm text-[var(--app-muted)]">Use this only after camera access, capture, or upload has failed. This will be marked for administrator review.</p>
                <form method="POST" action="{{ route('staff.attendance.manual-fallback') }}" class="mt-3 space-y-3">@csrf
                    <label class="block text-sm text-[var(--app-text)]">Failure reason<textarea name="failure_reason" required maxlength="1000" class="mt-1 w-full rounded border border-[var(--app-border)] bg-[var(--app-bg)] p-2"></textarea></label>
                    <label class="flex items-start gap-2 text-sm text-[var(--app-text)]"><input type="checkbox" name="confirmation" value="I confirm that I am present at the salon today." required><span>I confirm that I am present at the salon today.</span></label>
                    <button class="rounded-md border border-amber-500/40 px-4 py-2 text-sm font-semibold">Record manual fallback</button>
                </form>
            </section>
        </div>
    </div></div>
</x-app-layout>
