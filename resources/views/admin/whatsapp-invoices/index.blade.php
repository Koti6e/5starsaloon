<x-app-layout>
    <x-slot name="header"><div><p class="text-xs font-semibold uppercase tracking-[0.22em] text-[#a89567]">MSG91</p><h1 class="font-serif text-2xl text-[#fff9ea]">Invoice WhatsApp deliveries</h1></div></x-slot>
    <div class="py-6"><div class="mx-auto max-w-7xl space-y-5 px-4 sm:px-6 lg:px-8">
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-9">
            @foreach (['Total' => $total, 'Queued' => $stats['queued'] ?? 0, 'Accepted' => $stats['accepted'] ?? 0, 'Sent' => $stats['sent'] ?? 0, 'Delivered' => $stats['delivered'] ?? 0, 'Failed' => $stats['failed'] ?? 0, 'Pending' => ($stats['queued'] ?? 0) + ($stats['sending'] ?? 0) + ($stats['accepted'] ?? 0), 'Read' => $stats['read'] ?? 0, 'Success %' => $successRate] as $label => $value)
                <div class="rounded-lg border border-[#c8a24a]/20 bg-[#11100d] p-4"><p class="text-xs text-[#a89567]">{{ $label }}</p><p class="mt-1 text-xl font-bold text-[#fff9ea]">{{ $value }}{{ $label === 'Success %' ? '%' : '' }}</p></div>
            @endforeach
        </div>
        <form method="GET" class="grid gap-3 rounded-lg border border-[#c8a24a]/20 bg-[#11100d] p-4 sm:grid-cols-2 lg:grid-cols-6">
            <input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="rounded border-white/10 bg-black text-white">
            <input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="rounded border-white/10 bg-black text-white">
            <input name="invoice" value="{{ $filters['invoice'] ?? '' }}" placeholder="Invoice number" class="rounded border-white/10 bg-black text-white">
            <input name="customer" value="{{ $filters['customer'] ?? '' }}" placeholder="Customer name or mobile" class="rounded border-white/10 bg-black text-white">
            <select name="status" class="rounded border-white/10 bg-black text-white"><option value="">All statuses</option>@foreach (['queued','sending','accepted','sent','delivered','read','failed','unknown','skipped'] as $status)<option @selected(($filters['status'] ?? '') === $status)>{{ $status }}</option>@endforeach</select>
            <button class="rounded bg-[#d5a93b] px-4 py-2 font-semibold text-black">Filter</button>
        </form>
        <div class="overflow-x-auto rounded-lg border border-[#c8a24a]/20 bg-[#11100d]"><table class="min-w-full text-left text-sm text-[#f8efd8]"><thead class="bg-black/30 text-xs uppercase text-[#a89567]"><tr><th class="p-3">Invoice</th><th>Customer</th><th>Recipient</th><th>Status</th><th>Attempts</th><th>MSG91 reference</th><th>Delivery time</th><th>Failure</th></tr></thead><tbody class="divide-y divide-[#c8a24a]/10">
            @forelse ($notifications as $notification)
                <tr><td class="p-3">{{ $notification->bill?->invoice_number ?? 'Deleted invoice' }}<span class="block text-xs text-[#a89567]">{{ $notification->template }}</span></td><td>{{ $notification->customer?->name ?? 'Deleted customer' }}</td><td>{{ $notification->recipient }}</td><td>{{ ucfirst($notification->status) }}<span class="block text-xs text-[#a89567]">{{ $notification->action_type }}</span></td><td>{{ $notification->attempt_count }}</td><td>{{ $notification->provider_request_id ?? '—' }}</td><td>{{ $notification->delivered_at?->timezone('Asia/Kolkata')->format('d M Y H:i') ?? '—' }}</td><td class="max-w-xs truncate">{{ $notification->failure_reason ?? '—' }}</td></tr>
            @empty<tr><td colspan="8" class="p-6 text-center text-[#a89567]">No invoice notifications match these filters.</td></tr>@endforelse
        </tbody></table></div>
        {{ $notifications->links() }}
    </div></div>
</x-app-layout>
