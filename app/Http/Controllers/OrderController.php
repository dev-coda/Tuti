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
        $isAdmin = $user->hasRole('admin');
        $showSellerReport = $isSeller || $isAdmin;
        $availableTabs = ['orders', 'account'];
        if ($isSeller) {
            $availableTabs[] = 'mi-ruta';
            if ($isSupervisor) {
                $availableTabs[] = 'mis-rutas';
            }
        } elseif ($isAdmin) {
            $availableTabs[] = 'mi-ruta';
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
        } elseif ($activeTab === 'mi-ruta' && ($isSeller || $isAdmin)) {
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
            'isAdmin',
            'isSupervisor',
            'showSellerReport',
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
     * once a route is selected, the clients on that route.
     * With no day chosen, the list is the delivery weekday sellers work
     * (a Friday visit lists Monday). Passing dia lists that weekday instead.
     *
     * @return array{sellerZone:string,zoneOptions:\Illuminate\Support\Collection,coversAllZones:bool,routeOptions:\Illuminate\Support\Collection,selectedRoute:string,searchTerm:string,clients:\Illuminate\Support\Collection|null,todayLabel:string,deliveryLabel:?string,dayOptions:array<int, string>,selectedDay:string,selectedDayLabel:string,filtersByToday:bool}
     */
    private function buildMyRouteData(User $user, Request $request): array
    {
        $coversAllZones = $user->canBrowseAllZones();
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
        if (! $coversAllZones && $sellerZone === '' && $user->hasRole('supervisor')) {
            $sellerZone = (string) ($user->supervisedCoverages()[0]['zone'] ?? '');
        }
        if ($coversAllZones && ($sellerZone === '' || ! $zoneOptions->contains($sellerZone))) {
            $sellerZone = '';
        }

        $today = Carbon::now($this->sellerReportTimezone());
        $requestedDay = $this->normalizeRouteDay((string) $request->input('dia', ''));
        $deliveryDow = Zone::deliveryDayOfWeekForVisitOn($today);
        if ($requestedDay !== null) {
            $filterDow = self::MY_ROUTE_DAYS[$requestedDay];
            $selectedDay = $requestedDay;
            $filtersByToday = false;
        } else {
            $filterDow = $deliveryDow;
            // Keep selectedDay empty so the UI shows "Hoy" instead of overlapping
            // the weekday label with the route controls.
            $selectedDay = '';
            $filtersByToday = true;
        }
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
            'deliveryLabel' => Zone::weekdayLabelFromDay((string) Zone::deliveryDayOfWeekForVisitOn($today)),
            'dayOptions' => array_keys(self::MY_ROUTE_DAYS),
            'selectedDay' => $selectedDay,
            'selectedDayLabel' => $selectedDayLabel,
            'filtersByToday' => $filtersByToday,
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
        // Admins and all-zones supernumerarios see every order (read scope).
        if ($user->hasRole('admin') || $user->coversAllZones()) {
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
        if (! $user->isStaffSeller()) {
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
            ->when(($user->isStaffSeller() || $user->hasRole('admin')) && ($filters['client_id'] ?? '') !== '', function ($query) use ($filters) {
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
            ->when(($user->isStaffSeller() || $user->hasRole('admin')) && ($filters['client_id'] ?? '') !== '', function ($query) use ($filters) {
                $query->where('user_id', (int) $filters['client_id']);
            });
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

    private function authorizeClientHistory(Request $request, User $user, bool $isSeller, string $tab): ?User
    {
        if ((! $isSeller && ! $user->hasRole('admin')) || $tab !== 'orders' || ! $request->filled('client_id')) {
            return null;
        }

        $client = User::query()->find((int) $request->input('client_id'));
        abort_unless($client && $user->canServeClient($client), 403);

        return $client;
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
        $isAdmin = $user && $user->hasRole('admin');

        if (! $user || (! $user->isStaffSeller() && ! $isAdmin)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        [$fromUtc, $toUtc, $canonicalFrom, $canonicalTo] = $this->resolveSellerDashboardUtcRange($request);

        // Admins see every seller. Staff stay scoped to the orders they placed.
        $ordersQuery = Order::query()
            ->whereNot('total', '0')
            ->whereBetween('created_at', [$fromUtc, $toUtc]);
        if (! $isAdmin) {
            $ordersQuery->where('seller_id', $user->id);
        }

        $catalog = $this->sellerDashboardCatalog();
        $totals = [
            'Alcalina' => ['total' => 0.0, 'quantity' => 0],
            'Manganeso' => ['total' => 0.0, 'quantity' => 0],
            'Encendedores' => ['total' => 0.0, 'quantity' => 0],
            'Bombillos' => ['total' => 0.0, 'quantity' => 0],
            'Tronex' => ['total' => 0.0, 'quantity' => 0],
            'Otros' => ['total' => 0.0, 'quantity' => 0],
            'Terceros' => ['total' => 0.0, 'quantity' => 0],
        ];

        $totalPedidos = 0;
        $ventasTotales = 0.0;

        // One pass: paid lines only, each rounded con IVA, so KPIs and buckets
        // share the same cents (no phantom residual dumped into Otros).
        (clone $ordersQuery)
            ->with(['products.product.tax', 'products.product.categories', 'products.product.brand'])
            ->orderBy('id')
            ->chunkById(200, function ($orders) use (&$totalPedidos, &$ventasTotales, &$totals, $catalog) {
                foreach ($orders as $order) {
                    $totalPedidos++;

                    $paidLines = $order->products->filter(
                        static fn ($line) => ! (bool) ($line->is_bonification ?? false)
                    );

                    if ($paidLines->isEmpty()) {
                        // Legacy / gift-only rows: keep the order in ventas under Otros.
                        $orderTotal = $order->totalWithTax();
                        $ventasTotales += $orderTotal;
                        $totals['Otros']['total'] += $orderTotal;

                        continue;
                    }

                    foreach ($paidLines as $line) {
                        $lineTotal = $order->lineMerchandiseWithTax($line);
                        $label = $this->sellerDashboardBucketLabel($line->product, $catalog);
                        $totals[$label]['total'] += $lineTotal;
                        $totals[$label]['quantity'] += (int) $line->quantity;
                        $ventasTotales += $lineTotal;
                    }
                }
            });

        $ventasTotales = round($ventasTotales, 2);
        $showDescriptions = $isAdmin;
        $describe = fn (string $text) => $showDescriptions ? $text : null;
        $descriptions = [
            'Alcalina' => $describe('Categorías Alcalinas (Tronex/GP)'),
            'Manganeso' => $describe('Categorías Manganeso (Tronex/GP)'),
            'Encendedores' => $describe('Categoría Encendedores'),
            'Bombillos' => $describe('Categoría Bombillos'),
            'Tronex' => $describe('Marca Tronex (otras líneas)'),
            'Otros' => $describe('Marcas GP, Mtek, GE y Rocket, marcas sin clasificar'),
            'Terceros' => $describe('Proveedores terceros (Eterna, Prebel, Yass, Produsa, Dromatic, Sense, Knight)'),
        ];

        $buckets = [];
        foreach ($totals as $label => $bucket) {
            $buckets[] = [
                'label' => $label,
                'description' => $descriptions[$label],
                'total' => round($bucket['total'], 2),
                'quantity' => $bucket['quantity'],
            ];
        }

        $ticketPromedio = $totalPedidos > 0 ? round($ventasTotales / $totalPedidos, 2) : 0;

        return response()->json([
            'total_pedidos' => $totalPedidos,
            'ventas_totales' => $ventasTotales,
            'ticket_promedio' => $ticketPromedio,
            'sales_buckets' => $buckets,
            'from_date' => $canonicalFrom,
            'to_date' => $canonicalTo,
        ]);
    }

    /**
     * Catalog id sets for the production seller-report buckets.
     *
     * @return array<string, array<int, true>>
     */
    private function sellerDashboardCatalog(): array
    {
        $catIdsByName = fn (array $names) => Category::whereRaw(
            'LOWER(name) IN ('.implode(',', array_fill(0, count($names), '?')).')',
            array_map('strtolower', $names)
        )->pluck('id')->all();

        $brandIdsByName = fn (array $names) => Brand::whereRaw(
            'LOWER(name) IN ('.implode(',', array_fill(0, count($names), '?')).')',
            array_map('strtolower', $names)
        )->pluck('id')->all();

        $vendorIdsByName = fn (array $names) => Vendor::whereRaw(
            'LOWER(name) IN ('.implode(',', array_fill(0, count($names), '?')).')',
            array_map('strtolower', $names)
        )->pluck('id')->all();

        $asSet = static fn (array $ids): array => array_fill_keys(array_map('intval', $ids), true);

        return [
            'alcalina' => $asSet($this->categoryIdsWithDescendants($catIdsByName(['Alcalinas Tronex', 'Alcalinas GP']))),
            'manganeso' => $asSet($this->categoryIdsWithDescendants($catIdsByName(['Manganeso Tronex', 'Manganeso GP']))),
            'encendedores' => $asSet($this->categoryIdsWithDescendants($catIdsByName(['Encendedores']))),
            'bombillos' => $asSet($this->categoryIdsWithDescendants($catIdsByName(['Bombillos']))),
            'tronex' => $asSet($brandIdsByName(['Tronex'])),
            'terceros' => $asSet($vendorIdsByName([
                'Eterna', 'Prebel', 'Yass', 'Produsa', 'Dromatic', 'Sense', 'Knight',
            ])),
        ];
    }

    /**
     * Exclusive bucket. Category lines win, then Tronex, then third-party vendors.
     *
     * @param  array<string, array<int, true>>  $catalog
     */
    private function sellerDashboardBucketLabel($product, array $catalog): string
    {
        $categoryIds = $product?->categories?->pluck('id')->map(fn ($id) => (int) $id)->all() ?? [];
        $inCategory = static function (string $key) use ($catalog, $categoryIds): bool {
            foreach ($categoryIds as $categoryId) {
                if (isset($catalog[$key][$categoryId])) {
                    return true;
                }
            }

            return false;
        };

        if ($inCategory('alcalina')) {
            return 'Alcalina';
        }
        if ($inCategory('manganeso')) {
            return 'Manganeso';
        }
        if ($inCategory('encendedores')) {
            return 'Encendedores';
        }
        if ($inCategory('bombillos')) {
            return 'Bombillos';
        }

        $brandId = (int) ($product?->brand_id ?? 0);
        if ($brandId !== 0 && isset($catalog['tronex'][$brandId])) {
            return 'Tronex';
        }

        $vendorId = (int) ($product?->brand?->vendor_id ?? 0);
        if ($vendorId !== 0 && isset($catalog['terceros'][$vendorId])) {
            return 'Terceros';
        }

        return 'Otros';
    }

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

    private function salesOtrosOrUnclassified(callable $baseConditions, string $lineSalesSelect, array $otrosBrandIds, array $classifiedBrandIds, callable $salesByBrands): array
    {
        if ($classifiedBrandIds === []) {
            // Nothing is classified yet, so every line is unclassified → Otros.
            $row = DB::table('orders')
                ->join('order_products', 'orders.id', '=', 'order_products.order_id')
                ->join('products', 'order_products.product_id', '=', 'products.id')
                ->leftJoin('taxes', 'products.tax_id', '=', 'taxes.id')
                ->where(fn ($q) => $baseConditions($q))
                ->selectRaw($lineSalesSelect)
                ->first();
            return ['total' => (float) $row->total, 'quantity' => (int) $row->quantity];
        }
        $row = DB::table('orders')
            ->join('order_products', 'orders.id', '=', 'order_products.order_id')
            ->join('products', 'order_products.product_id', '=', 'products.id')
            ->leftJoin('taxes', 'products.tax_id', '=', 'taxes.id')
            ->where(fn ($q) => $baseConditions($q))
            ->where(function ($q) use ($otrosBrandIds, $classifiedBrandIds) {
                if ($otrosBrandIds !== []) {
                    $q->whereIn('products.brand_id', $otrosBrandIds)->orWhere(function ($inner) use ($classifiedBrandIds) {
                        $inner->whereNotIn('products.brand_id', $classifiedBrandIds)->orWhereNull('products.brand_id');
                    });
                } else {
                    $q->whereNotIn('products.brand_id', $classifiedBrandIds)->orWhereNull('products.brand_id');
                }
            })
            ->selectRaw($lineSalesSelect)
            ->first();
        return ['total' => (float) $row->total, 'quantity' => (int) $row->quantity];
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
                    if (is_array($data) && ($data['all_sucursales_blocked'] ?? false)) {
                        UserRepository::markBlockedSucursales($client, $data['blocked_routes'] ?? []);
                        $client->update(['all_sucursales_blocked' => true]);
                        $client->refresh();
                    } elseif ($data && isset($data['routes']) && collect($data['routes'])->isNotEmpty()) {
                        // Identity-aware reconcile (no index-based row repurposing). Keep the
                        // reorder path's historical behavior of never deleting existing rows.
                        UserRepository::applyRoutesToZones($client, $data['routes'], pruneMissing: false);
                        UserRepository::markBlockedSucursales($client, $data['blocked_routes'] ?? []);
                        if ($client->all_sucursales_blocked) {
                            $client->update(['all_sucursales_blocked' => false]);
                        }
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
        $redirect = redirect()->route('cart')->with('success', 'Productos de la orden agregados al carrito.');
        if (isset($client) && $client->hasOnlyBlockedSucursales()) {
            $redirect->with('warning', UserRepository::BLOCKED_SUCURSAL_MESSAGE);
        }

        return $redirect;
    }
}
