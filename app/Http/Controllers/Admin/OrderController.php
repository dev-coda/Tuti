<?php

namespace App\Http\Controllers\Admin;

use App\Exports\OrdersExport;
use App\Exports\OrdersMonthlyExport;
use App\Exports\OrdersDailyAuditExport;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessOrderAsync;
use App\Models\ExportFile;
use App\Models\Order;
use App\Models\User;
use App\Repositories\OrderRepository;
use App\Services\DraftOrderReconciliationService;
use App\Support\QueueConnection;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use App\Models\Setting;
use App\Models\Brand;
use App\Models\Vendor;

class OrderController extends Controller
{


    public function index(Request $request)
    {
        $orders = Order::query()
            ->when($request->seller_id, function ($query, $seller_id) {
                $query->where('seller_id', $seller_id);
            })

            ->when($request->q, function ($query, $q) {
                $searchTerm = strtolower(trim($q));
                $query->where(function ($qry) use ($searchTerm) {
                    // Search by order ID (case-insensitive, supports partial matches)
                    $qry->whereRaw('CAST(id AS TEXT) ILIKE ?', ['%' . $searchTerm . '%'])
                        // Search by client name (case-insensitive)
                        ->orWhereHas('user', function ($subQuery) use ($searchTerm) {
                            $subQuery->whereRaw('LOWER(name) LIKE ?', ['%' . $searchTerm . '%'])
                                      ->orWhereRaw('LOWER(document) LIKE ?', ['%' . $searchTerm . '%']);
                        });
                });
            })

            ->when($request->zone, function ($query) use ($request) {
                if ($request->zone !== '') {
                    $query->whereHas('user', function ($subQuery) use ($request) {
                        $subQuery->where('zone', $request->zone);
                    });
                }
            })

            // Filter orders that include at least one product of a given brand
            ->when($request->filled('brand_id') && $request->brand_id !== '', function ($query) use ($request) {
                $brandId = (int) $request->brand_id;
                $query->whereHas('products.product', function ($sub) use ($brandId) {
                    $sub->where('brand_id', $brandId);
                });
            })
            // Filter orders that include at least one product of a given vendor
            ->when($request->filled('vendor_id') && $request->vendor_id !== '', function ($query) use ($request) {
                $vendorId = (int) $request->vendor_id;
                $query->whereHas('products.product.brand', function ($sub) use ($vendorId) {
                    $sub->where('vendor_id', $vendorId);
                });
            })

            ->when($request->filled('from_date') && $request->filled('to_date'), function ($query) use ($request) {
                $query->whereBetween('created_at', [
                    Carbon::parse($request->from_date)->startOfDay(),
                    Carbon::parse($request->to_date)->endOfDay(),
                ]);
            })

            ->with(['user', 'seller'])
            ->withCount('products')
            ->withSum('products', 'quantity')
            ->orderByDesc('id')
            ->paginate()
            ->withQueryString();

        $sellers = User::whereHas('roles', function ($query) {
            $query->where('name', 'seller');
        })->pluck('name', 'id')->prepend('Vendedores', '');

        $zones = User::whereHas('orders')
            ->select('zone')
            ->distinct()
            ->whereNotNull('zone')
            ->orderBy('zone', 'asc')
            ->pluck('zone');

        $brands = Brand::orderBy('name')->pluck('name', 'id')->prepend('Todas las marcas', '');
        $vendors = Vendor::orderBy('name')->pluck('name', 'id')->prepend('Todos los vendors', '');

        return view('orders.index', compact('orders', 'sellers', 'zones', 'brands', 'vendors'));
    }

    public function edit(Order $order)
    {


        $order->load([
            'user',
            'seller',
            'bonifications' => ['product', 'bonification'],
            'products' => [
                'product' => [
                    'variation',
                    'bonifications.product'
                ]
            ]
        ]);
        $context = compact('order');
        return view('orders.edit', $context);
    }

    /**
     * Queue an async export of orders filtered by date range.
     *
     * Multi-month ranges are too large to export synchronously (the request
     * times out), so the file is generated in the background and made
     * available via "Mis Exportaciones".
     */
    public function export(Request $request)
    {
        $from_date = $request->input('from_date');
        $to_date = $request->input('to_date') ?: Carbon::now()->toDateString();

        if (!$from_date) {
            $message = 'Por favor ingresa un rango de fechas.';

            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }

            return redirect()->back()->withErrors(['error' => $message]);
        }

        $from = Carbon::parse($from_date)->startOfDay();
        $to = Carbon::parse($to_date)->endOfDay();

        $params = [
            'label' => 'Pedidos ' . $from->format('d/m/Y') . ' a ' . $to->format('d/m/Y'),
            'from_date' => $from->toDateTimeString(),
            'to_date' => $to->toDateTimeString(),
            'brand_id' => $request->input('brand_id'),
            'vendor_id' => $request->input('vendor_id'),
            'q' => $request->input('q'),
            'seller_id' => $request->input('seller_id'),
            'zone' => $request->input('zone'),
        ];

        $filename = 'pedidos_' . $from->format('Ymd') . '_' . $to->format('Ymd') . '_' . time() . '.xlsx';

        $exportFile = ExportFile::create([
            'user_id' => auth()->id(),
            'type' => 'orders_custom',
            'filename' => $filename,
            'file_path' => "exports/orders/custom/{$filename}",
            'status' => ExportFile::STATUS_PENDING,
            'params' => $params,
        ]);

        try {
            (new OrdersExport(
                $params['from_date'],
                $params['to_date'],
                $params['brand_id'],
                $params['vendor_id'],
                $params['q'],
                $params['seller_id'],
                $params['zone']
            ))
                ->queue($exportFile->file_path, 'local')
                ->chain([
                    function () use ($exportFile) {
                        $p = $exportFile->params;

                        $totalRecords = (new OrdersExport(
                            $p['from_date'],
                            $p['to_date'],
                            $p['brand_id'] ?? null,
                            $p['vendor_id'] ?? null,
                            $p['q'] ?? null,
                            $p['seller_id'] ?? null,
                            $p['zone'] ?? null
                        ))->query()->count();

                        $exportFile->markAsCompleted($totalRecords);
                    },
                ]);

            $exportFile->markAsProcessing();

            $message = 'La exportación de pedidos se está generando en segundo plano. Descárgala desde "Mis Exportaciones" cuando esté lista.';

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'export_id' => $exportFile->id,
                ]);
            }

            return redirect()->back()->with('success', $message);
        } catch (\Throwable $e) {
            $exportFile->markAsFailed($e->getMessage());

            $message = 'No se pudo iniciar la exportación: ' . $e->getMessage();

            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 500);
            }

            return redirect()->back()->withErrors(['error' => $message]);
        }
    }

    /**
     * Export audit report from date to now
     */
    public function exportAudit(Request $request)
    {
        $fromDate = $request->input('from_date', Carbon::yesterday()->format('Y-m-d'));
        
        // Validate date format
        try {
            $parsedFromDate = Carbon::parse($fromDate)->format('Y-m-d');
        } catch (\Exception $e) {
            return redirect()->back()->withErrors(['error' => 'Formato de fecha inválido.']);
        }

        $todayStr = Carbon::now()->format('Ymd');
        $fromDateStr = str_replace('-', '', $parsedFromDate);
        $filename = 'auditoria_pedidos_' . $fromDateStr . '_a_' . $todayStr . '.xlsx';
        
        return Excel::download(new OrdersDailyAuditExport($parsedFromDate), $filename);
    }

    public function resend(Order $order)
    {
        // Orders that were never attempted sit in PENDING, so allow any state
        // that still needs transmitting rather than only webservice errors.
        if (! $order->awaitingTransmission()) {
            return redirect()->back()->with('error', 'Esta orden no puede ser reenviada.');
        }

        try {
            // Forcefully refresh the Microsoft token before resending
            $this->refreshMicrosoftToken();

            // Express/Coordinadora orders go to FV + guía, not the legacy presales XML.
            if ($order->usesFvFulfillment()) {
                $result = OrderRepository::retryXmlTransmission($order);

                return $result['success']
                    ? redirect()->back()->with('success', $result['message'])
                    : redirect()->back()->with('error', $result['message']);
            }

            // Resend the order using the same method from OrderRepository
            OrderRepository::presalesOrder($order);

            return redirect()->back()->with('success', 'Orden reenviada exitosamente.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Error al reenviar la orden: ' . $e->getMessage());
        }
    }

    /**
     * Re-queue an order through the normal ProcessOrderAsync pipeline.
     *
     * The unique lock is cleared first, otherwise a job still inside its backoff
     * window would silently swallow this dispatch.
     */
    public function redispatch(Order $order)
    {
        if ($order->status_id === Order::STATUS_PROCESSED) {
            return redirect()->back()->with('error', 'Esta orden ya fue procesada.');
        }

        try {
            $connection = QueueConnection::forBackgroundWork();

            Cache::forget('laravel_unique_job:' . ProcessOrderAsync::class . 'order-' . $order->id);

            $order->markAsManuallyRetried();

            ProcessOrderAsync::dispatch($order)->onConnection($connection);

            return redirect()->back()->with(
                'success',
                sprintf('Orden #%d re-encolada en la conexión "%s".', $order->id, $connection)
            );
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Error al re-encolar la orden: ' . $e->getMessage());
        }
    }

    private function refreshMicrosoftToken()
    {
        \App\Services\MicrosoftTokenService::refresh();
    }

    /**
     * Retry XML transmission for an order
     */
    public function retryXmlTransmission(Order $order)
    {
        $result = OrderRepository::retryXmlTransmission($order);

        if ($result['success']) {
            return redirect()->back()->with('success', $result['message']);
        } else {
            return redirect()->back()->with('error', $result['message']);
        }
    }

    /**
     * Refetch Dynamics rutero/client data for a draft order and attempt transmission.
     *
     * Drafts are blocked until the client has a valid CustRuteroID; this re-queries
     * getRuteros, promotes the client when possible, then queues eligible drafts.
     */
    public function syncClientForDraft(Order $order, DraftOrderReconciliationService $reconciliationService)
    {
        if ($order->status_id !== Order::STATUS_DRAFT) {
            return redirect()->back()->with('error', 'Solo aplica a pedidos en borrador.');
        }

        $user = $order->user;
        if (! $user) {
            return redirect()->back()->with('error', 'El pedido no tiene cliente asociado.');
        }

        if ($user->roles()->exists()) {
            return redirect()->back()->with('error', 'Solo aplica a clientes, no a usuarios administrativos o vendedores.');
        }

        $result = $reconciliationService->syncUserFromRutero($user, true, true);

        $order->refresh();

        return redirect()->back()->with(
            $result['success'] ? 'success' : 'error',
            $result['message']
        );
    }

    /**
     * Retry sending order confirmation email
     */
    public function retryConfirmationEmail(Order $order)
    {
        $result = $order->retryConfirmationEmail();

        if ($result['success']) {
            return redirect()->back()->with('success', $result['message']);
        } else {
            return redirect()->back()->with('error', $result['message']);
        }
    }

    /**
     * Retry sending order status email
     */
    public function retryStatusEmail(Order $order)
    {
        $result = $order->retryStatusEmail();

        if ($result['success']) {
            return redirect()->back()->with('success', $result['message']);
        } else {
            return redirect()->back()->with('error', $result['message']);
        }
    }

    /**
     * Create a monthly export (async)
     */
    public function exportMonthly(Request $request)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:2020|max:' . (date('Y') + 1),
            'month' => 'required|integer|min:1|max:12',
        ]);

        $year = $validated['year'];
        $month = $validated['month'];
        $monthName = Carbon::create($year, $month)->locale('es')->translatedFormat('F Y');

        // Create export file record
        $exportFile = ExportFile::create([
            'user_id' => auth()->id(),
            'type' => 'orders_monthly',
            'filename' => "pedidos_{$year}_{$month}_" . time() . '.xlsx',
            'file_path' => "exports/orders/{$year}/{$month}/pedidos_{$year}_{$month}_" . time() . '.xlsx',
            'status' => ExportFile::STATUS_PENDING,
            'params' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $monthName,
            ],
        ]);

        // Queue the export
        try {
            (new OrdersMonthlyExport($year, $month, auth()->id()))
                ->queue($exportFile->file_path)
                ->chain([
                    function () use ($exportFile) {
                        // Count total records
                        $year = $exportFile->params['year'];
                        $month = $exportFile->params['month'];
                        $startDate = Carbon::createFromDate($year, $month, 1)->startOfMonth();
                        $endDate = Carbon::createFromDate($year, $month, 1)->endOfMonth();

                        // Count only orders matching the export filter (processed, shipped, delivered)
                        $totalRecords = Order::whereBetween('created_at', [$startDate, $endDate])
                            ->whereIn('status_id', [Order::STATUS_PROCESSED, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED])
                            ->count();

                        $exportFile->markAsCompleted($totalRecords);
                    }
                ]);

            $exportFile->markAsProcessing();

            return response()->json([
                'success' => true,
                'message' => "Exportación iniciada para {$monthName}. Recibirás una notificación cuando esté lista.",
                'export_id' => $exportFile->id,
            ]);
        } catch (\Exception $e) {
            $exportFile->markAsFailed($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error al iniciar la exportación: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get user's export files
     */
    public function getExports(Request $request)
    {
        $exports = ExportFile::forUser(auth()->id())
            ->whereIn('type', ['orders_monthly', 'orders_custom'])
            ->recent(90) // Last 90 days
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($export) {
                return [
                    'id' => $export->id,
                    'filename' => $export->filename,
                    'status' => $export->status,
                    'label' => $export->params['label'] ?? $export->params['month_name'] ?? $export->filename,
                    'month_name' => $export->params['month_name'] ?? '',
                    'total_records' => $export->total_records,
                    'file_size' => $export->file_size,
                    'created_at' => $export->created_at->format('Y-m-d H:i'),
                    'completed_at' => $export->completed_at?->format('Y-m-d H:i'),
                    'download_url' => $export->download_url,
                    'is_completed' => $export->isCompleted(),
                    'is_processing' => $export->isProcessing(),
                    'has_failed' => $export->hasFailed(),
                    'error_message' => $export->error_message,
                ];
            });

        return response()->json($exports);
    }

    /**
     * Download an export file
     */
    public function downloadExport(ExportFile $exportFile)
    {
        // Verify user owns this export
        if ($exportFile->user_id !== auth()->id()) {
            abort(403, 'No autorizado');
        }

        // Check if export is completed
        if (!$exportFile->isCompleted()) {
            return redirect()->back()->with('error', 'La exportación aún no está lista.');
        }

        // Check if file exists
        if (!Storage::disk('local')->exists($exportFile->file_path)) {
            return redirect()->back()->with('error', 'El archivo de exportación no se encontró.');
        }

        return Storage::disk('local')->download($exportFile->file_path, $exportFile->filename);
    }

    /**
     * Check export status (for polling)
     */
    public function checkExportStatus(ExportFile $exportFile)
    {
        // Verify user owns this export
        if ($exportFile->user_id !== auth()->id()) {
            abort(403);
        }

        return response()->json([
            'status' => $exportFile->status,
            'is_completed' => $exportFile->isCompleted(),
            'is_processing' => $exportFile->isProcessing(),
            'has_failed' => $exportFile->hasFailed(),
            'total_records' => $exportFile->total_records,
            'file_size' => $exportFile->file_size,
            'error_message' => $exportFile->error_message,
            'completed_at' => $exportFile->completed_at?->format('Y-m-d H:i:s'),
        ]);
    }
}
