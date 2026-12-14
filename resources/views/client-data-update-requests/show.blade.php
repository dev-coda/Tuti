@extends('layouts.admin')

@section('content')
<div class="p-4">
    <a href="{{ route('admin.client-data-update-requests.index') }}" class="inline-flex items-center text-sm text-gray-600 hover:text-gray-900 mb-4">
        ← Volver a Actualización de datos
    </a>

    <div class="bg-white border border-gray-200 rounded-xl shadow-sm p-6 max-w-4xl">
        <div class="flex items-center justify-between mb-6">
            <h1 class="text-xl font-semibold text-gray-900">Solicitud #{{ $updateRequest->id }}</h1>
            <span class="text-sm text-gray-500">{{ $updateRequest->created_at->format('d/m/Y H:i') }}</span>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm mb-6">
            <div>
                <p class="text-gray-500">Vendedor</p>
                <p class="font-medium text-gray-900">{{ $updateRequest->seller->name ?? '-' }}</p>
            </div>
            <div>
                <p class="text-gray-500">Estado</p>
                <p class="font-medium text-gray-900">{{ $updateRequest->statusLabel() }}</p>
            </div>
            <div>
                <p class="text-gray-500">CustRuteroID</p>
                <p class="font-medium text-gray-900">{{ $updateRequest->zone?->code ?: '-' }}</p>
            </div>
            <div>
                <p class="text-gray-500">Carga a Dynamics</p>
                <p class="font-medium text-gray-900">
                    {{ $updateRequest->dynamics_loaded_at ? $updateRequest->dynamics_loaded_at->format('d/m/Y H:i') : 'Pendiente' }}
                </p>
                @if($updateRequest->loadedBy)
                    <p class="text-xs text-gray-500">Por {{ $updateRequest->loadedBy->name }}</p>
                @endif
            </div>
        </div>

        @if($updateRequest->dynamics_message)
            <div class="mb-6 p-4 rounded-lg text-sm {{ $updateRequest->dynamics_status === \App\Models\ClientDataUpdateRequest::DYNAMICS_LOADED ? 'bg-green-50 border border-green-200 text-green-900' : 'bg-red-50 border border-red-200 text-red-900' }}">
                {{ $updateRequest->dynamics_message }}
            </div>
        @endif

        @if($updateRequest->dynamics_status !== \App\Models\ClientDataUpdateRequest::DYNAMICS_LOADED)
            <form method="POST" action="{{ route('admin.client-data-update-requests.load') }}" class="mb-6" onsubmit="return confirm('Se enviará esta solicitud a Dynamics. ¿Continuar?')">
                @csrf
                <input type="hidden" name="ids[]" value="{{ $updateRequest->id }}">
                <button type="submit" class="px-4 py-2 bg-emerald-600 text-white text-sm font-medium rounded-lg hover:bg-emerald-700">
                    Cargar esta solicitud a Dynamics
                </button>
            </form>
        @endif

        <h2 class="text-lg font-semibold text-gray-900 mb-3">Datos solicitados</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
            <div><p class="text-gray-500">Cédula o NIT</p><p class="font-medium text-gray-900">{{ $updateRequest->document ?: '-' }}</p></div>
            <div><p class="text-gray-500">Razón social</p><p class="font-medium text-gray-900">{{ $updateRequest->business_name ?: '-' }}</p></div>
            <div><p class="text-gray-500">Responsable del establecimiento</p><p class="font-medium text-gray-900">{{ $updateRequest->name ?: '-' }}</p></div>
            <div><p class="text-gray-500">Correo</p><p class="font-medium text-gray-900">{{ $updateRequest->email ?: '-' }}</p></div>
            <div><p class="text-gray-500">Teléfono</p><p class="font-medium text-gray-900">{{ $updateRequest->phone ?: '-' }}</p></div>
            <div><p class="text-gray-500">Celular</p><p class="font-medium text-gray-900">{{ $updateRequest->mobile_phone ?: '-' }}</p></div>
            <div><p class="text-gray-500">WhatsApp</p><p class="font-medium text-gray-900">{{ $updateRequest->whatsapp ?: '-' }}</p></div>
            <div><p class="text-gray-500">Ciudad</p><p class="font-medium text-gray-900">{{ $updateRequest->city_name ?: '-' }}</p></div>
            <div class="md:col-span-2"><p class="text-gray-500">Dirección</p><p class="font-medium text-gray-900">{{ $updateRequest->address ?: '-' }}</p></div>
            <div><p class="text-gray-500">Zona</p><p class="font-medium text-gray-900">{{ $updateRequest->zone_code ?: '-' }}</p></div>
            <div><p class="text-gray-500">Ruta</p><p class="font-medium text-gray-900">{{ $updateRequest->route ?: '-' }}</p></div>
            <div><p class="text-gray-500">Día de visita</p><p class="font-medium text-gray-900">{{ $updateRequest->day ?: '-' }}</p></div>
        </div>

        @if($updateRequest->seller_notes)
            <div class="mt-6">
                <p class="text-gray-500 text-sm">Notas del vendedor</p>
                <div class="mt-1 p-4 rounded-lg bg-gray-50 border border-gray-200 text-sm text-gray-800 whitespace-pre-line">{{ $updateRequest->seller_notes }}</div>
            </div>
        @endif

        @if(!empty($updateRequest->previous_data))
            <div class="mt-6">
                <h2 class="text-lg font-semibold text-gray-900 mb-3">Datos anteriores</h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                    @foreach($updateRequest->previous_data as $field => $value)
                        <div>
                            <p class="text-gray-500">{{ ucfirst(str_replace('_', ' ', $field)) }}</p>
                            <p class="font-medium text-gray-900">{{ $value ?: '-' }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
