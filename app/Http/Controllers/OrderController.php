<?php

namespace App\Http\Controllers;

use App\Exports\ClientOrdersExport;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Models\ZoneRoute;
use App\Models\ZoneWarehouse;
use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Repositories\UserRepository;
use Maatwebsite\Excel\Facades\Excel;

class OrderController extends Controller
{
    /**
     * Visit days offered in Mi Ruta, same set as client registration (DiaRecorrido).
     *
     * @var array<string, int>
     */
    private const MY_ROUTE_DAYS = [
        'LUNES' => 1,
        'MARTES' => 2,
        'MIERCOLES' => 3,
        'JUEVES' => 4,
        'VIERNES' => 5,
    ];

    public function index(Request $request)
    {
        $user = auth()->user();
        $isSeller = $user->isStaffSeller();
        $isSupervisor = $user->hasRole('supervisor');
        $sellerDashToday = Carbon::now($this->sellerReportTimezone())->format('Y-m-d');

        // Only hydrate the active tab. Supervisors land on Mis Zonas; loading every
        // zone's pedidos + dashboard lists at once was timing out Mi Cuenta.
        $availableTabs = ['orders', 'account'];
        if ($isSeller) {
            if ($isSupervisor) {
                $availableTabs[] = 'mis-rutas';
            } else {
                $availableTabs[] = 'mi-ruta';
            }
        } else {
            $availableTabs[] = 'addresses';
        }

        // "Pedidos del día" and "Pedidos recientes" are one list. Old links keep working.
        $requestedTab = (string) $request->input('tab', '');
        if ($requestedTab === 'orders-today') {
            $requestedTab = 'orders';
        }
        $defaultTab = $isSupervisor ? 'mis-rutas' : 'orders';
        $activeTab = in_array($requestedTab, $availableTabs, true) ? $requestedTab : $defaultTab;
        $clientFilter = $this->authorizeClientHistory($request, $user, $isSeller, $activeTab);

        $recentFilters = $this->extractOrderFilters($request);
        if ($activeTab === 'orders') {
            $recentFilters = $this->applyStaffDefaultDateRange($recentFilters, $user, $request);
        }

        $orders = null;
        $myRoute = null;
        $myRoutes = null;

        if ($activeTab === 'orders') {
            $orders = $this->buildOrdersQuery($user, $recentFilters, $request)
                ->orderByDesc('id')
                ->paginate()
                ->withQueryString();
        } elseif ($activeTab === 'mi-ruta' && $isSeller && ! $isSupervisor) {
            $myRoute = $this->buildMyRouteData($user, $request);
        } elseif ($activeTab === 'mis-rutas' && $isSupervisor) {
            $myRoutes = $this->buildMyRoutesData($user, $request);
        }

        $statuses = [
            '' => 'Todos',
            0 => 'Pendiente',
            1 => 'Procesado',
            2 => 'Error',
            3 => 'Error WS',
        ];

        $accountUser = $user->load(['zones', 'city']);

        return view('clients.orders.index', compact(
            'orders',
            'statuses',
            'accountUser',
            'isSeller',
            'isSupervisor',
            'sellerDashToday',
            'recentFilters',
            'myRoute',
            'myRoutes',
            'activeTab',
            'clientFilter'
        ));
    }

    /**
     * Data for the supervisor "Mis Zonas" tab: the zones and routes assigned
     * to the supervisor and, once one is selected, every order placed in that
     * coverage (zone-wide or a locked ruta) within the requested timeframe.
     *
     * @return array{
     *     assignments:\Illuminate\Support\Collection,
     *     selected:\App\Models\SupervisorRoute|null,
     *     routeOptions:\Illuminate\Support\Collection,
     *     selectedRoute:string,
     *     routeLocked:bool,
     *     filters:array,
     *     orders:\Illuminate\Contracts\Pagination\LengthAwarePaginator|null
     * }
     */
    private function buildMyRoutesData(User $user, Request $request): array
    {
        $assignments = $user->supervisorRoutes()->get();
        $today = Carbon::now($this->sellerReportTimezone())->format('Y-m-d');

        $requestedId = (int) $request->input('sr', 0);
        $selected = $requestedId > 0
            ? $assignments->firstWhere('id', $requestedId)
            : $assignments->first();

        $filters = $this->normalizeDailyFilters($this->extractOrderFilters($request, 'sr_'), $today);
        $routeOptions = $selected
            ? $this->routeOptionsForZone((string) $selected->zone)
            : collect();

        $lockedRoute = $selected?->resolvedRoute();
        $selectedRoute = $lockedRoute ?? trim((string) $request->input('sr_ruta', ''));
        if ($lockedRoute === null && $selectedRoute !== '' && ! $routeOptions->contains($selectedRoute)) {
            $selectedRoute = '';
        }

        $orders = null;
        if ($selected) {
            $orders = $this->buildOrdersQuery(
                $user,
                $filters,
                $request,
                fn ($query) => $this->applyZoneScope($query, (string) $selected->zone, $selectedRoute !== '' ? $selectedRoute : null)
            )
                ->orderByDesc('id')
                ->paginate(15, ['*'], 'sr_page')
                ->withQueryString();
        }

        return [
            'assignments' => $assignments,
            'selected' => $selected,
            'routeOptions' => $routeOptions,
            'selectedRoute' => $selectedRoute,
            'routeLocked' => $lockedRoute !== null,
            'filters' => $filters,
            'orders' => $orders,
        ];
    }

    /**
     * Routes available for a logistics zona (catalog + live client zone rows).
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function routeOptionsForZone(string $zone): \Illuminate\Support\Collection
    {
        return ZoneRoute::query()
            ->where('zone', $zone)
            ->whereNotNull('route')
            ->where('route', '!=', '')
            ->pluck('route')
            ->merge(
                Zone::query()
                    ->where('zone', $zone)
                    ->whereNotNull('route')
                    ->where('route', '!=', '')
                    ->pluck('route')
            )
            ->map(fn ($route) => trim((string) $route))
            ->filter()
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * Restrict an orders query to a specific zona (and optionally a ruta),
     * matching the live zone row first and falling back to the immutable
     * zone_snapshot for orders whose zone row was pruned by rutero sync.
     */
    private function applyZoneScope($query, string $zone, ?string $route = null): void
    {
        $query->where(function ($sub) use ($zone, $route) {
            $sub->whereHas('zone', function ($zoneQuery) use ($zone, $route) {
                $zoneQuery->where('zone', $zone);
                if ($route !== null && $route !== '') {
                    $zoneQuery->where('route', $route);
                }
            })
            ->orWhere(function ($snapshot) use ($zone, $route) {
                $snapshot->where('zone_snapshot->zone', $zone);
                if ($route !== null && $route !== '') {
                    $snapshot->where('zone_snapshot->route', $route);
                }
            });
        });
    }

    /**
     * Data for the seller "Mi Ruta" tab: routes available in the seller's zone and,
     * once a route is selected, the clients whose visit day matches the chosen day
     * (defaults to today in Colombia, same weekday set as client registration).
     *
     * @return array{sellerZone:string,zoneOptions:\Illuminate\Support\Collection,coversAllZones:bool,routeOptions:\Illuminate\Support\Collection,selectedRoute:string,searchTerm:string,clients:\Illuminate\Support\Collection|null,todayLabel:string,dayOptions:array<int, string>,selectedDay:string,selectedDayLabel:string,filtersByToday:bool}
     */
    private function buildMyRouteData(User $user, Request $request): array
    {
        $coversAllZones = $user->coversAllZones();
        $zoneOptions = $coversAllZones
            ? Zone::query()
                ->whereNotNull('zone')
                ->where('zone', '!=', '')
                ->distinct()
                ->orderBy('zone')
                ->pluck('zone')
                ->map(fn ($zone) => trim((string) $zone))
                ->filter()
                ->unique()
                ->values()
            : collect();

        $sellerZone = $coversAllZones
            ? trim((string) $request->input('zona', ''))
            : trim((string) $user->zone);

        if ($coversAllZones && ($sellerZone === '' || ! $zoneOptions->contains($sellerZone))) {
            $sellerZone = '';
        }

        $today = Carbon::now($this->sellerReportTimezone());
        $requestedDay = $this->normalizeRouteDay((string) $request->input('dia', ''));
        $todayKey = array_search($today->dayOfWeek, self::MY_ROUTE_DAYS, true);
        $selectedDay = $requestedDay ?? ($todayKey !== false ? $todayKey : '');
        $filterDow = $selectedDay !== '' ? self::MY_ROUTE_DAYS[$selectedDay] : $today->dayOfWeek;
        $selectedDayLabel = $selectedDay !== ''
            ? ucfirst(strtolower($selectedDay))
            : $today->locale('es')->isoFormat('dddd');

        $routeOptions = $sellerZone === ''
            ? collect()
            : Zone::query()
                ->where('zone', $sellerZone)
                ->whereNotNull('route')
                ->where('route', '!=', '')
                ->distinct()
                ->orderBy('route')
                ->pluck('route');

        $selectedRoute = trim((string) $request->input('ruta', ''));
        if ($selectedRoute === '' || !$routeOptions->contains($selectedRoute)) {
            $selectedRoute = '';
        }

        $searchTerm = trim((string) $request->input('ruta_q', ''));

        $clients = null;
        if ($selectedRoute !== '') {
            $clients = Zone::query()
                ->with([
                    'user:id,name,document,business_name,phone,mobile_phone,whatsapp,email,order_sequence,city_id',
                    'user.city:id,name',
                ])
                ->where('zone', $sellerZone)
                ->where('route', $selectedRoute)
                ->get()
                ->filter(fn (Zone $zone) => $zone->user !== null
                    && Zone::carbonDayOfWeekFromDay($zone->day) === $filterDow)
                ->sortBy(function (Zone $zone) {
                    // Visit order (aOrden) first when available, then name.
                    $sequence = (int) ($zone->user->order_sequence ?? 0);
                    $sequenceKey = $sequence > 0 ? str_pad((string) $sequence, 10, '0', STR_PAD_LEFT) : '9999999999';

                    return $sequenceKey . '|' . mb_strtolower((string) $zone->user->name, 'UTF-8');
                })
                ->values();

            if ($searchTerm !== '') {
                $needle = mb_strtolower($searchTerm, 'UTF-8');
                $clients = $clients
                    ->filter(function (Zone $zone) use ($needle) {
                        $client = $zone->user;

                        return str_contains(mb_strtolower((string) $client->name, 'UTF-8'), $needle)
                            || str_contains(mb_strtolower((string) $client->business_name, 'UTF-8'), $needle)
                            || str_contains(mb_strtolower((string) $client->document, 'UTF-8'), $needle);
                    })
                    ->values();
            }
        }

        return [
            'sellerZone' => $sellerZone,
            'zoneOptions' => $zoneOptions,
            'coversAllZones' => $coversAllZones,
            'routeOptions' => $routeOptions,
            'selectedRoute' => $selectedRoute,
            'searchTerm' => $searchTerm,
            'clients' => $clients,
            'todayLabel' => $today->locale('es')->isoFormat('dddd D [de] MMMM'),
            'dayOptions' => array_keys(self::MY_ROUTE_DAYS),
            'selectedDay' => $selectedDay,
            'selectedDayLabel' => $selectedDayLabel,
            'filtersByToday' => $filterDow === $today->dayOfWeek,
        ];
    }

    private function normalizeRouteDay(string $day): ?string
    {
        $normalized = strtr(mb_strtoupper(trim($day), 'UTF-8'), [
            'Á' => 'A',
            'É' => 'E',
            'Í' => 'I',
            'Ó' => 'O',
            'Ú' => 'U',
        ]);

        return array_key_exists($normalized, self::MY_ROUTE_DAYS) ? $normalized : null;
    }

    public function export(Request $request)
    {
        $user = auth()->user();
        $isSeller = $user->isStaffSeller();
        $tab = (string) $request->input('tab', 'orders');
        $isTodayTab = $tab === 'orders-today' && $isSeller;
        $isMisRutasTab = $tab === 'mis-rutas' && $user->hasRole('supervisor');
        $today = Carbon::now($this->sellerReportTimezone())->format('Y-m-d');

        $scope = null;
        $filePrefix = 'pedidos-recientes';

        if ($isMisRutasTab) {
            $assignment = $user->supervisorRoutes()->find((int) $request->input('sr', 0));
            abort_unless($assignment, 404);

            $filters = $this->normalizeDailyFilters($this->extractOrderFilters($request, 'sr_'), $today);
            $lockedRoute = $assignment->resolvedRoute();
            $routeOptions = $this->routeOptionsForZone((string) $assignment->zone);
            $selectedRoute = $lockedRoute ?? trim((string) $request->input('sr_ruta', ''));
            if ($lockedRoute === null && $selectedRoute !== '' && ! $routeOptions->contains($selectedRoute)) {
                $selectedRoute = '';
            }

            $scope = fn ($query) => $this->applyZoneScope(
                $query,
                (string) $assignment->zone,
                $selectedRoute !== '' ? $selectedRoute : null
            );
            $filePrefix = $selectedRoute !== ''
                ? 'pedidos-zona-'.$assignment->zone.'-ruta-'.$selectedRoute
                : 'pedidos-zona-'.$assignment->zone;
        } elseif ($isTodayTab) {
            $filters = $this->normalizeDailyFilters($this->extractOrderFilters($request, 'today_'), $today);
            $filePrefix = 'pedidos-del-dia';
        } else {
            $filters = $this->applyStaffDefaultDateRange($this->extractOrderFilters($request), $user, $request);
            $this->authorizeClientHistory($request, $user, $isSeller, 'orders');
            $filePrefix = 'pedidos';
        }

        $orders = $this->buildOrdersExportQuery($user, $filters, $request, $scope)
            ->orderByDesc('id')
            ->withCount('products')
            ->withSum('products', 'quantity');

        $fileName = $filePrefix . '-' . now()->format('Ymd-His') . '.xlsx';

        return Excel::download(new ClientOrdersExport($orders), $fileName);
    }

    /**
     * Visibility scope for the Mi Cuenta order lists: a user always sees their own
     * orders and the ones they created as seller. Sellers/supervisors additionally see
     * every order delivered in their assigned zonas (any ruta) or specific rutas, so
     * autonomous client orders show up next to RUTA ones. Zone matching prefers the
     * live zone row and falls back to the immutable zone_snapshot for orders whose
     * zone row was pruned by rutero sync.
     */
    private function applyOrderVisibilityScope($query, User $user): void
    {
        if ($user->coversAllZones()) {
            return;
        }

        $coverages = $user->isStaffSeller() ? $user->supervisedCoverages() : [];

        $query->where(function ($sub) use ($user, $coverages) {
            $sub->whereBelongsTo($user)
                ->orWhere('seller_id', $user->id);

            if ($coverages !== []) {
                $sub->orWhere(function ($coverageQuery) use ($coverages) {
                    $this->applyCoverageScope($coverageQuery, $coverages);
                });
            }
        });
    }

    /**
     * @param  array<int, array{zone: string, route: ?string}>  $coverages
     */
    private function applyCoverageScope($query, array $coverages): void
    {
        $zoneWide = [];
        $routeSpecific = [];

        foreach ($coverages as $coverage) {
            if ($coverage['route'] === null || $coverage['route'] === '') {
                $zoneWide[] = $coverage['zone'];
            } else {
                $routeSpecific[] = $coverage;
            }
        }

        $zoneWide = array_values(array_unique($zoneWide));
        $started = false;

        if ($zoneWide !== []) {
            // Batch zone-wide coverage — same shape as the pre-route supervisor query.
            $query->where(function ($zoneQuery) use ($zoneWide) {
                $zoneQuery->whereHas('zone', function ($inner) use ($zoneWide) {
                    $inner->whereIn('zone', $zoneWide);
                })->orWhereIn('zone_snapshot->zone', $zoneWide);
            });
            $started = true;
        }

        foreach ($routeSpecific as $coverage) {
            $method = $started ? 'orWhere' : 'where';
            $started = true;
            $query->{$method}(function ($inner) use ($coverage) {
                $this->applyZoneScope($inner, $coverage['zone'], $coverage['route']);
            });
        }
    }

    /**
     * Whether a seller/supervisor may act on an order because it was delivered
     * in one of their assigned zonas or rutas.
     */
    private function orderInSellerZone(Order $order, User $user): bool
    {
        if (!$user->isStaffSeller()) {
            return false;
        }

        if ($user->coversAllZones()) {
            return true;
        }

        $coverages = $user->supervisedCoverages();
        if ($coverages === []) {
            return false;
        }

        $orderZone = trim((string) ($order->zone?->zone ?? ''));
        $orderRoute = trim((string) ($order->zone?->route ?? ''));
        if ($orderZone === '') {
            $orderZone = trim((string) ($order->zone_snapshot['zone'] ?? ''));
            $orderRoute = trim((string) ($order->zone_snapshot['route'] ?? $orderRoute));
        }

        if ($orderZone === '') {
            return false;
        }

        foreach ($coverages as $coverage) {
            if ($coverage['zone'] !== $orderZone) {
                continue;
            }

            if ($coverage['route'] === null || $coverage['route'] === $orderRoute) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{q:string,order_id:string,from_date:string,to_date:string,status_id:string}  $filters
     * @param  callable|null  $scope  Custom base scope; defaults to the user's visibility scope.
     */
    private function buildOrdersQuery(User $user, array $filters, Request $request, ?callable $scope = null)
    {
        return Order::query()
            ->with(['user', 'products.product.images', 'products.product.tax'])
            ->withCount('products')
            ->withSum('products', 'quantity')
            ->tap(fn ($query) => $scope ? $scope($query) : $this->applyOrderVisibilityScope($query, $user))
            ->whereNot('total', '0')
            ->when($filters['q'] !== '', function ($query) use ($filters) {
                $query->whereHas('user', function ($sub) use ($filters) {
                    $sub->where('name', 'ilike', '%' . $filters['q'] . '%');
                });
            })
            ->when($filters['order_id'] !== '', function ($query) use ($filters) {
                $query->whereRaw('CAST(id AS TEXT) ILIKE ?', ['%' . $filters['order_id'] . '%']);
            })
            ->when($filters['from_date'] !== '' && $filters['to_date'] !== '', function ($query) use ($filters, $request) {
                $bounds = $this->utcBoundsFromOrderFilterDates($filters['from_date'], $filters['to_date']);
                if ($bounds) {
                    $query->whereBetween('created_at', [$bounds[0], $bounds[1]]);
                } else {
                    \Log::warning('clients.orders.index: date filter ignored (invalid or unparsable Y-m-d)', [
                        'from_date' => $filters['from_date'],
                        'to_date' => $filters['to_date'],
                        'user_id' => $request->user()?->id,
                    ]);
                }
            })
            ->when($filters['status_id'] !== '', function ($query) use ($filters) {
                $query->where('status_id', (int) $filters['status_id']);
            })
            ->when($user->isStaffSeller() && ($filters['client_id'] ?? '') !== '', function ($query) use ($filters) {
                $query->where('user_id', (int) $filters['client_id']);
            });
    }

    /**
     * Lightweight export query to avoid loading heavy relations in memory.
     *
     * @param  array{q:string,order_id:string,from_date:string,to_date:string,status_id:string}  $filters
     * @param  callable|null  $scope  Custom base scope; defaults to the user's visibility scope.
     */
    private function buildOrdersExportQuery(User $user, array $filters, Request $request, ?callable $scope = null)
    {
        return Order::query()
            ->with(['user:id,name', 'products.product.tax'])
            ->tap(fn ($query) => $scope ? $scope($query) : $this->applyOrderVisibilityScope($query, $user))
            ->whereNot('total', '0')
            ->when($filters['q'] !== '', function ($query) use ($filters) {
                $query->whereHas('user', function ($sub) use ($filters) {
                    $sub->where('name', 'ilike', '%' . $filters['q'] . '%');
                });
            })
            ->when($filters['order_id'] !== '', function ($query) use ($filters) {
                $query->whereRaw('CAST(id AS TEXT) ILIKE ?', ['%' . $filters['order_id'] . '%']);
            })
            ->when($filters['from_date'] !== '' && $filters['to_date'] !== '', function ($query) use ($filters, $request) {
                $bounds = $this->utcBoundsFromOrderFilterDates($filters['from_date'], $filters['to_date']);
                if ($bounds) {
                    $query->whereBetween('created_at', [$bounds[0], $bounds[1]]);
                } else {
                    \Log::warning('clients.orders.export: date filter ignored (invalid or unparsable Y-m-d)', [
                        'from_date' => $filters['from_date'],
                        'to_date' => $filters['to_date'],
                        'user_id' => $request->user()?->id,
                    ]);
                }
            })
            ->when($filters['status_id'] !== '', function ($query) use ($filters) {
                $query->where('status_id', (int) $filters['status_id']);
            })
            ->when($user->isStaffSeller() && ($filters['client_id'] ?? '') !== '', function ($query) use ($filters) {
                $query->where('user_id', (int) $filters['client_id']);
            });
    }

    /**
     * Seller view of one client's past orders. Other tabs ignore the parameter.
     */
    private function authorizeClientHistory(Request $request, User $user, bool $isSeller, string $tab): ?User
    {
        if (! $isSeller || $tab !== 'orders' || ! $request->filled('client_id')) {
            return null;
        }

        $client = User::query()->find((int) $request->input('client_id'));
        abort_unless($client && $user->canServeClient($client), 403);

        return $client;
    }

    /**
     * @return array{q:string,order_id:string,from_date:string,to_date:string,status_id:string,client_id:string}
     */
    private function extractOrderFilters(Request $request, string $prefix = ''): array
    {
        return [
            'q' => trim((string) $request->input($prefix . 'q', '')),
            'order_id' => trim((string) $request->input($prefix . 'order_id', '')),
            'from_date' => trim((string) $request->input($prefix . 'from_date', '')),
            'to_date' => trim((string) $request->input($prefix . 'to_date', '')),
            'status_id' => trim((string) $request->input($prefix . 'status_id', '')),
            'client_id' => trim((string) $request->input($prefix . 'client_id', '')),
        ];
    }

    /**
     * Staff land on today's orders. "Todos" (all=1) and a client history link
     * leave the range open so pedidos anteriores stay visible.
     *
     * @param  array{q:string,order_id:string,from_date:string,to_date:string,status_id:string,client_id?:string}  $filters
     * @return array{q:string,order_id:string,from_date:string,to_date:string,status_id:string,client_id?:string}
     */
    private function applyStaffDefaultDateRange(array $filters, User $user, Request $request): array
    {
        if (! $user->isStaffSeller() || $request->boolean('all') || ($filters['client_id'] ?? '') !== '') {
            return $filters;
        }

        if ($filters['from_date'] === '' && $filters['to_date'] === '') {
            $today = Carbon::now($this->sellerReportTimezone())->format('Y-m-d');
            $filters['from_date'] = $today;
            $filters['to_date'] = $today;
        }

        return $filters;
    }

    /**
     * @param  array{q:string,order_id:string,from_date:string,to_date:string,status_id:string}  $filters
     * @return array{q:string,order_id:string,from_date:string,to_date:string,status_id:string}
     */
    private function normalizeDailyFilters(array $filters, string $today): array
    {
        if ($filters['from_date'] === '' && $filters['to_date'] === '') {
            $filters['from_date'] = $today;
            $filters['to_date'] = $today;
            return $filters;
        }

        if ($filters['from_date'] === '' && $filters['to_date'] !== '') {
            $filters['from_date'] = $filters['to_date'];
        }

        if ($filters['to_date'] === '' && $filters['from_date'] !== '') {
            $filters['to_date'] = $filters['from_date'];
        }

        return $filters;
    }

    /**
     * API endpoint: seller mini-dashboard data (JSON).
     * Accepts optional ?from_date & ?to_date (defaults to today).
     */
    public function sellerDashboard(Request $request)
    {
        $user = auth()->user();

        if (!$user || !$user->isStaffSeller()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        [$fromUtc, $toUtc, $canonicalFrom, $canonicalTo] = $this->resolveSellerDashboardUtcRange($request);

        // ── Row 1: aggregate KPIs ──────────────────────────────
        $ordersQuery = Order::where('seller_id', $user->id)
            ->whereNot('total', '0')
            ->whereBetween('created_at', [$fromUtc, $toUtc]);

        // Name match (case/accent-insensitive). Settings category IDs are not used here:
        // sellerDashboard already resolves buckets by catalog names, not seller_dashboard_categories.
        $tronexBrandIds = $this->catalogIdsMatchingNames(Brand::class, ['Tronex']);
        $encendedoresBrandIds = $this->catalogIdsMatchingNames(Brand::class, ['Swisslite', 'Swiss Lite', 'Clipper']);
        $bombillosBrandIds = $this->catalogIdsMatchingNames(Brand::class, ['Santa Blanca']);
        $otrosBrandIds = $this->catalogIdsMatchingNames(Brand::class, ['GP', 'GE', 'General Electric', 'Rocket']);

        $tercerosNames = [
            'Eterna', 'Prebel', 'Yass', 'Fegi', 'Produsa', 'Dromatic', 'Sense', 'Knight', 'Ingreo', 'MCM',
        ];
        $tercerosBrandIds = $this->catalogIdsMatchingNames(Brand::class, $tercerosNames);
        $tercerosVendorIds = $this->catalogIdsMatchingNames(Vendor::class, $tercerosNames);
        if ($tercerosVendorIds !== []) {
            $tercerosBrandIds = array_values(array_unique(array_merge(
                $tercerosBrandIds,
                Brand::query()->whereIn('vendor_id', $tercerosVendorIds)->pluck('id')->map(fn ($id) => (int) $id)->all()
            )));
        }

        // Exclusive brand ownership so a line cannot land in two brand buckets.
        $claimedBrandIds = array_values(array_unique(array_merge(
            $tronexBrandIds,
            $encendedoresBrandIds,
            $bombillosBrandIds,
            $otrosBrandIds
        )));
        $tercerosBrandIds = array_values(array_diff($tercerosBrandIds, $claimedBrandIds));

        // Alcalina / Alkalina and Manganeso category trees (plus descendants).
        $alcalinaIds = $this->categoryIdsMatchingTokens(['alcalina', 'alkalina']);
        $manganesoIds = $this->categoryIdsMatchingTokens(['manganeso']);

        $bucketSets = [
            'tronex' => array_fill_keys($tronexBrandIds, true),
            'encendedores' => array_fill_keys($encendedoresBrandIds, true),
            'bombillos' => array_fill_keys($bombillosBrandIds, true),
            'terceros' => array_fill_keys($tercerosBrandIds, true),
            'alcalina' => array_fill_keys($alcalinaIds, true),
            'manganeso' => array_fill_keys($manganesoIds, true),
        ];

        $bucketTotals = [
            'Alkalina' => ['total' => 0.0, 'quantity' => 0.0],
            'Manganeso' => ['total' => 0.0, 'quantity' => 0.0],
            'Encendedores' => ['total' => 0.0, 'quantity' => 0.0],
            'Bombillos' => ['total' => 0.0, 'quantity' => 0.0],
            'TRONEX Otros' => ['total' => 0.0, 'quantity' => 0.0],
            'Otros' => ['total' => 0.0, 'quantity' => 0.0],
            'TERCEROS' => ['total' => 0.0, 'quantity' => 0.0],
        ];

        // One pass, same tax-inclusive line total as the order. Every peso lands in
        // one bucket, so the cards add up to Ventas totales (prices include IVA).
        $totalPedidos = 0;
        $ventasTotales = 0.0;

        (clone $ordersQuery)
            ->with(['products.product.tax', 'products.product.categories'])
            ->chunkById(200, function ($orders) use (&$totalPedidos, &$ventasTotales, &$bucketTotals, $bucketSets) {
                foreach ($orders as $order) {
                    $totalPedidos++;
                    $orderTotal = $order->totalWithTax();
                    $ventasTotales += $orderTotal;

                    $lines = $order->products->values();
                    if ($lines->isEmpty()) {
                        $bucketTotals['Otros']['total'] += $orderTotal;

                        continue;
                    }

                    $running = 0.0;
                    $last = $lines->count() - 1;
                    foreach ($lines as $index => $line) {
                        if ($index === $last) {
                            $amount = round($orderTotal - $running, 2);
                        } else {
                            $lineAmount = $order->lineTotalWithTax($line) ?? 0.0;
                            $amount = round($lineAmount, 2);
                            $running = round($running + $amount, 2);
                        }

                        $label = $this->sellerDashboardBucketLabel($line->product, $bucketSets);
                        $bucketTotals[$label]['total'] += $amount;
                        $bucketTotals[$label]['quantity'] += (float) $line->quantity;
                    }
                }
            });

        $ventasTotales = round($ventasTotales, 2);
        $ticketPromedio = $totalPedidos > 0 ? round($ventasTotales / $totalPedidos, 2) : 0;

        $buckets = [];
        foreach ($bucketTotals as $label => $bucket) {
            $buckets[] = [
                'label' => $label,
                'total' => round($bucket['total'], 2),
                'quantity' => (int) $bucket['quantity'],
            ];
        }

        return response()->json([
            'total_pedidos'    => $totalPedidos,
            'ventas_totales'   => round($ventasTotales, 2),
            'ticket_promedio'  => $ticketPromedio,
            'sales_buckets'    => $buckets,
            'from_date' => $canonicalFrom,
            'to_date'   => $canonicalTo,
        ]);
    }

    /**
     * Calendar-day range in seller timezone, as UTC bounds for DB timestamps.
     *
     * @return array{0: \Carbon\Carbon, 1: \Carbon\Carbon, 2: string, 3: string}
     */
    private function resolveSellerDashboardUtcRange(Request $request): array
    {
        $tz = $this->sellerReportTimezone();

        if (!$request->filled('from_date') || !$request->filled('to_date')) {
            $local = Carbon::now($tz);
            $fromUtc = $local->copy()->startOfDay()->utc();
            $toUtc = $local->copy()->endOfDay()->utc();
            $d = $local->format('Y-m-d');

            return [$fromUtc, $toUtc, $d, $d];
        }

        $fromStr = (string) $request->from_date;
        $toStr = (string) $request->to_date;
        if (strcmp($fromStr, $toStr) > 0) {
            [$fromStr, $toStr] = [$toStr, $fromStr];
        }

        try {
            $fromUtc = Carbon::createFromFormat('Y-m-d', $fromStr, $tz)->startOfDay()->utc();
            $toUtc = Carbon::createFromFormat('Y-m-d', $toStr, $tz)->endOfDay()->utc();
        } catch (\Throwable) {
            $local = Carbon::now($tz);
            $fromUtc = $local->copy()->startOfDay()->utc();
            $toUtc = $local->copy()->endOfDay()->utc();
            $d = $local->format('Y-m-d');

            return [$fromUtc, $toUtc, $d, $d];
        }

        return [$fromUtc, $toUtc, $fromStr, $toStr];
    }

    /**
     * @return array{0: \Carbon\Carbon, 1: \Carbon\Carbon}|null
     */
    private function utcBoundsFromOrderFilterDates(string $fromDate, string $toDate): ?array
    {
        $tz = $this->sellerReportTimezone();
        if (strcmp($fromDate, $toDate) > 0) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        try {
            $fromUtc = Carbon::createFromFormat('Y-m-d', $fromDate, $tz)->startOfDay()->utc();
            $toUtc = Carbon::createFromFormat('Y-m-d', $toDate, $tz)->endOfDay()->utc();

            return [$fromUtc, $toUtc];
        } catch (\Throwable) {
            return null;
        }
    }

    private function sellerReportTimezone(): string
    {
        return (string) config('app.seller_dashboard_timezone', 'America/Bogota');
    }

    /**
     * Include every descendant category id so pivot rows on child categories match.
     *
     * @param  array<int>  $rootIds
     * @return array<int>
     */
    private function categoryIdsWithDescendants(array $rootIds): array
    {
        $ids = collect($rootIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $frontier = $ids->all();
        while ($frontier !== []) {
            $children = Category::query()
                ->whereIn('parent_id', $frontier)
                ->pluck('id')
                ->all();
            $frontier = [];
            foreach ($children as $cid) {
                if (!$ids->contains($cid)) {
                    $ids->push($cid);
                    $frontier[] = $cid;
                }
            }
        }

        return $ids->unique()->values()->all();
    }

    /**
     * One bucket per line. Tronex categories win, then brand buckets, then Otros.
     *
     * @param  array{
     *     tronex: array<int, true>,
     *     encendedores: array<int, true>,
     *     bombillos: array<int, true>,
     *     terceros: array<int, true>,
     *     alcalina: array<int, true>,
     *     manganeso: array<int, true>
     * }  $sets
     */
    private function sellerDashboardBucketLabel(?Product $product, array $sets): string
    {
        $brandId = (int) ($product?->brand_id ?? 0);
        $categoryIds = [];
        if ($product) {
            foreach ($product->categories as $category) {
                $categoryIds[(int) $category->id] = true;
            }
        }

        $inCategories = function (array $wanted) use ($categoryIds): bool {
            foreach ($wanted as $id => $_) {
                if (isset($categoryIds[(int) $id])) {
                    return true;
                }
            }

            return false;
        };

        if ($brandId !== 0 && isset($sets['tronex'][$brandId])) {
            if ($sets['alcalina'] !== [] && $inCategories($sets['alcalina'])) {
                return 'Alkalina';
            }
            if ($sets['manganeso'] !== [] && $inCategories($sets['manganeso']) && ($sets['alcalina'] === [] || ! $inCategories($sets['alcalina']))) {
                return 'Manganeso';
            }

            return 'TRONEX Otros';
        }

        if ($brandId !== 0 && isset($sets['encendedores'][$brandId])) {
            return 'Encendedores';
        }

        if ($brandId !== 0 && isset($sets['bombillos'][$brandId])) {
            return 'Bombillos';
        }

        if ($brandId !== 0 && isset($sets['terceros'][$brandId])) {
            return 'TERCEROS';
        }

        return 'Otros';
    }

    /**
     * Category IDs whose name contains any token, plus descendants.
     *
     * @param  array<int, string>  $tokens
     * @return array<int>
     */
    private function categoryIdsMatchingTokens(array $tokens): array
    {
        $needles = $this->normalizedCatalogNeedles($tokens);
        if ($needles === []) {
            return [];
        }

        $ids = Category::query()->get(['id', 'name'])
            ->filter(function ($category) use ($needles) {
                $normalized = $this->normalizeCatalogName($category->name);
                foreach ($needles as $needle) {
                    if ($needle !== '' && str_contains($normalized, $needle)) {
                        return true;
                    }
                }

                return false;
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $this->categoryIdsWithDescendants($ids);
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     * @param  array<int, string>  $names
     * @return array<int>
     */
    private function catalogIdsMatchingNames(string $model, array $names): array
    {
        $needles = $this->normalizedCatalogNeedles($names);
        if ($needles === []) {
            return [];
        }

        return $model::query()->get(['id', 'name'])
            ->filter(fn ($row) => $this->catalogNameMatchesAny($this->normalizeCatalogName($row->name), $needles))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    private function normalizedCatalogNeedles(array $names): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($name) => $this->normalizeCatalogName((string) $name),
            $names
        ))));
    }

    /**
     * @param  array<int, string>  $needles
     */
    private function catalogNameMatchesAny(string $normalizedHaystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($this->catalogNameMatches($normalizedHaystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function catalogNameMatches(string $haystack, string $needle): bool
    {
        if ($needle === '' || $haystack === '') {
            return false;
        }

        if ($haystack === $needle) {
            return true;
        }

        $haystackCompact = preg_replace('/[\s.\-]+/', '', $haystack) ?? $haystack;
        $needleCompact = preg_replace('/[\s.\-]+/', '', $needle) ?? $needle;

        if ($haystackCompact === $needleCompact) {
            return true;
        }

        // Short codes (GP, GE, MCM) stay exact so "GE" does not swallow "General Electric".
        if (mb_strlen($needleCompact) <= 3) {
            return false;
        }

        return str_starts_with($haystack, $needle.' ')
            || str_starts_with($haystack, $needle.'-')
            || str_starts_with($haystack, $needle.'.');
    }

    private function normalizeCatalogName(?string $name): string
    {
        $normalized = mb_strtolower(trim((string) $name), 'UTF-8');

        return strtr($normalized, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n', 'ç' => 'c',
        ]);
    }

    public function show($id)
    {
        $user = auth()->user();

        $order = Order::query()
            ->with('user')
            ->withCount('products')
            ->tap(fn ($query) => $this->applyOrderVisibilityScope($query, $user))
            ->where('id', $id)
            ->first();

        if (!$order) {
            $order = Order::query()
                ->with('user')
                ->withCount('products')
                ->where('seller_id', $user->id)
                ->orderByDesc('id')
                ->first();
        }

        if (!$order) {
            return redirect()->route('clients.orders.index');
        }

        $order->load([
            'user.city',
            'zone',
            'bonifications' => ['product', 'bonification'],
            'products' => ['product' => ['variation', 'bonifications.product', 'tax']],
        ]);
        $context = compact('order');

        return view('clients.orders.show', $context);
    }

    public function reorder(Request $request, Order $order)
    {
        $user = auth()->user();
        if (!($order->user_id === $user->id
            || $order->seller_id === $user->id
            || $this->orderInSellerZone($order, $user))) {
            abort(403);
        }

        $order->load(['products', 'user.zones']);
        $cart = session()->get('cart', []);

        foreach ($order->products as $orderProduct) {
            $product = $orderProduct->product; // already has relation in show; for safety fetch via relation
            if (!$product || !$product->active) {
                continue;
            }

            $variationId = $orderProduct->variation_item_id;
            $quantity = (int) $orderProduct->quantity;

            $foundIndex = null;
            foreach ($cart as $index => $line) {
                if ((int)$line['product_id'] === (int)$product->id && (int)($line['variation_id'] ?? 0) === (int)($variationId ?? 0)) {
                    $foundIndex = $index;
                    break;
                }
            }

            if ($foundIndex === null) {
                $cart[] = [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'variation_id' => $variationId,
                ];
            } else {
                $cart[$foundIndex]['quantity'] = $cart[$foundIndex]['quantity'] + $quantity;
            }
        }

        // Persist cart
        session()->put('cart', $cart);

        // Preserve client and zone from the original order for confirmation step
        // If current user is a seller, set the acting client for the cart
        if ($user->isStaffSeller()) {
            session()->put('user_id', $order->user_id);

            // Ensure client zones are available (run SOAP-backed sync if necessary)
            $client = $order->user;
            $client->loadMissing('zones');
            $needsZoneSync = $client->zones->count() === 0;

            // Also sync if original zone has no mapped bodega
            $selectedZoneId = $order->zone_id ?: session()->get('zone_id');
            $selectedZone = $selectedZoneId ? Zone::find($selectedZoneId) : null;
            $hasMappedBodega = $selectedZone && $selectedZone->code && ZoneWarehouse::where('zone_code', $selectedZone->code)->exists();
            if ($needsZoneSync || !$hasMappedBodega) {
                try {
                    $data = UserRepository::getCustomRuteroId($client->document);
                    if ($data && isset($data['routes'])) {
                        // Identity-aware reconcile (no index-based row repurposing). Keep the
                        // reorder path's historical behavior of never deleting existing rows.
                        UserRepository::applyRoutesToZones($client, $data['routes'], pruneMissing: false);
                        $client->refresh();
                    }
                } catch (\Throwable $th) {
                    // If sync fails, proceed with whatever data exists
                }

                // Re-evaluate selected zone; if invalid, pick first zone with mapped bodega
                $selectedZone = $selectedZoneId ? Zone::find($selectedZoneId) : null;
                $hasMappedBodega = $selectedZone && $selectedZone->code && ZoneWarehouse::where('zone_code', $selectedZone->code)->exists();
                if (!$hasMappedBodega) {
                    $zoneIdWithBodega = null;
                    foreach ($client->zones as $z) {
                        if ($z->code && ZoneWarehouse::where('zone_code', $z->code)->exists()) {
                            $zoneIdWithBodega = $z->id;
                            break;
                        }
                    }
                    if ($zoneIdWithBodega) {
                        session()->put('zone_id', $zoneIdWithBodega);
                    }
                }
            }
        } else {
            // Non-sellers: ensure zone_id persists from the original order if present
            if (!empty($order->zone_id)) {
                session()->put('zone_id', (int) $order->zone_id);
            }
        }

        // Go to order confirmation screen (cart)
        return redirect()->route('cart')->with('success', 'Productos de la orden agregados al carrito.');
    }
}
