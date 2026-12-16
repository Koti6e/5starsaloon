<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\SalonSetting;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Models\WhatsAppInvoiceNotification;
use App\Jobs\SendWhatsAppInvoiceJob;
use App\Services\InvoiceAccessLinkService;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BillingController extends Controller
{
    public function create(Request $request): View
    {
        $services = Service::query()
            ->with('category')
            ->where('status', 'active')
            ->get()
            ->sortBy(fn (Service $service) => [
                $service->category?->name ?? '',
                $service->name,
            ])
            ->values();

        $categories = ServiceCategory::query()
            ->whereIn('id', $services->pluck('category_id')->filter()->unique())
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $appointment = null;
        if ($request->filled('appointment_id')) {
            $appointment = Appointment::query()
                ->with(['customer', 'appointmentServices.service.category'])
                ->find($request->integer('appointment_id'));
        }
        $initialCustomerId = $request->session()->getOldInput('customer_id') ?: $appointment?->customer_id;
        $initialCustomer = $initialCustomerId ? Customer::query()->find($initialCustomerId) : null;

        $todayBillsQuery = Bill::query()
            ->with(['customer', 'payments', 'createdBy'])
            ->whereDate('billing_date', now('Asia/Kolkata')->toDateString())
            ->latest('billed_at');

        if ($request->user()->isStaff()) {
            $todayBillsQuery->where('billed_by', $request->user()->id);
        }

        $todayBillSummary = (clone $todayBillsQuery)
            ->reorder()
            ->selectRaw('created_by, COUNT(*) as bill_count, SUM(grand_total) as total_sales')
            ->groupBy('created_by')
            ->with('createdBy')
            ->get();
        $todayOverall = (clone $todayBillsQuery)->reorder()->selectRaw('COUNT(*) as bill_count, COALESCE(SUM(grand_total), 0) as total_sales')->first();

        return view('billing.create', [
            'services' => $services,
            'categories' => $categories,
            'appointment' => $appointment,
            'initialCustomer' => $initialCustomer,
            'todayBills' => (clone $todayBillsQuery)->limit(10)->get(),
            'todayBillSummary' => $todayBillSummary,
            'todayOverall' => $todayOverall,
            'staff' => User::query()->where('role', 'staff')->where('status', 'active')->orderBy('name')->get(),
            'biller' => $request->user(),
            'idempotencyKey' => old('idempotency_key', (string) Str::uuid()),
        ]);
    }

    public function createBackdated(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);
        return $this->create($request)->with('backdatedBilling', true);
    }

    public function lookupCustomer(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', $request->query('mobile', '')));
        $mobile = Customer::normalizeMobile($query);

        abort_if(strlen($query) < 2 && strlen($mobile) < 2, 422, 'Enter at least 2 characters to search customers.');

        $customers = Customer::query()
            ->where('status', 'active')
            ->where(function ($builder) use ($query, $mobile): void {
                if ($mobile !== '') {
                    $builder->where('mobile', 'like', '%'.$mobile.'%')
                        ->orWhere('alternate_mobile', 'like', '%'.$mobile.'%');
                }

                if ($query !== '' && ! ctype_digit($query)) {
                    $builder->orWhere('name', 'like', '%'.$query.'%')
                        ->orWhere('customer_code', 'like', '%'.$query.'%');

                    if (strlen($query) >= 3) {
                        $builder->orWhere('name', 'like', substr($query, 0, 3).'%');
                    }
                } elseif ($query !== '') {
                    $builder->orWhere('customer_code', 'like', '%'.$query.'%');
                }
            })
            ->orderByRaw('CASE WHEN mobile = ? THEN 0 WHEN mobile LIKE ? THEN 1 ELSE 2 END', [$mobile, $mobile.'%'])
            ->orderByDesc('last_visit_at')
            ->orderBy('name')
            ->limit(8)
            ->get();

        $customer = strlen($mobile) === 10
            ? $customers->firstWhere('mobile', $mobile)
            : $customers->first();

        $customerIds = $customers->pluck('id');
        $visitStats = $customerIds->isEmpty() ? collect() : DB::table('bills')
            ->whereIn('customer_id', $customerIds)
            ->where('status', 'completed')
            ->groupBy('customer_id')
            ->selectRaw('customer_id, COUNT(*) as visit_count, MAX(billed_at) as last_visit_at')
            ->get()
            ->keyBy('customer_id');
        $latestBillTimes = Bill::query()
            ->whereIn('customer_id', $customerIds)
            ->where('status', 'completed')
            ->selectRaw('customer_id, MAX(billed_at) as last_billed_at')
            ->groupBy('customer_id');
        $lastBills = $customerIds->isEmpty() ? collect() : Bill::query()
            ->joinSub($latestBillTimes, 'latest_customer_bills', function ($join): void {
                $join->on('bills.customer_id', '=', 'latest_customer_bills.customer_id')
                    ->on('bills.billed_at', '=', 'latest_customer_bills.last_billed_at');
            })
            ->where('bills.status', 'completed')
            ->with('items')
            ->select('bills.*')
            ->get()
            ->unique('customer_id')
            ->keyBy('customer_id');

        $customerDetails = $customers->mapWithKeys(function (Customer $entry) use ($visitStats, $lastBills, $request): array {
            $visits = $visitStats->get($entry->id);
            $lastBill = $lastBills->get($entry->id);
            return [$entry->id => [
                'total_visits' => (int) ($visits->visit_count ?? 0),
                'last_visit_at' => $visits?->last_visit_at
                    ? \Illuminate\Support\Carbon::parse($visits->last_visit_at)->timezone('Asia/Kolkata')->format('d M Y')
                    : null,
                'last_bill_amount' => $lastBill?->grand_total,
                'last_services' => $lastBill?->items->pluck('service_name_snapshot')->filter()->unique()->values() ?? collect(),
                'history_url' => $request->user()->isAdmin() ? route('admin.customers.show', $entry, false) : null,
            ]];
        });

        return response()->json([
            'found' => (bool) $customer,
            'customers' => $customers->map(fn (Customer $customer) => [
                'id' => $customer->id,
                'name' => $customer->name,
                'mobile' => $customer->mobile,
                'has_invoice_consent' => $customer->hasCurrentWhatsAppInvoiceConsent(),
                'invoice_consent_status' => $customer->hasCurrentWhatsAppInvoiceConsent() ? 'consented' : 'not_recorded',
                ...($customerDetails->get($customer->id) ?? []),
            ])->values(),
            'customer' => $customer ? [
                'id' => $customer->id,
                'name' => $customer->name,
                'mobile' => $customer->mobile,
                'has_invoice_consent' => $customer->hasCurrentWhatsAppInvoiceConsent(),
                'invoice_consent_status' => $customer->hasCurrentWhatsAppInvoiceConsent() ? 'consented' : 'not_recorded',
                ...($customerDetails->get($customer->id) ?? []),
            ] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $canChooseBillingDate = $request->user()?->isAdmin();
        $backdated = $canChooseBillingDate && ($request->routeIs('admin.backdated-billing.store') || $request->filled('billed_at'));
        abort_if($request->routeIs('admin.backdated-billing.store') && ! $canChooseBillingDate, 403);
        $businessToday = now((string) config('app.timezone', 'Asia/Kolkata'))->startOfDay();
        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'appointment_id' => ['nullable', 'exists:appointments,id'],
            'customer_mobile' => ['required', 'string', 'max:30'],
            'customer_name' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z]+(?: [A-Za-z]+)*$/'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.service_id' => ['nullable', 'exists:services,id'],
            'items.*.custom_name' => ['nullable', 'string', 'max:80'],
            'items.*.custom_price' => ['nullable', 'numeric', 'min:0.01', 'max:200000'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'items.*.confirmed_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.service_performed_by' => ['nullable', 'exists:users,id'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'home_visit_charge' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,upi,card,split,other'],
            'payment_note' => ['nullable', 'string', 'max:255'],
            'whatsapp_invoice_opt_in' => ['sometimes', 'nullable', 'boolean'],
            'split_payments' => ['exclude_unless:payment_method,split', 'required_if:payment_method,split', 'array', 'min:1'],
            'split_payments.*.method' => ['exclude_unless:payment_method,split', 'required', 'in:cash,upi,card,other'],
            'split_payments.*.amount' => ['exclude_unless:payment_method,split', 'required', 'numeric', 'min:0.01'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'billed_at' => $backdated ? [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.$businessToday->copy()->subDays(30)->toDateString(),
                'before_or_equal:'.$businessToday->toDateString(),
            ] : ['nullable', 'prohibited'],
        ]);

        $billingTimestamp = $backdated
            ? Carbon::parse($validated['billed_at'], (string) config('app.timezone', 'Asia/Kolkata'))->startOfDay()
            : now((string) config('app.timezone', 'Asia/Kolkata'));

        if ($existing = Bill::query()->where('idempotency_key', $validated['idempotency_key'])->first()) {
            return $this->redirectToSuccess($request, $existing);
        }

        $mobile = Customer::normalizeMobile($validated['customer_mobile']);
        if (! preg_match('/^[6-9]\d{9}$/', $mobile)) {
            throw ValidationException::withMessages(['customer_mobile' => 'Enter a valid Indian mobile number.']);
        }
        $customerName = $this->normalizeCustomerName($validated['customer_name']);

        try {
            $bill = DB::transaction(function () use ($request, $validated, $mobile, $customerName, $backdated, $businessToday, $billingTimestamp): Bill {
                $appointment = null;
                if (filled($validated['appointment_id'] ?? null)) {
                    $appointment = Appointment::query()
                        ->with('customer')
                        ->lockForUpdate()
                        ->findOrFail($validated['appointment_id']);

                    if ($appointment->customer?->mobile !== $mobile) {
                        throw ValidationException::withMessages([
                            'customer_mobile' => 'The customer mobile must match the selected appointment.',
                        ]);
                    }
                }

                $customer = Customer::query()->firstOrCreate(
                    ['mobile' => $mobile],
                    [
                        'customer_code' => $this->nextCustomerCode(),
                        'name' => $customerName,
                        'status' => 'active',
                    ],
                );
                $mobileChanged = Customer::normalizeMobile((string) $customer->mobile) !== $mobile;
                if ($mobileChanged && $customer->hasCurrentWhatsAppInvoiceConsent()) {
                    $customer->recordWhatsAppInvoiceConsent(false, 'number_changed', $request->user()?->id);
                }
                $customer->update(['name' => $customerName, 'mobile' => $mobile]);
                if ($request->boolean('whatsapp_invoice_opt_in')) {
                    $customer->recordWhatsAppInvoiceConsent(true, 'billing', $request->user()?->id);
                }

                $subtotalCents = 0;
                $items = [];
                $serviceIds = collect($validated['items'])->pluck('service_id')->filter()->map(fn ($id) => (int) $id)->values();
                if ($serviceIds->unique()->count() !== $serviceIds->count()) {
                    throw ValidationException::withMessages(['items' => 'A service can only be added once. Use quantity buttons for repeats.']);
                }

                $services = Service::query()
                    ->with('category')
                    ->whereIn('id', $serviceIds)
                    ->get()
                    ->keyBy('id');

                foreach ($validated['items'] as $index => $item) {
                    $service = filled($item['service_id'] ?? null) ? $services->get((int) $item['service_id']) : null;
                    if (filled($item['service_id'] ?? null) && (! $service || $service->status !== 'active')) {
                        throw ValidationException::withMessages(["items.$index.service_id" => 'Selected service is not billable.']);
                    }

                    if (! $service && blank($item['custom_name'] ?? null)) {
                        throw ValidationException::withMessages(["items.$index.custom_name" => 'Custom service name is required.']);
                    }

                    if (! $service && blank($item['custom_price'] ?? null)) {
                        throw ValidationException::withMessages(["items.$index.custom_price" => 'Custom service price is required.']);
                    }

                    $unitCents = $service
                        ? $this->billableUnitCents($service, $item['confirmed_price'] ?? null, $index)
                        : $this->toCents($item['custom_price'] ?? null);
                    $quantity = (int) $item['quantity'];
                    $lineCents = $unitCents * $quantity;
                    $subtotalCents += $lineCents;
                    $performerId = $request->user()->isAdmin()
                        ? ($item['service_performed_by'] ?? $request->user()->id)
                        : $request->user()->id;

                    $items[] = [
                        'service' => $service,
                        'custom_name' => $item['custom_name'] ?? null,
                        'quantity' => $quantity,
                        'unitCents' => $unitCents,
                        'lineCents' => $lineCents,
                        'performerId' => $performerId,
                    ];
                }

                $discountCents = $appointment?->booking_source === 'ONLINE_BOOKING'
                    ? min($subtotalCents, $this->toCents($appointment->discount))
                    : $this->toCents($validated['discount_amount'] ?? 0);
                $homeVisitCents = $this->toCents($validated['home_visit_charge'] ?? 0);

                if ($discountCents > $subtotalCents) {
                    throw ValidationException::withMessages(['discount_amount' => 'Discount cannot exceed subtotal.']);
                }

                $grandCents = max(0, $subtotalCents - $discountCents + $homeVisitCents);
                $payments = $this->validatedPayments($validated, $grandCents);

                $bill = Bill::query()->create([
                    'invoice_number' => $this->nextInvoiceNumber(),
                    'customer_id' => $customer->id,
                    'appointment_id' => $appointment?->id,
                    'appointment_booking_number' => $appointment?->booking_number,
                    'billed_by' => $request->user()->id,
                    'created_by' => $request->user()->id,
                    'subtotal' => $this->fromCents($subtotalCents),
                    'discount_amount' => $this->fromCents($discountCents),
                    'home_visit_charge' => $this->fromCents($homeVisitCents),
                    'grand_total' => $this->fromCents($grandCents),
                    'payment_status' => 'paid',
                    'status' => 'completed',
                    'idempotency_key' => $validated['idempotency_key'],
                    'invoice_public_token' => (string) Str::uuid(),
                    'billed_at' => $billingTimestamp,
                    'billing_date' => $backdated ? $validated['billed_at'] : $businessToday->toDateString(),
                ]);

                foreach ($items as $item) {
                    $bill->items()->create([
                        'service_id' => $item['service']?->id,
                        'service_performed_by' => $item['performerId'],
                        'service_name_snapshot' => $item['service']?->name ?? $item['custom_name'],
                        'service_code_snapshot' => $item['service']?->service_code ?? 'CUSTOM',
                        'category_name_snapshot' => $item['service']?->publicCategoryName() ?? 'Custom',
                        'is_package_snapshot' => (bool) ($item['service']?->is_package ?? false),
                        'quantity' => $item['quantity'],
                        'unit_price' => $this->fromCents($item['unitCents']),
                        'line_total' => $this->fromCents($item['lineCents']),
                        'price_was_confirmed' => $item['service']?->hasEstimatedPrice() ?? true,
                    ]);
                }

                foreach ($payments as $payment) {
                    $bill->payments()->create([
                        ...$payment,
                        'received_by' => $request->user()->id,
                        'paid_at' => now('Asia/Kolkata'),
                    ]);
                }

                if ($appointment && in_array($appointment->status, ['pending', 'confirmed', 'in_progress'], true)) {
                    $appointment->update(['status' => 'completed']);
                }

                Customer::query()->whereKey($customer->id)->update([
                    'total_visits' => DB::raw('total_visits + 1'),
                    'total_spent' => DB::raw('total_spent + '.$this->fromCents($grandCents)),
                    'last_visit_at' => now('Asia/Kolkata'),
                ]);

                return $bill;
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if ($existing = Bill::query()->where('idempotency_key', $validated['idempotency_key'])->first()) {
                return $this->redirectToSuccess($request, $existing);
            }

            Log::error('Billing could not be completed.', [
                'user_id' => $request->user()->id,
                'idempotency_key' => $validated['idempotency_key'],
                'exception' => $exception,
            ]);

            return back()
                ->withInput()
                ->withErrors(['billing' => 'Billing could not be completed. No invoice was created. Please try again.']);
        } catch (\Throwable $exception) {
            Log::error('Billing could not be completed.', [
                'user_id' => $request->user()->id,
                'idempotency_key' => $validated['idempotency_key'],
                'exception' => $exception,
            ]);

            return back()
                ->withInput()
                ->withErrors(['billing' => 'Billing could not be completed. No invoice was created. Please try again.']);
        }

        $invoiceUrl = null;
        try {
            $this->ensureInvoicePdf($bill);
            $invoiceUrl = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        } catch (\Throwable $exception) {
            Log::error('Invoice PDF or secure URL could not be prepared.', [
                'bill_id' => $bill->id,
                'exception_class' => get_class($exception),
            ]);
            $bill->forceFill([
                'whatsapp_invoice_status' => 'failed',
                'whatsapp_invoice_error' => 'Invoice PDF or secure URL is unavailable; WhatsApp was not queued.',
                'whatsapp_invoice_status_at' => now(),
            ])->save();
        }

        if ($invoiceUrl !== null) {
            try {
                if (config('services.whatsapp.billing_provider', 'meta') === 'msg91') {
                    $customer = $bill->customer;
                    if (! $customer?->hasCurrentWhatsAppInvoiceConsent()) {
                        $bill->forceFill(['whatsapp_invoice_status' => 'skipped', 'whatsapp_invoice_status_at' => now()])->save();
                    } else {
                        $recipient = \App\Services\MSG91PhoneNumber::normalize((string) $customer->mobile);
                        if ($recipient === null) {
                            throw new \RuntimeException('Customer mobile number is invalid for WhatsApp.');
                        }
                        $notification = DB::transaction(function () use ($bill, $customer, $recipient, $request): WhatsAppInvoiceNotification {
                            $notification = WhatsAppInvoiceNotification::query()->firstOrCreate(
                                ['idempotency_key' => 'automatic:invoice:'.$bill->id],
                                [
                                    'bill_id' => $bill->id,
                                    'customer_id' => $customer->id,
                                    'initiated_by' => $request->user()->id,
                                    'action_type' => 'automatic',
                                    'provider' => 'msg91',
                                    'recipient' => $recipient,
                                    'template' => (string) config('services.msg91.invoice_template'),
                                    'template_id' => filled(config('services.msg91.invoice_template_id')) ? (string) config('services.msg91.invoice_template_id') : null,
                                    'template_language' => (string) config('services.msg91.invoice_language'),
                                    'template_namespace' => filled(config('services.msg91.invoice_namespace')) ? (string) config('services.msg91.invoice_namespace') : null,
                                    'invoice_url_prefix' => (string) config('services.msg91.invoice_url_prefix'),
                                    'status' => 'queued',
                                    'queued_at' => now(),
                                    'status_at' => now(),
                                ],
                            );
                            if ($notification->wasRecentlyCreated) {
                                $notification->recordEvent('queued');
                                SendWhatsAppInvoiceJob::dispatch($notification->id)->afterCommit();
                            }
                            return $notification;
                        });
                        $notification->syncBill();
                    }
                } else {
                    app(\App\Services\WhatsApp\WhatsAppInvoiceService::class)->sendInvoice($bill->fresh(), $invoiceUrl);
                }
            } catch (\Throwable $exception) {
                Log::error('WhatsApp invoice delivery could not be queued.', ['bill_id' => $bill->id, 'exception_class' => get_class($exception)]);
            }
        }

        return $this->redirectToSuccess($request, $bill);
    }

    public function success(Request $request, Bill $bill): View
    {
        $this->authorizeBill($request, $bill);

        return view('billing.complete', $this->invoiceData($bill));
    }

    public function resendWhatsApp(Request $request, Bill $bill): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);
        abort_unless(config('services.whatsapp.billing_provider', 'meta') === 'msg91', 409);
        $data = $request->validate([
            'confirm_resend' => ['accepted'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        abort_unless($bill->customer?->hasCurrentWhatsAppInvoiceConsent(), 409, 'Customer has not recorded current consent to invoice messages.');

        try {
            $this->ensureInvoicePdf($bill);
            $linkService = app(InvoiceAccessLinkService::class);
            $invoiceUrl = $linkService->issueOrRetrieve($bill);
            $recipient = \App\Services\MSG91PhoneNumber::normalize((string) $bill->customer?->mobile);
            abort_if($recipient === null, 422, 'Customer mobile number is invalid.');
        } catch (\Throwable $exception) {
            return back()->withErrors(['whatsapp' => 'The original invoice PDF link is unavailable. No message was sent.']);
        }

        $notification = DB::transaction(function () use ($request, $bill, $recipient, $data): WhatsAppInvoiceNotification {
            $notification = WhatsAppInvoiceNotification::query()->create([
                'bill_id' => $bill->id,
                'customer_id' => $bill->customer_id,
                'initiated_by' => $request->user()->id,
                'action_type' => 'manual_resend',
                'provider' => 'msg91',
                'recipient' => $recipient,
                'template' => (string) config('services.msg91.invoice_template'),
                'template_id' => filled(config('services.msg91.invoice_template_id')) ? (string) config('services.msg91.invoice_template_id') : null,
                'template_language' => (string) config('services.msg91.invoice_language'),
                'template_namespace' => filled(config('services.msg91.invoice_namespace')) ? (string) config('services.msg91.invoice_namespace') : null,
                'invoice_url_prefix' => (string) config('services.msg91.invoice_url_prefix'),
                'idempotency_key' => 'manual:invoice:'.$bill->id.':'.\Illuminate\Support\Str::uuid(),
                'status' => 'queued',
                'queued_at' => now(),
                'status_at' => now(),
            ]);
            $notification->recordEvent('manual_resend_queued', null, now(), ['actor_id' => $request->user()->id, 'reason' => $data['reason']]);
            SendWhatsAppInvoiceJob::dispatch($notification->id)->afterCommit();
            return $notification;
        });
        $notification->syncBill();

        return back()->with('status', 'Invoice WhatsApp resend queued.');
    }

    public function show(Request $request, Bill $bill): View
    {
        $this->authorizeBill($request, $bill);

        return view('billing.show', $this->invoiceData($bill));
    }

    public function print(Request $request, Bill $bill): View
    {
        $this->authorizeBill($request, $bill);

        return view('billing.invoice-print', $this->invoiceData($bill));
    }

    public function pdf(Request $request, Bill $bill)
    {
        $this->authorizeBill($request, $bill);

        try {
            $this->ensureInvoicePdf($bill);

            return Storage::disk('local')->download(
                $bill->invoice_pdf_path,
                str_replace(['/', '\\'], '-', $bill->invoice_number).'.pdf',
                ['Content-Type' => 'application/pdf'],
            );
        } catch (\Throwable $exception) {
            Log::error('Invoice PDF could not be generated.', [
                'bill_id' => $bill->id,
                'invoice_number' => $bill->invoice_number,
                'exception' => $exception,
            ]);

            return back()->withErrors(['pdf' => 'PDF could not be generated. The invoice is saved. Please try downloading it again.']);
        }
    }

    public function whatsapp(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBill($request, $bill);
        $this->ensureInvoicePdf($bill);
        app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $bill->load('customer', 'items', 'payments');
        $message = $this->luxuryWhatsAppBillMessage($bill);

        return redirect()->away('https://wa.me/91'.$bill->customer->mobile.'?text='.rawurlencode($message));
    }

    public function publicInvoice(string $token)
    {
        $hasSecureTokenSchema = Schema::hasColumn('bills', 'invoice_access_token_hash')
            && Schema::hasColumn('bills', 'invoice_access_expires_at')
            && Schema::hasColumn('bills', 'invoice_access_revoked_at');

        if ($hasSecureTokenSchema && preg_match('/^[a-f0-9]{64}$/', $token)) {
            $bill = Bill::query()
                ->where('invoice_access_token_hash', hash('sha256', $token))
                ->whereNull('invoice_access_revoked_at')
                ->where('invoice_access_expires_at', '>', now())
                ->firstOrFail();
        } else {
            $bill = Bill::query()->where('invoice_public_token', $token)->firstOrFail();
        }

        $this->ensureInvoicePdf($bill);

        return Storage::disk('local')->response(
            $bill->invoice_pdf_path,
            str_replace(['/', '\\'], '-', $bill->invoice_number).'.pdf',
            ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'],
        );
    }

    public function revokeInvoiceLink(Request $request, Bill $bill): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);
        abort_unless(
            Schema::hasColumn('bills', 'invoice_access_revoked_at'),
            404,
        );

        $bill->forceFill(['invoice_access_revoked_at' => now()])->save();

        return back()->with('status', 'Customer invoice link revoked.');
    }

    private function invoiceData(Bill $bill): array
    {
        $bill->load(['customer', 'appointment', 'billedBy', 'items.performer', 'payments']);

        return [
            'bill' => $bill,
            'invoiceUrl' => app(InvoiceAccessLinkService::class)->urlForExisting($bill),
            'whatsappNotifications' => $bill->whatsappInvoiceNotifications()->with(['initiatedBy', 'events'])->latest()->get(),
            'invoiceUrl' => app(InvoiceAccessLinkService::class)->urlForExisting($bill),
            'whatsappNotifications' => $bill->whatsappInvoiceNotifications()->with(['initiatedBy', 'events'])->latest()->get(),
            'settings' => SalonSetting::cached(),
            'logoDataUri' => $this->logoDataUri(),
        ];
    }

    private function authorizeBill(Request $request, Bill $bill): void
    {
        abort_if($request->user()->isStaff() && $bill->billed_by !== $request->user()->id, 403);
    }

    private function routePrefix(Request $request): string
    {
        return $request->user()->isAdmin() ? 'admin' : 'staff';
    }

    private function redirectToSuccess(Request $request, Bill $bill): RedirectResponse
    {
        return new RedirectResponse(route($this->routePrefix($request).'.billing.success', $bill, false));
    }

    private function normalizeCustomerName(string $name): string
    {
        $name = preg_replace('/\s+/', ' ', trim($name)) ?: '';

        return Str::title(Str::lower($name));
    }

    private function billableUnitCents(Service $service, mixed $confirmedPrice, int $index): int
    {
        if ($service->hasEstimatedPrice()) {
            if (! filled($confirmedPrice)) {
                throw ValidationException::withMessages(["items.$index.confirmed_price" => 'Confirmed Price is required for this service.']);
            }

            $confirmedCents = $this->toCents($confirmedPrice);
            $minimumCents = $service->minimum_price !== null ? $this->toCents($service->minimum_price) : null;
            $maximumCents = $service->maximum_price !== null ? $this->toCents($service->maximum_price) : null;

            if ($minimumCents !== null && $confirmedCents < $minimumCents) {
                throw ValidationException::withMessages(["items.$index.confirmed_price" => $service->name.' price must be at least '.Money::inr($service->minimum_price).'.']);
            }

            if ($maximumCents !== null && $confirmedCents > $maximumCents) {
                throw ValidationException::withMessages(["items.$index.confirmed_price" => $service->name.' price must not exceed '.Money::inr($service->maximum_price).'.']);
            }

            return $confirmedCents;
        }

        return $this->toCents($service->discounted_price ?: $service->price);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validatedPayments(array $validated, int $grandCents): array
    {
        if ($validated['payment_method'] === 'other' && blank($validated['payment_note'] ?? null)) {
            throw ValidationException::withMessages(['payment_note' => 'A short note is required for Other payment.']);
        }

        if ($validated['payment_method'] !== 'split') {
            return [[
                'payment_method' => $validated['payment_method'],
                'amount' => $this->fromCents($grandCents),
                'method_note' => $validated['payment_note'] ?? null,
            ]];
        }

        $payments = [];
        $total = 0;
        foreach ($validated['split_payments'] ?? [] as $index => $payment) {
            if (blank($payment['method'] ?? null) || blank($payment['amount'] ?? null)) {
                continue;
            }

            $amount = $this->toCents($payment['amount']);
            $total += $amount;
            $payments[] = [
                'payment_method' => $payment['method'],
                'amount' => $this->fromCents($amount),
                'method_note' => $validated['payment_note'] ?? null,
            ];
        }

        if ($payments === [] || $total !== $grandCents) {
            throw ValidationException::withMessages(['split_payments' => 'Split payments must exactly match the grand total.']);
        }

        return $payments;
    }

    private function nextInvoiceNumber(): string
    {
        $prefix = SalonSetting::getValue('invoice_prefix', '5STAR') ?: '5STAR';
        $period = now('Asia/Kolkata')->format('Y/m');
        $stem = $prefix.'/'.$period.'/';
        $latest = Bill::query()
            ->where('invoice_number', 'like', $stem.'%')
            ->lockForUpdate()
            ->orderByDesc('invoice_number')
            ->value('invoice_number');
        $next = $latest ? ((int) Str::afterLast($latest, '/') + 1) : 1;

        return $stem.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private function nextCustomerCode(): string
    {
        return (new \App\Services\CustomerCodeGenerator)->generate();
    }

    private function luxuryWhatsAppBillMessage(Bill $bill): string
    {
        $payments = $bill->payments
            ->pluck('payment_method')
            ->filter()
            ->map(fn (string $method) => Str::headline($method))
            ->unique()
            ->join(' + ');

        $lines = [
            "{$bill->customer->name}, your 5 Star experience is complete.",
            '',
            '5 STAR NEW LOOK SALON',
            '',
            'VISIT DETAILS',
            'Name: '.$bill->customer->name,
            'Mobile: +91 '.$bill->customer->mobile,
            'Visit Date: '.$bill->billed_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A'),
            'Services:',
        ];

        foreach ($bill->items as $item) {
            $quantity = $item->quantity > 1 ? ' x'.$item->quantity : '';
            $lines[] = '- '.$item->service_name_snapshot.$quantity.' - '.Money::inr($item->line_total);
        }

        $lines = array_merge($lines, [
            '',
            'BILL DETAILS',
            'Invoice No: '.$bill->invoice_number,
        ]);

        if ($payments !== '') {
            $lines[] = 'Payment: '.$payments;
        }

        $lines[] = 'Subtotal: '.Money::inr($bill->subtotal);

        if ((float) $bill->discount_amount > 0) {
            $lines[] = 'Discount: '.Money::inr($bill->discount_amount);
        }

        if ((float) $bill->home_visit_charge > 0) {
            $lines[] = 'Visit Charge: '.Money::inr($bill->home_visit_charge);
        }

        $lines = array_merge($lines, [
            'Grand Total: '.Money::inr($bill->grand_total),
            '',
            'View / Download Your Bill',
            app(InvoiceAccessLinkService::class)->urlForExisting($bill)
                ?? route('invoice.public', $bill->invoice_public_token),
            '',
            'Thank you for choosing 5 Star Newlook A/C.',
            'Where every visit becomes an experience.',
        ]);

        return collect($lines)->filter(fn ($line) => $line !== null)->join("\n");
    }

    private function toCents(mixed $value): int
    {
        $normalized = preg_replace('/[^\d.]/', '', (string) $value) ?: '0';
        [$whole, $decimal] = array_pad(explode('.', $normalized, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad(substr($decimal, 0, 2), 2, '0');
    }

    private function fromCents(int $cents): string
    {
        $whole = intdiv($cents, 100);
        $decimal = abs($cents % 100);

        return $whole.'.'.str_pad((string) $decimal, 2, '0', STR_PAD_LEFT);
    }

    private function logoDataUri(): ?string
    {
        $path = public_path('images/brand/5-star-new-look-salon-logo.png');
        if (! File::exists($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode(File::get($path));
    }

    private function ensureInvoicePdf(Bill $bill): void
    {
        if (filled($bill->invoice_pdf_path) && Storage::disk('local')->exists($bill->invoice_pdf_path)) {
            return;
        }

        if (blank($bill->invoice_public_token)) {
            $bill->forceFill(['invoice_public_token' => (string) Str::uuid()])->save();
        }

        $pdf = Pdf::loadView('billing.invoice-pdf', $this->invoiceData($bill))->setPaper('a4');
        $path = $bill->invoice_pdf_path ?: 'invoices/'.$bill->invoice_public_token.'.pdf';

        Storage::disk('local')->put($path, $pdf->output());
        $bill->forceFill(['invoice_pdf_path' => $path])->save();
    }

}
