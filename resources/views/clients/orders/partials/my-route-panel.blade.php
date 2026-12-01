@php
    $myRoute = $myRoute ?? [];
    $sellerZone = $myRoute['sellerZone'] ?? '';
    $zoneOptions = $myRoute['zoneOptions'] ?? collect();
    $coversAllZones = $myRoute['coversAllZones'] ?? false;
    $routeOptions = $myRoute['routeOptions'] ?? collect();
    $selectedRoute = $myRoute['selectedRoute'] ?? '';
    $searchTerm = $myRoute['searchTerm'] ?? '';
    $routeClients = $myRoute['clients'] ?? null;
    $todayLabel = $myRoute['todayLabel'] ?? '';
    $dayOptions = $myRoute['dayOptions'] ?? ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES'];
    $selectedDay = $myRoute['selectedDay'] ?? '';
    $selectedDayLabel = $myRoute['selectedDayLabel'] ?? '';
    $filtersByToday = $myRoute['filtersByToday'] ?? true;
    $visitDayPhrase = $filtersByToday
        ? 'hoy'
        : 'el '.mb_strtolower($selectedDayLabel, 'UTF-8');
    $suggestedOrderEnabled = app(\App\Services\SuggestedOrderService::class)->config()['enabled'];
@endphp

<div class="space-y-6">
    @if($coversAllZones && $sellerZone === '')
        <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-4 sm:p-6">
            <form method="GET" action="{{ route('clients.orders.index') }}">
                <input type="hidden" name="tab" value="mi-ruta">
                <div class="flex flex-col sm:flex-row sm:items-end gap-3">
                    <div class="flex-1 min-w-0">
                        <label for="mi-ruta-zona" class="block text-xs font-medium text-gray-500 mb-1">Zona</label>
                        <select id="mi-ruta-zona" name="zona" data-orders-autosubmit
                                class="w-full border-gray-300 rounded-lg text-sm px-3 py-2 focus:ring-orange-500 focus:border-orange-500">
                            <option value="">Selecciona una zona</option>
                            @foreach($zoneOptions as $zoneOption)
                                <option value="{{ $zoneOption }}">{{ $zoneOption }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="w-full sm:w-44">
                        <label for="mi-ruta-dia" class="block text-xs font-medium text-gray-500 mb-1">Día</label>
                        <select id="mi-ruta-dia" name="dia" data-orders-autosubmit
                                class="w-full border-gray-300 rounded-lg text-sm px-3 py-2 focus:ring-orange-500 focus:border-orange-500">
                            @if($selectedDay === '')
                                <option value="" selected>Hoy</option>
                            @endif
                            @foreach($dayOptions as $dia)
                                <option value="{{ $dia }}" @selected($selectedDay === $dia)>{{ ucfirst(strtolower($dia)) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <p class="text-sm text-gray-500 sm:pb-2 whitespace-nowrap">
                        Hoy: <span class="font-medium text-gray-700 capitalize">{{ $todayLabel }}</span>
                    </p>
                </div>
            </form>
        </div>
        <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-6 text-center text-gray-500">
            Selecciona una zona para ver sus rutas y los clientes con visita programada para {{ $visitDayPhrase }}.
        </div>
    @elseif($sellerZone === '')
        <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-6 text-center text-gray-500">
            No tienes una zona asignada. Contacta al administrador para configurar tu zona.
        </div>
    @elseif($routeOptions->isEmpty())
        <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-6 text-center text-gray-500">
            No encontramos rutas para tu zona {{ $sellerZone }}.
        </div>
    @else
        <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-4 sm:p-6">
            <form method="GET" action="{{ route('clients.orders.index') }}">
                <input type="hidden" name="tab" value="mi-ruta">
                <div class="flex flex-col sm:flex-row sm:items-end gap-3">
                    @if($coversAllZones)
                    <div class="flex-1 min-w-0">
                        <label for="mi-ruta-zona" class="block text-xs font-medium text-gray-500 mb-1">Zona</label>
                        <select id="mi-ruta-zona" name="zona" data-orders-autosubmit
                                class="w-full border-gray-300 rounded-lg text-sm px-3 py-2 focus:ring-orange-500 focus:border-orange-500">
                            <option value="">Selecciona una zona</option>
                            @foreach($zoneOptions as $zoneOption)
                                <option value="{{ $zoneOption }}" @selected((string) $zoneOption === $sellerZone)>{{ $zoneOption }}</option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    <div class="flex-1 min-w-0">
                        <label for="mi-ruta-select" class="block text-xs font-medium text-gray-500 mb-1">Ruta (zona {{ $sellerZone }})</label>
                        <select id="mi-ruta-select" name="ruta" data-orders-autosubmit
                                class="w-full border-gray-300 rounded-lg text-sm px-3 py-2 focus:ring-orange-500 focus:border-orange-500">
                            <option value="">Selecciona una ruta</option>
                            @foreach($routeOptions as $routeOption)
                                <option value="{{ $routeOption }}" @selected((string) $routeOption === $selectedRoute)>{{ $routeOption }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="w-full sm:w-44">
                        <label for="mi-ruta-dia-ruta" class="block text-xs font-medium text-gray-500 mb-1">Día</label>
                        <select id="mi-ruta-dia-ruta" name="dia" data-orders-autosubmit
                                class="w-full border-gray-300 rounded-lg text-sm px-3 py-2 focus:ring-orange-500 focus:border-orange-500">
                            @if($selectedDay === '')
                                <option value="" selected>Hoy</option>
                            @endif
                            @foreach($dayOptions as $dia)
                                <option value="{{ $dia }}" @selected($selectedDay === $dia)>{{ ucfirst(strtolower($dia)) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <p class="text-sm text-gray-500 sm:pb-2 whitespace-nowrap">
                        Hoy: <span class="font-medium text-gray-700 capitalize">{{ $todayLabel }}</span>
                    </p>
                </div>
                @if($selectedRoute !== '')
                    <div class="flex flex-col sm:flex-row sm:items-end gap-3 mt-3">
                        <div class="flex-1 min-w-0">
                            <label for="mi-ruta-search" class="block text-xs font-medium text-gray-500 mb-1">Buscar cliente</label>
                            <input type="text" id="mi-ruta-search" name="ruta_q" value="{{ $searchTerm }}"
                                   placeholder="Nombre o NIT/documento"
                                   class="w-full border-gray-300 rounded-lg text-sm px-3 py-2 focus:ring-orange-500 focus:border-orange-500">
                        </div>
                        <div class="flex gap-2">
                            <button type="submit"
                                    class="px-4 py-2 bg-orange-600 text-white text-sm font-medium rounded-lg hover:bg-orange-700 transition-colors">
                                Buscar
                            </button>
                            @if($searchTerm !== '')
                                <a href="{{ route('clients.orders.index', array_filter(['tab' => 'mi-ruta', 'zona' => $coversAllZones ? $sellerZone : null, 'ruta' => $selectedRoute, 'dia' => $selectedDay !== '' ? $selectedDay : null])) }}"
                                   class="px-4 py-2 border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                                    Limpiar
                                </a>
                            @endif
                        </div>
                    </div>
                @endif
            </form>
        </div>

        @if($selectedRoute === '')
            <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-6 text-center text-gray-500">
                Selecciona una ruta para ver los clientes con visita programada para {{ $visitDayPhrase }}.
            </div>
        @elseif($routeClients === null || $routeClients->isEmpty())
            <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-6 text-center text-gray-500">
                @if($searchTerm !== '')
                    No encontramos clientes en la ruta {{ $selectedRoute }} que coincidan con "{{ $searchTerm }}".
                @else
                    No hay clientes en la ruta {{ $selectedRoute }} con visita programada para {{ $visitDayPhrase }}.
                @endif
            </div>
        @else
            <div class="space-y-4">
                <div class="flex items-center justify-between px-1">
                    <h2 class="text-sm font-semibold text-gray-900">Clientes de la ruta {{ $selectedRoute }} · {{ $filtersByToday ? 'Hoy' : $selectedDayLabel }}</h2>
                    <span class="text-xs font-medium text-gray-500">{{ $routeClients->count() }} {{ $routeClients->count() === 1 ? 'cliente' : 'clientes' }}</span>
                </div>

                @foreach($routeClients as $clientZone)
                    @php
                        $client = $clientZone->user;
                        $displayEmail = $client->email;
                        if (is_string($displayEmail) && str_ends_with(strtolower($displayEmail), '@tuti.com')) {
                            $displayEmail = null;
                        }
                        $fullAddress = collect([$clientZone->address, $client->city?->name])
                            ->filter(fn ($part) => filled($part))
                            ->implode(', ');
                    @endphp
                    <div class="bg-white border border-gray-200 rounded-2xl shadow-sm p-4 sm:p-6">
                        <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-gray-900">{{ $client->business_name ?: $client->name }}</p>
                                @if($client->business_name && $client->business_name !== $client->name)
                                    <p class="text-xs text-gray-500 mt-0.5">{{ $client->name }}</p>
                                @endif
                            </div>
                            <span class="self-start text-xs font-medium text-orange-600 bg-orange-50 rounded-full px-2.5 py-1 whitespace-nowrap">
                                {{ \App\Models\Zone::weekdayLabelFromDay($clientZone->day) ?? $clientZone->day }}
                            </span>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mt-4 text-sm">
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Cédula o NIT</p>
                                <p class="font-semibold text-gray-800 break-words">{{ $client->document ?: '-' }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Razón social</p>
                                <p class="font-semibold text-gray-800 break-words">{{ $client->business_name ?: $client->name ?: '-' }}</p>
                            </div>
                            <div class="sm:col-span-2">
                                <p class="text-xs text-gray-500 uppercase">Dirección</p>
                                <p class="font-semibold text-gray-800 break-words">{{ $fullAddress ?: '-' }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Teléfono</p>
                                <p class="font-semibold text-gray-800 break-words">{{ $client->phone ?: '-' }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Celular</p>
                                <p class="font-semibold text-gray-800 break-words">{{ $client->mobile_phone ?: '-' }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-gray-500 uppercase">WhatsApp</p>
                                <p class="font-semibold text-gray-800 break-words">{{ $client->whatsapp ?: '-' }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Correo</p>
                                <p class="font-semibold text-gray-800 break-words">{{ $displayEmail ?: '-' }}</p>
                            </div>
                        </div>

                        <div class="mt-4 pt-4 border-t border-gray-100 flex flex-col sm:flex-row sm:justify-end gap-2">
                            <a href="{{ route('clients.orders.index', array_filter(['tab' => 'orders', 'all' => 1, 'client_id' => $client->id, 'return_ruta' => $selectedRoute, 'return_zona' => $coversAllZones ? $sellerZone : null, 'return_dia' => $selectedDay !== '' ? $selectedDay : null, 'ruta_q' => $searchTerm !== '' ? $searchTerm : null])) }}"
                               data-client-orders
                               class="px-3 py-2 border border-gray-300 text-gray-700 text-xs font-medium rounded-lg hover:bg-gray-50 transition-colors text-center">
                                Pedidos anteriores
                            </a>
                            @if($client->document)
                                <a href="{{ route('client-data-updates.edit', array_filter(['zone' => $clientZone->id, 'return_tab' => 'mi-ruta', 'zona' => $coversAllZones ? $sellerZone : null, 'ruta' => $selectedRoute, 'dia' => $selectedDay !== '' ? $selectedDay : null, 'ruta_q' => $searchTerm])) }}"
                                   class="px-3 py-2 border border-gray-300 text-gray-700 text-xs font-medium rounded-lg hover:bg-gray-50 transition-colors text-center">
                                    Actualizar datos
                                </a>
                                <a href="{{ route('new-client.create', ['mode' => 'sucursal', 'document' => $client->document, 'return' => 'mi-ruta']) }}"
                                   class="px-3 py-2 border border-orange-300 text-orange-700 text-xs font-medium rounded-lg hover:bg-orange-50 transition-colors text-center">
                                    Agregar sucursal
                                </a>
                                @if($suggestedOrderEnabled)
                                <form method="POST" action="{{ route('clients.suggested-order.store', $client) }}">
                                    @csrf
                                    <button type="submit"
                                            data-suggested-order
                                            class="w-full sm:w-auto px-3 py-2 border border-orange-300 text-orange-700 text-xs font-medium rounded-lg hover:bg-orange-50 transition-colors">
                                        Pedido sugerido
                                    </button>
                                </form>
                                @endif
                                <form method="POST" action="{{ route('seller.setclient') }}">
                                    @csrf
                                    <input type="hidden" name="document" value="{{ $client->document }}">
                                    <button type="submit"
                                            class="w-full sm:w-auto px-3 py-2 bg-orange-600 text-white text-xs font-medium rounded-lg hover:bg-orange-700 transition-colors">
                                        Crear pedido
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    @endif
</div>
