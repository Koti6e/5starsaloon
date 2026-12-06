@if ($invoiceUrl)
    <section class="space-y-3 rounded-lg border border-[#c8a24a]/20 bg-[#11100d] p-5">
        <div><h2 class="font-semibold text-[#fff9ea]">Secure PDF invoice link</h2><a href="{{ $invoiceUrl }}" target="_blank" rel="noopener noreferrer" class="mt-2 block break-all text-sm text-[#f4d27a] underline">{{ $invoiceUrl }}</a></div>
        @if ($whatsappNotifications->isNotEmpty())
            <div><h3 class="text-sm font-semibold text-[#fff9ea]">WhatsApp delivery history</h3><div class="mt-2 divide-y divide-white/10">@foreach ($whatsappNotifications as $notification)<div class="py-2 text-sm text-[#d8c8a3]"><span class="font-semibold text-white">{{ ucfirst($notification->status) }}</span> · {{ ucfirst(str_replace('_', ' ', $notification->action_type)) }} · {{ $notification->created_at->timezone('Asia/Kolkata')->format('d M Y H:i') }} · {{ $notification->attempt_count }} attempt(s) @if ($notification->provider_request_id) · Ref {{ $notification->provider_request_id }} @endif @if ($notification->failure_reason)<p class="text-amber-200">{{ $notification->failure_reason }}</p>@endif @if ($notification->initiatedBy)<p class="text-xs">By {{ $notification->initiatedBy->name }}</p>@endif
                <p class="text-xs">Template {{ $notification->template }}{{ $notification->template_id ? ' ('.$notification->template_id.')' : '' }} · Language {{ $notification->template_language ?? '—' }}</p>
                @foreach ($notification->events as $event)<p class="pl-3 text-xs">{{ $event->occurred_at?->timezone('Asia/Kolkata')->format('d M Y H:i:s') ?? $event->created_at?->timezone('Asia/Kolkata')->format('d M Y H:i:s') }} — {{ ucfirst(str_replace('_', ' ', $event->event)) }}</p>@endforeach
            </div>@endforeach</div>
        @endif
        @if (auth()->user()?->isAdmin() && $bill->customer?->whatsapp_invoice_opt_in)
            <form method="POST" action="{{ route('admin.billing.whatsapp.resend', $bill) }}" class="space-y-2 border-t border-white/10 pt-3" onsubmit="return confirm('Manually resend this invoice through WhatsApp? This creates a separate audited notification.')">@csrf
                <label class="block text-xs text-[#a89567]">Resend reason<input name="reason" required minlength="5" maxlength="500" class="mt-1 block w-full rounded border-white/10 bg-black text-white" placeholder="Reason for manual resend"></label>
                <label class="flex items-center gap-2 text-sm text-[#d8c8a3]"><input type="checkbox" name="confirm_resend" value="1" required> Confirm manual resend to {{ $bill->customer->mobile }}</label>
                <button class="rounded bg-[#d5a93b] px-4 py-2 text-sm font-semibold text-black">Queue manual resend</button>
            </form>
        @endif
    </section>
@endif
