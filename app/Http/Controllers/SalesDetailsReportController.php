<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Contact;
use App\Exports\SalesDetailsExport;
use App\Transaction;
use App\Utils\BusinessUtil;
use Excel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;

class SalesDetailsReportController extends Controller
{
    public function __construct(protected BusinessUtil $businessUtil) {}

    public function index()
    {
        $this->authorizeReport();

        $business_id = (int) request()->session()->get('user.business_id');
        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $customers = Contact::customersDropdown($business_id, false);

        return view('sell.sales_details')->with(compact('business_locations', 'customers'));
    }

    public function data(Request $request)
    {
        $this->authorizeReport();

        $business_id = (int) $request->session()->get('user.business_id');
        $query = $this->baseQuery($business_id);
        $this->applyFilters($query, $request);

        $totals = $this->totalsFromQuery($query);

        return Datatables::of($query)
            ->editColumn('transaction_date', function ($row) {
                return $this->formatDate($row->transaction_date);
            })
            ->editColumn('invoice_no', function ($row) {
                $invoice = e($row->invoice_no);
                if (! $this->canViewSell()) {
                    return $invoice;
                }

                return '<a href="#" data-href="'.action([\App\Http\Controllers\SellController::class, 'show'], [$row->id]).'" class="btn-modal sales-details-invoice-link" data-container=".view_modal">'.$invoice.'</a>';
            })
            ->addColumn('customer_name', function ($row) {
                $name = $this->customerDisplayName($row);

                return $name !== '' ? e($name) : '—';
            })
            ->addColumn('bill_to_name', function ($row) {
                $name = $this->billToDisplayName($row);

                return $name !== '' ? e($name) : '—';
            })
            ->editColumn('payment_status', function ($row) {
                return view('sell.partials.payment_status', [
                    'payment_status' => $row->payment_status,
                    'id' => $row->id,
                ])->render();
            })
            ->editColumn('final_total', function ($row) {
                return '<span class="display_currency" data-currency_symbol="true" data-orig-value="'.(float) $row->final_total.'">'.(float) $row->final_total.'</span>';
            })
            ->editColumn('total_paid', function ($row) {
                return '<span class="display_currency" data-currency_symbol="true" data-orig-value="'.(float) $row->total_paid.'">'.(float) $row->total_paid.'</span>';
            })
            ->addColumn('outstanding', function ($row) {
                $due = (float) $row->final_total - (float) $row->total_paid;

                return '<span class="display_currency" data-currency_symbol="true" data-orig-value="'.$due.'">'.$due.'</span>';
            })
            ->filterColumn('customer_name', function ($q, $keyword) {
                $q->where(function ($inner) use ($keyword) {
                    $inner->where('contacts.name', 'like', "%{$keyword}%")
                        ->orWhere('contacts.supplier_business_name', 'like', "%{$keyword}%")
                        ->orWhere('contacts.mobile', 'like', "%{$keyword}%")
                        ->orWhere('transactions.invoice_bill_name', 'like', "%{$keyword}%");
                });
            })
            ->orderColumn('customer_name', 'contacts.name $1')
            ->filterColumn('bill_to_name', function ($q, $keyword) {
                $q->where(function ($inner) use ($keyword) {
                    $inner->where('transactions.invoice_bill_name', 'like', "%{$keyword}%")
                        ->orWhere(function ($fallback) use ($keyword) {
                            $fallback->where(function ($blank) {
                                $blank->whereNull('transactions.invoice_bill_name')
                                    ->orWhereRaw("TRIM(transactions.invoice_bill_name) = ''");
                            })->where(function ($name) use ($keyword) {
                                $name->where('contacts.name', 'like', "%{$keyword}%")
                                    ->orWhere('contacts.supplier_business_name', 'like', "%{$keyword}%");
                            });
                        });
                });
            })
            ->orderColumn('bill_to_name', "COALESCE(NULLIF(TRIM(transactions.invoice_bill_name), ''), NULLIF(TRIM(contacts.supplier_business_name), ''), contacts.name) $1")
            ->orderColumn('outstanding', '(transactions.final_total - COALESCE((SELECT SUM(IF(TP.is_return = 1,-1*TP.amount,TP.amount)) FROM transaction_payments AS TP WHERE TP.transaction_id=transactions.id),0)) $1')
            ->setRowAttr([
                'data-href' => function ($row) {
                    if (! $this->canViewSell()) {
                        return '';
                    }

                    return action([\App\Http\Controllers\SellController::class, 'show'], [$row->id]);
                },
            ])
            ->rawColumns(['invoice_no', 'customer_name', 'bill_to_name', 'payment_status', 'final_total', 'total_paid', 'outstanding'])
            ->with(['totals' => $totals])
            ->make(true);
    }

    public function export(Request $request)
    {
        $this->authorizeReport();

        $format = strtolower((string) $request->input('format', 'csv'));
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            $format = 'csv';
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $query = $this->baseQuery($business_id);
        $this->applyFilters($query, $request);
        $totals = $this->totalsFromQuery($query);

        $rows = (clone $query)
            ->orderByDesc('transactions.transaction_date')
            ->orderByDesc('transactions.id')
            ->get()
            ->map(function ($row) {
                $sales = (float) $row->final_total;
                $paid = (float) $row->total_paid;
                $name = $this->customerDisplayName($row);

                return [
                    $this->formatDate($row->transaction_date),
                    (string) $row->invoice_no,
                    $name,
                    $this->billToDisplayName($row),
                    (string) ($row->mobile ?? ''),
                    (string) ($row->location_name ?? ''),
                    ucfirst((string) $row->payment_status),
                    round($sales, 4),
                    round($paid, 4),
                    round($sales - $paid, 4),
                ];
            })
            ->values()
            ->all();

        $stamp = now()->format('Y-m-d_His');
        $filter = (string) $request->input('payment_filter', 'all');
        $baseName = 'sales-details-'.$filter.'-'.$stamp;

        $filterLabel = match ($filter) {
            'paid' => 'Paid',
            'outstanding' => 'Outstanding',
            default => 'All',
        };
        $start = (string) $request->input('start_date', '');
        $end = (string) $request->input('end_date', '');
        $dateRange = ($start !== '' && $end !== '') ? ($start.' ~ '.$end) : 'All dates';
        $meta = [
            'business' => (string) $request->session()->get('business.name', 'Sales Details'),
            'date_range' => $dateRange,
            'filter' => $filterLabel,
            'generated' => now()->format('Y-m-d H:i'),
        ];

        if ($format === 'xlsx') {
            return Excel::download(new SalesDetailsExport($rows, $totals, $meta), $baseName.'.xlsx');
        }

        $filename = $baseName.'.csv';

        return response()->streamDownload(function () use ($rows, $totals, $meta) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [$meta['business']]);
            fputcsv($out, ['Sales Details Report']);
            fputcsv($out, ['Date range', $meta['date_range'], 'Filter', $meta['filter'], 'Generated', $meta['generated']]);
            fputcsv($out, []);
            fputcsv($out, ['How many sales', 'How much sales', 'How many paid', 'How much was paid', 'How many outstanding', 'How much is outstanding']);
            fputcsv($out, [$totals['invoice_count'], $totals['sales'], $totals['paid_count'], $totals['paid'], $totals['outstanding_count'], $totals['outstanding']]);
            fputcsv($out, []);
            fputcsv($out, ['Date', 'Invoice No', 'Customer', 'Bill to Name', 'Mobile', 'Location', 'Payment Status', 'Sales', 'Paid', 'Outstanding']);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fputcsv($out, ['', '', '', '', '', '', 'TOTAL', $totals['sales'], $totals['paid'], $totals['outstanding']]);
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function canViewSell(): bool
    {
        return $this->businessUtil->is_admin(auth()->user())
            || auth()->user()->can('sell.view')
            || auth()->user()->can('direct_sell.view')
            || auth()->user()->can('direct_sell.access')
            || auth()->user()->can('view_own_sell_only');
    }

    protected function authorizeReport(): void
    {
        $is_admin = $this->businessUtil->is_admin(auth()->user());
        if (! $is_admin && ! auth()->user()->hasAnyPermission([
            'sell.view', 'sell.create', 'direct_sell.access', 'direct_sell.view',
            'view_own_sell_only', 'view_commission_agent_sell',
        ])) {
            abort(403, 'Unauthorized action.');
        }
    }

    protected function baseQuery(int $business_id)
    {
        $paidSql = 'COALESCE((SELECT SUM(IF(TP.is_return = 1,-1*TP.amount,TP.amount)) FROM transaction_payments AS TP WHERE TP.transaction_id = transactions.id), 0)';

        $query = Transaction::query()
            ->leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
            ->join('business_locations as bl', 'transactions.location_id', '=', 'bl.id')
            ->where('transactions.business_id', $business_id)
            ->where('transactions.type', 'sell')
            ->where('transactions.status', 'final')
            ->where(function ($q) {
                $q->where('transactions.sub_type', '!=', 'project_invoice')
                    ->orWhereNull('transactions.sub_type');
            })
            ->where(function ($q) {
                $q->where('transactions.is_direct_sale', 1)
                    ->orWhere(function ($q2) {
                        $q2->where('transactions.is_direct_sale', 0)->whereNull('transactions.sub_type');
                    });
            })
            ->select(
                'transactions.id',
                'transactions.transaction_date',
                'transactions.invoice_no',
                'transactions.invoice_bill_name',
                'transactions.payment_status',
                'transactions.final_total',
                'contacts.name',
                'contacts.supplier_business_name',
                'contacts.mobile',
                'bl.name as location_name',
                DB::raw($paidSql.' as total_paid')
            )
            ->notEcommerce();

        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $query->whereIn('transactions.location_id', $permitted);
        }

        Transaction::applyStaffSalesVisibility($query, 'transactions.');

        if (! auth()->user()->can('direct_sell.view') && ! $this->businessUtil->is_admin(auth()->user())) {
            $query->where(function ($q) {
                if (auth()->user()->hasAnyPermission(['view_own_sell_only', 'access_own_shipping'])) {
                    $q->where('transactions.created_by', request()->session()->get('user.id'));
                }
                if (auth()->user()->hasAnyPermission(['view_commission_agent_sell', 'access_commission_agent_shipping'])) {
                    $q->orWhere('transactions.commission_agent', request()->session()->get('user.id'));
                }
            });
        }

        $is_admin = $this->businessUtil->is_admin(auth()->user());
        if (! $is_admin) {
            $payment_status_arr = [];
            if (auth()->user()->can('view_paid_sells_only')) {
                $payment_status_arr[] = 'paid';
            }
            if (auth()->user()->can('view_due_sells_only')) {
                $payment_status_arr[] = 'due';
            }
            if (auth()->user()->can('view_partial_sells_only')) {
                $payment_status_arr[] = 'partial';
            }
            if (! empty($payment_status_arr)) {
                $query->whereIn('transactions.payment_status', $payment_status_arr);
            } elseif (auth()->user()->can('view_overdue_sells_only')) {
                $query->whereIn('transactions.payment_status', ['due', 'partial']);
            }
        }

        return $query;
    }

    protected function applyFilters($query, Request $request): void
    {
        if ($request->filled('location_id')) {
            $query->where('transactions.location_id', (int) $request->input('location_id'));
        }

        if ($request->filled('customer_id')) {
            $query->where('contacts.id', (int) $request->input('customer_id'));
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->where('transactions.transaction_date', '>=', $request->input('start_date').' 00:00:00')
                ->where('transactions.transaction_date', '<=', $request->input('end_date').' 23:59:59');
        }

        $filter = (string) $request->input('payment_filter', 'all');
        if ($filter === 'paid') {
            $query->where('transactions.payment_status', 'paid');
        } elseif ($filter === 'outstanding') {
            $query->whereIn('transactions.payment_status', ['due', 'partial']);
        }
    }

    protected function totalsFromQuery($query): array
    {
        $inner = (clone $query)->reorder()->toBase();
        $inner->orders = null;
        $inner->limit = null;
        $inner->offset = null;
        $row = DB::query()
            ->fromSub($inner, 'sales_details')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN 1 ELSE 0 END), 0) as paid_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status IN ('due', 'partial') THEN 1 ELSE 0 END), 0) as outstanding_count")
            ->selectRaw('COALESCE(SUM(final_total), 0) as sales')
            ->selectRaw('COALESCE(SUM(total_paid), 0) as paid')
            ->selectRaw('COALESCE(SUM(final_total - total_paid), 0) as outstanding')
            ->first();

        return [
            'invoice_count' => (int) ($row->invoice_count ?? 0),
            'paid_count' => (int) ($row->paid_count ?? 0),
            'outstanding_count' => (int) ($row->outstanding_count ?? 0),
            'sales' => round((float) ($row->sales ?? 0), 4),
            'paid' => round((float) ($row->paid ?? 0), 4),
            'outstanding' => round((float) ($row->outstanding ?? 0), 4),
        ];
    }

    protected function customerDisplayName($row): string
    {
        return trim((string) ($row->supplier_business_name ?: $row->name));
    }

    protected function billToDisplayName($row): string
    {
        $billName = trim((string) ($row->invoice_bill_name ?? ''));
        if ($billName !== '') {
            return $billName;
        }

        return $this->customerDisplayName($row);
    }

    protected function formatDate($value): string
    {
        if (empty($value)) {
            return '';
        }

        try {
            return \Carbon\Carbon::parse($value)->format(session('business.date_format', 'Y-m-d').' H:i');
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }
}
