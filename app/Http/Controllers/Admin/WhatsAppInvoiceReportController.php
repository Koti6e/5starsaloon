<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppInvoiceNotification;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WhatsAppInvoiceReportController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'status' => ['nullable', 'in:queued,sending,accepted,sent,delivered,read,failed,unknown,skipped'],
            'invoice' => ['nullable', 'string', 'max:100'],
            'customer' => ['nullable', 'string', 'max:100'],
        ]);
        $query = WhatsAppInvoiceNotification::query()->with(['bill', 'customer', 'initiatedBy'])->latest();
        if (filled($filters['from'] ?? null)) $query->whereDate('created_at', '>=', $filters['from']);
        if (filled($filters['to'] ?? null)) $query->whereDate('created_at', '<=', $filters['to']);
        if (filled($filters['status'] ?? null)) $query->where('status', $filters['status']);
        if (filled($filters['invoice'] ?? null)) $query->whereHas('bill', fn ($q) => $q->where('invoice_number', 'like', '%'.$filters['invoice'].'%'));
        if (filled($filters['customer'] ?? null)) $query->whereHas('customer', fn ($q) => $q->where('name', 'like', '%'.$filters['customer'].'%')->orWhere('mobile', 'like', '%'.$filters['customer'].'%'));

        $stats = (clone $query)->reorder()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $total = (int) $stats->sum();
        $delivered = (int) ($stats['delivered'] ?? 0) + (int) ($stats['read'] ?? 0);

        return view('admin.whatsapp-invoices.index', [
            'notifications' => $query->paginate(25)->withQueryString(),
            'filters' => $filters,
            'stats' => $stats,
            'total' => $total,
            'successRate' => $total ? round(100 * $delivered / $total, 1) : 0,
        ]);
    }
}
