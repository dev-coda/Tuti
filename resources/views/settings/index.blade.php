@extends('layouts.admin')

@section('title', 'Configuraciones del Sistema')

@section('content')
<div class="grid grid-cols-1 p-4 xl:grid-cols-3 xl:gap-4">
    @if(session('error'))
        <div class="col-span-full rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {{ session('error') }}
        </div>
    @endif
    @if(session('success'))
        <div class="col-span-full rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
            {{ session('success') }}
        </div>
    @endif
    <div class="mb-4 col-span-full xl:mb-2">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-xl font-semibold text-gray-900 sm:text-2xl">Configuraciones del Sistema</h1>
                <p class="text-sm text-gray-500">Gestiona las configuraciones generales del sistema</p>
            </div>
            <div class="flex items-center space-x-3">
                @php($lastSync = \App\Models\Setting::where('key','inventory_last_synced_at')->value('value'))
                <div class="text-sm text-gray-600 bg-gray-50 px-3 py-2 rounded-lg">
                    <span class="font-medium">Última sincronización:</span>
                    <span class="text-gray-900">{{ $lastSync ? \Carbon\Carbon::parse($lastSync)->format('d/m/Y H:i') : 'N/A' }}</span>
                </div>
                <form action="{{ route('settings.sync-inventory') }}" method="POST" id="syncForm" onsubmit="return handleSyncSubmit()">
                    @csrf
                    <button type="submit" id="syncButton" class="inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-orange-600 border border-transparent rounded-lg shadow-sm hover:bg-orange-700 focus:ring-4 focus:ring-orange-300 disabled:opacity-50 disabled:cursor-not-allowed">
                        <svg id="syncIcon" class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                        </svg>
                        <span id="syncText">Sincronizar Inventario</span>
                    </button>
                </form>
            </div>
        </div>
        <div class="mt-3 bg-white border border-gray-200 rounded-lg shadow-sm p-3" id="inventory-sync-progress" data-status-url="{{ route('settings.inventory-sync-status') }}">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <p class="text-sm font-medium text-gray-900">Sincronización de inventario</p>
                    <p class="text-xs text-gray-500" data-sync-message>{{ $syncStatus['message'] ?? 'No hay sincronización activa.' }}</p>
                </div>
                <span class="px-2.5 py-1 text-xs font-semibold rounded-full bg-gray-100 text-gray-700" data-sync-badge>{{ strtoupper($syncStatus['status'] ?? 'idle') }}</span>
            </div>
            <div class="mt-2">
                <div class="flex justify-between text-xs text-gray-500 mb-1">
                    <span data-sync-count>{{ (int) ($syncStatus['processed_bodegas'] ?? 0) }} / {{ (int) ($syncStatus['total_bodegas'] ?? 0) }} bodegas</span>
                    <span data-sync-percent>{{ (int) ($syncStatus['percentage'] ?? 0) }}%</span>
                </div>
                <div class="w-full bg-gray-200 rounded-full h-2 overflow-hidden">
                    <div class="h-2 rounded-full bg-orange-600 transition-all duration-500" data-sync-bar style="width: {{ (int) ($syncStatus['percentage'] ?? 0) }}%"></div>
                </div>
                @if(!empty($syncStatus['error_message']))
                    <p class="mt-2 text-sm text-red-700" data-sync-error>{{ $syncStatus['error_message'] }}</p>
                @else
                    <p class="mt-2 text-sm text-red-700 hidden" data-sync-error></p>
                @endif
            </div>
        </div>
        @if(($unsyncedYesterday ?? collect())->isNotEmpty())
        <div class="mt-3 rounded-lg border border-red-200 bg-red-50 p-4">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h3 class="text-sm font-semibold text-red-800">Bodegas sin sincronización exitosa ayer</h3>
                    <p class="text-sm text-red-700 mt-1">
                        {{ $unsyncedYesterday->pluck('bodega_code')->join(', ') }}
                    </p>
                </div>
                <a href="{{ route('settings.inventory-logs') }}" class="shrink-0 text-sm font-medium text-red-800 underline">
                    Ver detalle
                </a>
            </div>
        </div>
        @endif
    </div>

    <!-- Vacation Mode Settings -->
    <div class="col-span-full mb-6">
        <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Modo Vacaciones</h3>
            <form action="{{ route('settings.update-vacation-mode') }}" method="POST" id="vacationModeForm">
                @csrf
                <div class="grid grid-cols-1 gap-6 md:grid-cols-3">
                    <div>
                        <label class="relative inline-flex items-center cursor-pointer">
                            <input type="checkbox" name="vacation_mode_enabled" value="1" 
                                   class="sr-only peer" 
                                   @checked(\App\Models\Setting::getByKey('vacation_mode_enabled') == '1')
                                   onchange="document.getElementById('vacationModeForm').submit()">
                            <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-blue-300 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-blue-600"></div>
                            <span class="ml-3 text-sm font-medium text-gray-900">Modo Vacaciones</span>
                        </label>
                        <p class="mt-2 text-xs text-gray-500">Cuando está activado, los usuarios no podrán agregar productos al carrito ni realizar pedidos durante el rango de fechas.</p>
                    </div>
                    <div>
                        <label for="vacation_mode_from_date" class="block text-sm font-medium text-gray-700 mb-2">
                            Fecha de Inicio
                        </label>
                        <input type="date" 
                               name="vacation_mode_from_date" 
                               id="vacation_mode_from_date"
                               value="{{ \App\Models\Setting::getByKey('vacation_mode_from_date') }}"
                               class="block w-full px-3 py-2 border border-gray-300 rounded-lg shadow-sm focus:ring-blue-500 focus:border-blue-500 sm:text-sm"
                               onchange="document.getElementById('vacationModeForm').submit()">
                        <p class="mt-1 text-xs text-gray-500">Fecha en que inician las vacaciones.</p>
                    </div>
                    <div>
                        <label for="vacation_mode_date" class="block text-sm font-medium text-gray-700 mb-2">
                            Fecha de Regreso
                        </label>
                        <input type="date" 
                               name="vacation_mode_date" 
                               id="vacation_mode_date"
                               value="{{ \App\Models\Setting::getByKey('vacation_mode_date') }}"
                               class="block w-full px-3 py-2 border border-gray-300 rounded-lg shadow-sm focus:ring-blue-500 focus:border-blue-500 sm:text-sm"
                               onchange="document.getElementById('vacationModeForm').submit()">
                        <p class="mt-1 text-xs text-gray-500">Fecha en que Tuti regresará de vacaciones.</p>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Global Inventory Settings -->
    <div class="col-span-full mb-6">
        <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Inventario Global</h3>
            <form action="{{ route('settings.update-global-inventory') }}" method="POST">
                @csrf
                <div>
                    <label for="global_minimum_inventory" class="block text-sm font-medium text-gray-700 mb-2">
                        Inventario Mínimo Global
                    </label>
                    <input type="number" 
                           name="global_minimum_inventory" 
                           id="global_minimum_inventory"
                           min="0"
                           value="{{ \App\Models\Setting::getByKey('global_minimum_inventory') ?? 5 }}"
                           class="block w-full md:w-64 px-3 py-2 border border-gray-300 rounded-lg shadow-sm focus:ring-orange-500 focus:border-orange-500 sm:text-sm">
                    <p class="mt-2 text-xs text-gray-500">
                        Cantidad mínima de unidades que debe quedar disponible en inventario. 
                        <strong>Nota:</strong> Si un producto tiene configurado su propio stock de seguridad, ese valor tiene precedencia. 
                        Este mínimo global solo aplica a productos SIN stock de seguridad configurado.
                    </p>
                    <button type="submit" class="mt-3 inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-orange-600 border border-transparent rounded-lg shadow-sm hover:bg-orange-700 focus:ring-4 focus:ring-orange-300">
                        <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                        </svg>
                        Guardar
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Express 48h Delivery Settings -->
    <div class="col-span-full mb-6">
        <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Entrega Express 48h</h3>
            <form action="{{ route('settings.update-express-48h') }}" method="POST" id="express48hForm" class="space-y-4">
                @csrf
                <div>
                    <label class="relative inline-flex items-center cursor-pointer">
                        <input type="checkbox" name="express_48h_enabled" value="1" 
                               class="sr-only peer" 
                               @checked(\App\Models\Setting::getByKey('express_48h_enabled') == '1')>
                        <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-blue-300 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-blue-600"></div>
                        <span class="ml-3 text-sm font-medium text-gray-900">Habilitar Entrega en 48 Horas</span>
                    </label>
                    <p class="mt-2 text-xs text-gray-500">Cuando está activado, los usuarios verán la opción de entrega express (Coordinadora 48h) en el carrito y el método <code class="text-xs bg-gray-100 px-1 rounded">express</code> queda habilitado en Métodos de envío. En producción puedes forzar que permanezca desactivada con la variable de entorno <code class="text-xs bg-gray-100 px-1 rounded">COORDINADORA_EXPRESS_48H_DISABLED=true</code> (tiene prioridad sobre este interruptor).</p>
                    @if(config('services.coordinadora.express_48h_disabled'))
                        <p class="mt-2 text-sm text-red-700 bg-red-50 border border-red-200 rounded-lg p-3">
                            Entrega Especial está forzada a <strong>apagada</strong> por <code class="text-xs bg-red-100 px-1 rounded">COORDINADORA_EXPRESS_48H_DISABLED=true</code> en el servidor. Quita o pon esa variable en <code class="text-xs bg-red-100 px-1 rounded">false</code> y ejecuta <code class="text-xs bg-red-100 px-1 rounded">php artisan config:cache</code> para que este interruptor tenga efecto.
                        </p>
                    @elseif(!\App\Models\Setting::isExpress48hEnabled())
                        <p class="mt-2 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg p-3">
                            Entrega Especial no se muestra en el carrito mientras este interruptor esté desactivado.
                        </p>
                    @endif
                </div>
                <div class="pt-2 border-t border-gray-100">
                    <label class="relative inline-flex items-center cursor-pointer">
                        <input type="checkbox" name="express_free_shipping_enabled" value="1"
                               class="sr-only peer"
                               @checked(old('express_free_shipping_enabled', \App\Models\Setting::isExpressFreeShippingEnabled()))>
                        <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-blue-300 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-blue-600"></div>
                        <span class="ml-3 text-sm font-medium text-gray-900">Activar compra mínima para envío especial gratuito</span>
                    </label>
                    <p class="mt-2 text-xs text-gray-500">
                        Cuando está activo, Entrega Especial queda en $0 si el total de mercancía (sin flete) alcanza el mínimo configurado abajo.
                    </p>
                </div>
                <div>
                    <label for="express_free_shipping_min" class="block text-sm font-medium text-gray-900 mb-1">
                        Compra mínima para envío especial gratis (COP)
                    </label>
                    <input type="number"
                           id="express_free_shipping_min"
                           name="express_free_shipping_min"
                           min="0"
                           step="1"
                           value="{{ old('express_free_shipping_min', \App\Models\Setting::expressFreeShippingMinimum()) }}"
                           class="block w-full max-w-xs rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm"
                           placeholder="0">
                    <p class="mt-1 text-xs text-gray-500">
                        Ejemplo: 200000 → pedidos de mercancía ≥ $200.000 reciben Entrega Especial gratis.
                    </p>
                </div>
                <div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-blue-600 rounded-md hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500">
                        Guardar entrega express
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Autonomous order minimum -->
    <div class="col-span-full mb-6">
        <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Pedidos autónomos</h3>
            <form action="{{ route('settings.update-autonomous-min-amount') }}" method="POST" class="space-y-4">
                @csrf
                <div>
                    <label for="autonomous_min_amount" class="block text-sm font-medium text-gray-900 mb-1">
                        Mínimo de compra para pedidos autónomos (COP)
                    </label>
                    <input type="number"
                           id="autonomous_min_amount"
                           name="autonomous_min_amount"
                           min="0"
                           step="1"
                           value="{{ old('autonomous_min_amount', \App\Models\Setting::autonomousMinimumPurchaseAmount()) }}"
                           class="block w-full max-w-xs rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm"
                           placeholder="100000">
                    <p class="mt-1 text-xs text-gray-500">
                        Aplica a pedidos creados directamente por el cliente (Autónomo). Los pedidos RUTA hechos por vendedor o admin no tienen este mínimo. Por defecto $100.000.
                    </p>
                </div>
                <div>
                    <button type="submit" class="inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-blue-600 rounded-md hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500">
                        Guardar mínimo autónomo
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Emergency Order Processing -->
    <div class="col-span-full mb-6">
        <div class="bg-white border border-red-200 rounded-lg shadow-sm p-6">
            <div class="flex items-start">
                <div class="flex-shrink-0">
                    <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                    </svg>
                </div>
                <div class="ml-4 flex-1">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Gestión de Emergencia de Pedidos</h3>
                    
                    <!-- Force Delivery Date Toggle -->
                    <div class="mb-6">
                        <form action="{{ route('settings.update-force-delivery-date') }}" method="POST" id="forceDeliveryDateForm">
                            @csrf
                            <div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="checkbox" name="force_delivery_date_enabled" value="1" 
                                           class="sr-only peer" 
                                           @checked(\App\Models\Setting::getByKey('force_delivery_date_enabled') == '1')
                                           onchange="document.getElementById('forceDeliveryDateForm').submit()">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-red-300 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-red-600"></div>
                                    <span class="ml-3 text-sm font-medium text-gray-900">Forzar Fecha de Entrega</span>
                                </label>
                                <p class="mt-2 text-xs text-gray-500">Cuando está activado, todos los pedidos enviados al SOAP API usarán el próximo día hábil como fecha de entrega, ignorando la fecha programada.</p>
                                @if(\App\Models\Setting::getByKey('force_delivery_date_enabled') == '1')
                                    <p class="mt-2 text-xs text-red-600 font-medium">⚠️ MODO ACTIVO: Los pedidos se enviarán con fecha de entrega forzada al próximo día hábil, excepto en las ciudades desmarcadas abajo.</p>
                                @endif
                            </div>
                        </form>
                    </div>

                    <div class="mb-6 pt-4 border-t border-gray-200">
                        <h4 class="text-sm font-semibold text-gray-900">No aplicar Forzar Fecha en estas ciudades</h4>
                        <p class="mt-1 text-xs text-gray-500">
                            Desmarca la ciudad del piloto express para que conserve fechas programadas (y muestre la fecha de Entrega Especial) aunque el interruptor global esté activo.
                        </p>
                        <form action="{{ route('settings.update-force-delivery-date-cities') }}" method="POST" class="mt-3 space-y-3">
                            @csrf
                            <input type="search" id="force-date-city-filter" placeholder="Buscar ciudad o departamento"
                                   class="w-full rounded-lg border-gray-300 text-sm focus:border-red-500 focus:ring-red-500">
                            <div class="max-h-64 overflow-y-auto rounded-lg border border-gray-200 divide-y divide-gray-100 bg-white">
                                @forelse($cities ?? [] as $city)
                                    <label data-force-city-row class="flex items-center justify-between gap-3 px-4 py-2 hover:bg-gray-50">
                                        <span class="min-w-0">
                                            <span class="block text-sm font-medium text-gray-900">{{ $city->name }}</span>
                                            <span class="block text-xs text-gray-500">{{ $city->state?->name }}</span>
                                        </span>
                                        <span class="flex items-center gap-2 shrink-0">
                                            <span class="text-xs text-gray-500">Aplicar</span>
                                            <input type="hidden" name="city_force_delivery[{{ $city->id }}]" value="0">
                                            <input type="checkbox" name="city_force_delivery[{{ $city->id }}]" value="1"
                                                   class="rounded border-gray-300 text-red-600 focus:ring-red-500"
                                                   @checked($city->force_delivery_date_enabled !== false)>
                                        </span>
                                    </label>
                                @empty
                                    <p class="px-4 py-3 text-sm text-gray-500">No hay ciudades registradas.</p>
                                @endforelse
                            </div>
                            <button type="submit" class="inline-flex items-center px-3 py-2 text-sm font-medium text-white bg-red-600 rounded-md hover:bg-red-700">
                                Guardar excepciones por ciudad
                            </button>
                        </form>
                    </div>

                    <!-- Process Waiting Orders Button -->
                    <div class="pt-4 border-t border-gray-200">
                        <form action="{{ route('settings.process-waiting-orders') }}" method="POST" id="processWaitingOrdersForm" onsubmit="return confirmProcessOrders()">
                            @csrf
                            <button type="submit" id="processOrdersButton" 
                                    class="inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-red-600 border border-transparent rounded-lg shadow-sm hover:bg-red-700 focus:ring-4 focus:ring-red-300 disabled:opacity-50 disabled:cursor-not-allowed">
                                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                                </svg>
                                <span>Despachar Día</span>
                            </button>
                            <p class="mt-2 text-xs text-gray-500">Procesa inmediatamente todos los pedidos en espera creados en las últimas 24 horas, independientemente de su fecha de transmisión programada.</p>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Delivery Dates Section -->
    <div class="col-span-full mb-6">
        <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Fechas de Entrega</h3>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-2">
                <a href="{{ route('delivery-calendars.index') }}" 
                   class="inline-flex items-center px-4 py-3 text-sm font-medium text-orange-700 bg-orange-50 border border-orange-200 rounded-lg hover:bg-orange-100 focus:ring-2 focus:ring-orange-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Calendario de Entrega</div>
                        <div class="text-xs text-orange-600">Gestionar semanas y ciclos</div>
                    </div>
                </a>

                <a href="{{ route('route-cycles.index') }}" 
                   class="inline-flex items-center px-4 py-3 text-sm font-medium text-teal-700 bg-teal-50 border border-teal-200 rounded-lg hover:bg-teal-100 focus:ring-2 focus:ring-teal-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Ciclos de Rutas</div>
                        <div class="text-xs text-teal-600">Asignar ciclos a rutas</div>
                    </div>
                </a>
            </div>
        </div>
    </div>

    <!-- Quick Actions -->
    <div class="col-span-full mb-6">
        <div class="bg-white border border-gray-200 rounded-lg shadow-sm p-6">
            <h3 class="text-lg font-medium text-gray-900 mb-4">Acciones Rápidas</h3>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <a href="{{ route('settings.mailer') }}" 
                   class="inline-flex items-center px-4 py-3 text-sm font-medium text-blue-700 bg-blue-50 border border-blue-200 rounded-lg hover:bg-blue-100 focus:ring-2 focus:ring-blue-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 4.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Configuración de Correo</div>
                        <div class="text-xs text-blue-600">SMTP, Mailgun, etc.</div>
                    </div>
                </a>

                <a href="{{ route('admin.email-templates.index') }}" 
                   class="inline-flex items-center px-4 py-3 text-sm font-medium text-purple-700 bg-purple-50 border border-purple-200 rounded-lg hover:bg-purple-100 focus:ring-2 focus:ring-purple-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Plantillas de Correo</div>
                        <div class="text-xs text-purple-600">Editar plantillas</div>
                    </div>
                </a>

                <a href="{{ route('settings.zone-warehouses') }}" 
                   class="inline-flex items-center px-4 py-3 text-sm font-medium text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg hover:bg-indigo-100 focus:ring-2 focus:ring-indigo-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Zonas-Bodegas</div>
                        <div class="text-xs text-indigo-600">Asignaciones</div>
                    </div>
                </a>

                <a href="{{ route('settings.inventory-logs') }}" 
                   class="inline-flex items-center px-4 py-3 text-sm font-medium text-teal-700 bg-teal-50 border border-teal-200 rounded-lg hover:bg-teal-100 focus:ring-2 focus:ring-teal-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Logs de Inventario</div>
                        <div class="text-xs text-teal-600">Ver sincronización</div>
                    </div>
                </a>

                <a href="/updateproductprices" 
                   class="inline-flex items-center px-4 py-3 text-sm font-medium text-green-700 bg-green-50 border border-green-200 rounded-lg hover:bg-green-100 focus:ring-2 focus:ring-green-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Actualizar Precios</div>
                        <div class="text-xs text-green-600">Sincronizar precios</div>
                    </div>
                </a>

                <button onclick="showSearch()" 
                        class="inline-flex items-center px-4 py-3 text-sm font-medium text-gray-700 bg-gray-50 border border-gray-200 rounded-lg hover:bg-gray-100 focus:ring-2 focus:ring-gray-500">
                    <svg class="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                    </svg>
                    <div>
                        <div class="font-medium">Buscar Configuración</div>
                        <div class="text-xs text-gray-600">Filtrar configuraciones</div>
                    </div>
                </button>
            </div>
        </div>
    </div>

    <!-- Settings Table -->
    <div class="col-span-full">
        <div class="bg-white border border-gray-200 rounded-lg shadow-sm">
            @if($settings->count() > 0)
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left text-gray-500">
                        <thead class="text-xs text-gray-700 bg-gray-50">
                            <tr>
                                <th scope="col" class="px-6 py-3 font-medium">Nombre</th>
                                <th scope="col" class="px-6 py-3 font-medium">Valor</th>
                                <th scope="col" class="px-6 py-3 font-medium">Última Modificación</th>
                                <th scope="col" class="px-6 py-3 font-medium">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($settings as $setting)
                                <tr class="bg-white border-b hover:bg-gray-50">
                                    <td class="px-6 py-4">
                                        <div class="flex items-center">
                                            <div class="flex-shrink-0">
                                                @if(str_contains($setting->key, 'email'))
                                                    <svg class="w-5 h-5 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 4.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                                                    </svg>
                                                @elseif(str_contains($setting->key, 'phone'))
                                                    <svg class="w-5 h-5 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"></path>
                                                    </svg>
                                                @elseif(str_contains($setting->key, 'google'))
                                                    <svg class="w-5 h-5 text-purple-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"></path>
                                                    </svg>
                                                @else
                                                    <svg class="w-5 h-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path>
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                    </svg>
                                                @endif
                                            </div>
                                            <div class="ml-3">
                                                <div class="font-medium text-gray-900">{{ $setting->name }}</div>
                                                <div class="text-xs text-gray-500">{{ $setting->key }}</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="max-w-xs">
                                            @if(strlen($setting->value) > 50)
                                                <span class="text-sm text-gray-900" title="{{ $setting->value }}">
                                                    {{ Str::limit($setting->value, 50) }}
                                                </span>
                                                <button onclick="showFullValue('{{ $setting->name }}', '{{ addslashes($setting->value) }}')" 
                                                        class="ml-1 text-xs text-blue-600 hover:text-blue-800">
                                                    Ver completo
                                                </button>
                                            @else
                                                <span class="text-sm text-gray-900">{{ $setting->value }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <span class="text-sm text-gray-500">
                                            {{ $setting->updated_at->format('d/m/Y H:i') }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-4">
                                        <a href="{{ route('settings.edit', $setting) }}"
                                           class="inline-flex items-center px-3 py-2 text-sm font-medium text-blue-700 bg-blue-50 border border-blue-200 rounded-lg hover:bg-blue-100 focus:ring-2 focus:ring-blue-500">
                                            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                            </svg>
                                            Editar
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <div class="flex items-center justify-between px-6 py-3 bg-white border-t border-gray-200">
                    <div class="flex items-center text-sm text-gray-700">
                        Mostrando {{ $settings->firstItem() }} a {{ $settings->lastItem() }} de {{ $settings->total() }} resultados
                    </div>
                    <div>
                        {{ $settings->links() }}
                    </div>
                </div>
            @else
                <div class="p-8 text-center">
                    <svg class="w-12 h-12 mx-auto text-gray-400 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                    </svg>
                    <h3 class="text-lg font-medium text-gray-900 mb-2">No hay configuraciones</h3>
                    <p class="text-gray-500">No se encontraron configuraciones del sistema.</p>
                </div>
            @endif
        </div>
    </div>
</div>

<!-- Full Value Modal -->
<div id="valueModal" class="fixed inset-0 z-50 hidden overflow-y-auto">
    <div class="flex items-center justify-center min-h-screen px-4 pt-4 pb-20 text-center sm:block sm:p-0">
        <div class="fixed inset-0 transition-opacity bg-gray-500 bg-opacity-75" onclick="closeValueModal()"></div>
        
        <div class="inline-block w-full max-w-2xl px-4 pt-5 pb-4 overflow-hidden text-left align-bottom transition-all transform bg-white rounded-lg shadow-xl sm:my-8 sm:align-middle sm:p-6">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-lg font-medium text-gray-900" id="valueModalTitle">Valor Completo</h3>
                <button onclick="closeValueModal()" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
            
            <div class="mb-4">
                <div class="p-3 bg-gray-50 border border-gray-200 rounded-lg">
                    <pre id="valueModalContent" class="text-sm text-gray-900 whitespace-pre-wrap"></pre>
                </div>
            </div>
            
            <div class="flex justify-end">
                <button onclick="closeValueModal()" class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 focus:ring-4 focus:ring-gray-200">
                    Cerrar
                </button>
            </div>
        </div>
    </div>
</div>

<script>
function showFullValue(name, value) {
    document.getElementById('valueModalTitle').textContent = name;
    document.getElementById('valueModalContent').textContent = value;
    document.getElementById('valueModal').classList.remove('hidden');
}

function closeValueModal() {
    document.getElementById('valueModal').classList.add('hidden');
}

function showSearch() {
    // This would integrate with your existing search component
    const searchInput = document.querySelector('input[type="search"]');
    if (searchInput) {
        searchInput.focus();
    }
}

function handleSyncSubmit() {
    const button = document.getElementById('syncButton');
    const icon = document.getElementById('syncIcon');
    const text = document.getElementById('syncText');
    
    button.disabled = true;
    icon.classList.add('animate-spin');
    text.textContent = 'Iniciando sincronización...';

    return true;
}

document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('inventory-sync-progress');
    if (!root) {
        return;
    }

    const button = document.getElementById('syncButton');
    const icon = document.getElementById('syncIcon');
    const text = document.getElementById('syncText');
    const statusUrl = root.dataset.statusUrl;
    const message = root.querySelector('[data-sync-message]');
    const errorMessage = root.querySelector('[data-sync-error]');
    const badge = root.querySelector('[data-sync-badge]');
    const count = root.querySelector('[data-sync-count]');
    const percent = root.querySelector('[data-sync-percent]');
    const bar = root.querySelector('[data-sync-bar]');

    function badgeClasses(status) {
        if (status === 'running' || status === 'queued') {
            return 'px-2.5 py-1 text-xs font-semibold rounded-full bg-blue-100 text-blue-800';
        }
        if (status === 'completed') {
            return 'px-2.5 py-1 text-xs font-semibold rounded-full bg-green-100 text-green-800';
        }
        if (status === 'completed_with_errors') {
            return 'px-2.5 py-1 text-xs font-semibold rounded-full bg-orange-100 text-orange-800';
        }
        if (status === 'error') {
            return 'px-2.5 py-1 text-xs font-semibold rounded-full bg-red-100 text-red-800';
        }
        if (status === 'skipped') {
            return 'px-2.5 py-1 text-xs font-semibold rounded-full bg-yellow-100 text-yellow-800';
        }

        return 'px-2.5 py-1 text-xs font-semibold rounded-full bg-gray-100 text-gray-700';
    }

    function render(data) {
        const status = data.status || 'idle';
        const active = status === 'running' || status === 'queued';
        const processed = Number(data.processed_bodegas || 0);
        const total = Number(data.total_bodegas || 0);
        const percentage = Number(data.percentage || 0);

        message.textContent = data.message || 'No hay sincronización activa.';
        if (errorMessage) {
            if ((status === 'error' || status === 'completed_with_errors') && data.error_message) {
                errorMessage.textContent = data.error_message;
                errorMessage.classList.remove('hidden');
            } else {
                errorMessage.textContent = '';
                errorMessage.classList.add('hidden');
            }
        }
        badge.textContent = status.toUpperCase();
        badge.className = badgeClasses(status);
        count.textContent = `${processed} / ${total} bodegas`;
        percent.textContent = `${percentage}%`;
        bar.style.width = `${percentage}%`;
        bar.className = `h-2 rounded-full transition-all duration-500 ${status === 'error' ? 'bg-red-600' : (status === 'completed' ? 'bg-green-600' : (status === 'completed_with_errors' ? 'bg-orange-600' : 'bg-orange-600'))}`;

        if (button && icon && text) {
            button.disabled = active;
            icon.classList.toggle('animate-spin', active);
            text.textContent = active ? 'Sincronizando...' : 'Sincronizar Inventario';
        }
    }

    async function fetchStatus() {
        try {
            const response = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
            if (response.ok) {
                render(await response.json());
            }
        } catch (error) {
            console.warn('No se pudo consultar el progreso de inventario.', error);
        }
    }

    fetchStatus();
    setInterval(fetchStatus, 3000);
});

function confirmProcessOrders() {
    const confirmed = confirm('⚠️ ATENCIÓN: Esta acción procesará TODOS los pedidos en espera creados en las últimas 24 horas, independientemente de su fecha de transmisión programada.\n\n¿Está seguro de que desea continuar?');
    
    if (confirmed) {
        const button = document.getElementById('processOrdersButton');
        button.disabled = true;
        button.innerHTML = '<svg class="w-4 h-4 mr-2 animate-spin" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg><span>Procesando...</span>';
    }
    
    return confirmed;
}

document.addEventListener('DOMContentLoaded', () => {
    const input = document.getElementById('force-date-city-filter');
    if (!input) {
        return;
    }
    input.addEventListener('input', () => {
        const needle = input.value.trim().toLowerCase();
        document.querySelectorAll('[data-force-city-row]').forEach((row) => {
            row.classList.toggle('hidden', needle !== '' && !row.textContent.toLowerCase().includes(needle));
        });
    });
});
</script>
@endsection