<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="font-serif text-2xl text-[#f4d27a]">{{ $customer->name }}</h1>
                <p class="mt-1 text-sm text-[#d8c8a3]">+91 {{ $customer->mobile }} · {{ $customer->customer_code }}</p>
            </div>
            <div class="flex gap-2">
                <a href="{{ route('admin.customers.edit', $customer) }}" class="rounded-md border border-[#c8a24a]/40 px-4 py-3 text-center text-sm font-semibold text-[#f8efd8]">Edit</a>
                <a href="{{ route('admin.customers.whatsapp', $customer) }}" target="_blank" rel="noopener" class="rounded-md bg-[#d5a93b] px-4 py-3 text-center text-sm font-semibold text-black">Open WhatsApp</a>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
            <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['Customer Since', $customer->created_at->timezone('Asia/Kolkata')->format('d M Y')],
                    ['Last Visit', $customer->last_visit_at ? $customer->last_visit_at->timezone('Asia/Kolkata')->format('d M Y, h:i A') : '-'],
                    ['Total Visits', $customer->total_visits],
                    ['Total Spent', \App\Support\Money::inr($customer->total_spent)],
                    ['Favourite Service', $favouriteService ?: '-'],
                    ['Last Staff', $lastStaff ?: '-'],
                    ['Birthday', $customer->date_of_birth ? $customer->date_of_birth->format('d M') : '-'],
                    ['Gender', $customer->gender ? Str::title($customer->gender) : '-'],
                    ['Membership ID', $customer->membership_id ?: '-'],
                    ['Branch', $customer->branch ?: '-'],
                    ['WhatsApp Intent', Str::headline($customer->whatsapp_status ?? 'not_contacted')],
                    ['Status', Str::title($customer->status)],
                ] as [$label, $value])
                    <div class="rounded-lg border border-[#c8a24a]/20 bg-[#11100d] p-4">
                        <p class="text-xs uppercase text-[#a89567]">{{ $label }}</p>
                        <p class="mt-2 font-semibold text-[#fff9ea]">{{ $value }}</p>
                    </div>
                @endforeach
            </section>

            <section class="rounded-lg border border-[#c8a24a]/20 bg-[#11100d] p-5">
                <h2 class="font-serif text-xl text-[#f4d27a]">WhatsApp Invoice Preference</h2>
                <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3 text-sm">
                    <div><dt class="text-[#a89567]">WhatsApp number</dt><dd class="mt-1 text-[#fff9ea]">+91 {{ $customer->mobile }}</dd></div>
                    <div><dt class="text-[#a89567]">Consent status</dt><dd class="mt-1 text-[#fff9ea]">{{ $customer->hasCurrentWhatsAppInvoiceConsent() ? 'Consented' : ($customer->whatsapp_invoice_consent_at ? 'Withdrawn or number changed' : 'No recorded permission') }}</dd></div>
                    <div><dt class="text-[#a89567]">Consent date and source</dt><dd class="mt-1 text-[#fff9ea]">{{ $customer->whatsapp_invoice_consent_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A') ?? '—' }} · {{ $customer->whatsapp_invoice_consent_source ?? '—' }}</dd></div>
                    <div><dt class="text-[#a89567]">Opt-out status</dt><dd class="mt-1 text-[#fff9ea]">{{ $customer->whatsapp_invoice_opt_in ? 'Not opted out' : 'Opted out / not consented' }}</dd></div>
                    <div><dt class="text-[#a89567]">Last invoice delivery</dt><dd class="mt-1 text-[#fff9ea]">{{ $lastInvoiceDelivery?->status ? Str::headline($lastInvoiceDelivery->status) : 'No delivery recorded' }}</dd></div>
                </dl>
                <div class="mt-5 flex flex-wrap gap-3">
                    @if (! $customer->hasCurrentWhatsAppInvoiceConsent())
                        <form method="POST" action="{{ route('admin.customers.whatsapp-invoice-consent', $customer) }}" class="flex flex-wrap items-center gap-3">
                            @csrf
                            <input type="hidden" name="preference" value="consented">
                            <label class="flex items-center gap-2 text-sm text-[#d8c8a3]"><input type="checkbox" name="customer_confirmed" value="1" required> Customer confirmed they agree to receive invoices through WhatsApp.</label>
                            <button class="rounded-md bg-[#d5a93b] px-4 py-2 text-sm font-semibold text-black">Record consent</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('admin.customers.whatsapp-invoice-consent', $customer) }}" onsubmit="return confirm('Record that the customer withdrew WhatsApp invoice consent?')">
                            @csrf
                            <input type="hidden" name="preference" value="withdrawn">
                            <button class="rounded-md border border-red-400/50 px-4 py-2 text-sm font-semibold text-red-200">Record opt-out</button>
                        </form>
                    @endif
                </div>
                <h3 class="mt-6 text-sm font-semibold text-[#f8efd8]">Consent history</h3>
                <div class="mt-2 space-y-2">
                    @forelse ($customer->whatsappInvoiceConsentEvents as $event)
                        <p class="text-xs text-[#d8c8a3]">{{ $event->consented ? 'Consented' : 'Withdrawn' }} · +91 {{ $event->mobile }} · {{ $event->source }} · {{ $event->recorded_at->timezone('Asia/Kolkata')->format('d M Y, h:i A') }} · {{ $event->recordedBy?->name ?? 'System' }}</p>
                    @empty
                        <p class="text-xs text-[#a89567]">No consent events recorded.</p>
                    @endforelse
                </div>
            </section>

            <section class="rounded-lg border border-[#c8a24a]/20 bg-[#11100d] p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <h2 class="font-serif text-xl text-[#f4d27a]">Billing History</h2>
                    <a href="{{ route('admin.billing.create') }}" class="rounded-md border border-[#c8a24a]/40 px-4 py-2 text-sm font-semibold text-[#f8efd8]">New Bill</a>
                </div>

                <div class="mt-5 space-y-3">
                    @forelse ($bills as $bill)
                        <div class="grid gap-3 rounded-md border border-[#c8a24a]/15 bg-black p-4 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center">
                            <div>
                                <p class="font-semibold text-[#fff9ea]">{{ $bill->invoice_number }}</p>
                                <p class="mt-1 text-sm text-[#d8c8a3]">{{ $bill->billed_at->timezone('Asia/Kolkata')->format('d M Y, h:i A') }} · {{ Str::title($bill->payments->pluck('payment_method')->join(' + ')) }} · {{ \App\Support\Money::inr($bill->grand_total) }}</p>
                                <p class="mt-1 text-xs text-[#a89567]">Billed by {{ $bill->billedBy->name }}</p>
                            </div>
                            <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap">
                                <a href="{{ route('admin.billing.show', $bill) }}" class="rounded-md border border-[#c8a24a]/40 px-3 py-2 text-center text-xs font-semibold text-[#f8efd8]">View Bill</a>
                                <a href="{{ route('admin.billing.pdf', $bill) }}" class="rounded-md bg-[#d5a93b] px-3 py-2 text-center text-xs font-semibold text-black">Download PDF</a>
                                <a href="{{ route('admin.billing.print', $bill) }}" class="rounded-md border border-[#c8a24a]/40 px-3 py-2 text-center text-xs font-semibold text-[#f8efd8]">Print</a>
                                <a href="{{ route('admin.billing.whatsapp', $bill) }}" class="rounded-md border border-[#c8a24a]/40 px-3 py-2 text-center text-xs font-semibold text-[#f4d27a]">WhatsApp</a>
                            </div>
                        </div>
                    @empty
                        <p class="rounded-md border border-[#c8a24a]/15 bg-black p-4 text-[#d8c8a3]">No bills found for this customer.</p>
                    @endforelse
                </div>

                <div class="mt-5">{{ $bills->links() }}</div>
            </section>
        </div>
    </div>
</x-app-layout>
