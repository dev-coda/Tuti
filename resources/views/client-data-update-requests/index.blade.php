@extends('layouts.admin')

@section('content')
<div class="p-4 bg-white border-b border-gray-200">
    <div class="flex flex-wrap items-start justify-between gap-4 mb-4">
        <div>
            <h1 class="text-xl font-semibold text-gray-900 sm:text-2xl">Actualización de datos</h1>
            <p class="mt-1 text-sm text-gray-500">Consulta las solicitudes, descarga el CSV y carga a Dynamics las que ya revisaste.</p>
        </div>
        <a href="{{ route('admin.client-data-update-requests.export', request()->query()) }}"
           id="export-csv-btn"
           class="inline-flex items-center px-4 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50">
            Descargar CSV
        </a>
    </div>
    <p class="mb-4 text-xs text-gray-500">Si marcas filas con el checkbox, el CSV incluye solo esas solicitudes. Si no hay selección, se exportan los resultados del filtro actual.</p>

    @if($errors->any())
        <div class="mb-4 p-3 text-sm text-red-800 bg-red-50 border border-red-200 rounded-lg">
            {{ $errors->first() }}
        </div>
    @endif

    <form method="GET" action="{{ route('admin.client-data-update-requests.index') }}" class="flex flex-wrap items-end gap-4">
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Buscar</label>
            <input type="text" name="q" value="{{ request('q') }}" placeholder="Documento, nombre o razón social"
                   class="border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Estado</label>
            <select name="status" class="border-gray-300 rounded-lg text-sm">
                <option value="">Todos</option>
                <option value="new" @selected(request('status') === 'new')>Nuevo</option>
                <option value="read" @selected(request('status') === 'read')>Leído</option>
                <option value="downloaded" @selected(request('status') === 'downloaded')>Descargado</option>
                <option value="loaded" @selected(request('status') === 'loaded')>Cargado a Dynamics</option>
                <option value="failed" @selected(request('status') === 'failed')>Error Dynamics</option>
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Desde</label>
            <input type="date" name="date_from" value="{{ request('date_from') }}" class="border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Hasta</label>
            <input type="date" name="date_to" value="{{ request('date_to') }}" class="border-gray-300 rounded-lg text-sm">
        </div>
        <button type="submit" class="px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-lg hover:bg-blue-700">Filtrar</button>
        <a href="{{ route('admin.client-data-update-requests.index') }}" class="px-4 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50">Limpiar</a>
    </form>
</div>

<form method="POST" action="{{ route('admin.client-data-update-requests.load') }}" id="dynamics-load-form">
    @csrf
    <div class="px-4 py-3 bg-gray-50 border-b border-gray-200 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-600">Selecciona hasta 25 solicitudes. Los campos vacíos no se pisan en Dynamics. Las que ya quedaron cargadas se omiten.</p>
        <button type="submit" class="px-4 py-2 bg-emerald-600 text-white text-sm font-medium rounded-lg hover:bg-emerald-700">
            Cargar a Dynamics
        </button>
    </div>

    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 bg-white">
            <thead class="bg-gray-100">
                <tr>
                    <th class="p-4 text-left">
                        <input type="checkbox" id="select-all-requests" class="rounded border-gray-300" aria-label="Seleccionar página">
                    </th>
                    <th class="p-4 text-xs text-left font-medium text-gray-500 uppercase">Acciones</th>
                    <th class="p-4 text-xs text-left font-medium text-gray-500 uppercase">Fecha</th>
                    <th class="p-4 text-xs text-left font-medium text-gray-500 uppercase">Documento</th>
                    <th class="p-4 text-xs text-left font-medium text-gray-500 uppercase">Cliente</th>
                    <th class="p-4 text-xs text-left font-medium text-gray-500 uppercase">Vendedor</th>
                    <th class="p-4 text-xs text-left font-medium text-gray-500 uppercase">Estado</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @forelse($requests as $requestEntry)
                    <tr class="hover:bg-gray-50">
                        <td class="p-4">
                            <input type="checkbox" name="ids[]" value="{{ $requestEntry->id }}" class="row-check rounded border-gray-300" aria-label="Seleccionar solicitud {{ $requestEntry->id }}">
                        </td>
                        <td class="p-4 text-sm">
                            <a href="{{ route('admin.client-data-update-requests.show', $requestEntry) }}" class="text-blue-600 hover:text-blue-800 font-medium">Ver</a>
                        </td>
                        <td class="p-4 text-sm text-gray-700">{{ $requestEntry->created_at->format('d/m/Y H:i') }}</td>
                        <td class="p-4 text-sm text-gray-900">{{ $requestEntry->document ?: '-' }}</td>
                        <td class="p-4 text-sm text-gray-900">{{ $requestEntry->business_name ?: $requestEntry->name ?: ($requestEntry->client->name ?? '-') }}</td>
                        <td class="p-4 text-sm text-gray-700">{{ $requestEntry->seller->name ?? '-' }}</td>
                        <td class="p-4 text-sm">
                            @php
                                $badge = match ($requestEntry->statusKey()) {
                                    'loaded' => 'bg-green-100 text-green-800',
                                    'failed' => 'bg-red-100 text-red-800',
                                    'downloaded' => 'bg-indigo-100 text-indigo-800',
                                    'read' => 'bg-gray-100 text-gray-700',
                                    default => 'bg-amber-100 text-amber-800',
                                };
                            @endphp
                            <span class="inline-flex px-2 py-1 text-xs font-medium rounded-full {{ $badge }}" @if($requestEntry->dynamics_message) title="{{ $requestEntry->dynamics_message }}" @endif>
                                {{ $requestEntry->statusLabel() }}
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="p-6 text-center text-sm text-gray-500">No hay solicitudes de actualización de datos.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</form>

<div class="mt-4">
    {{ $requests->links() }}
</div>

<script>
    document.getElementById('select-all-requests')?.addEventListener('change', function () {
        document.querySelectorAll('.row-check').forEach((checkbox) => {
            checkbox.checked = this.checked;
        });
    });

    document.getElementById('export-csv-btn')?.addEventListener('click', function (event) {
        const selected = Array.from(document.querySelectorAll('.row-check:checked')).map((checkbox) => checkbox.value);
        if (selected.length === 0) {
            return;
        }

        event.preventDefault();
        const url = new URL(@json(route('admin.client-data-update-requests.export')), window.location.origin);
        selected.forEach((id) => url.searchParams.append('ids[]', id));
        window.location.href = url.toString();
    });

    document.getElementById('dynamics-load-form')?.addEventListener('submit', function (event) {
        const selected = document.querySelectorAll('.row-check:checked').length;
        if (selected === 0) {
            event.preventDefault();
            alert('Selecciona al menos una solicitud.');
            return;
        }
        if (selected > 25) {
            event.preventDefault();
            alert('Puedes cargar hasta 25 solicitudes por vez.');
            return;
        }
        if (!confirm('Se enviarán ' + selected + ' solicitudes a Dynamics. ¿Continuar?')) {
            event.preventDefault();
        }
    });
</script>
@endsection
