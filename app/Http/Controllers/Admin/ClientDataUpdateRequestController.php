<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClientDataUpdateRequest;
use App\Services\ClientDataUpdateDynamicsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientDataUpdateRequestController extends Controller
{
    public const MAX_DYNAMICS_BATCH = 25;

    public function index(Request $request)
    {
        $requests = $this->filteredQuery($request)
            ->paginate()
            ->withQueryString();

        return view('client-data-update-requests.index', compact('requests'));
    }

    public function show(ClientDataUpdateRequest $clientDataUpdateRequest)
    {
        if (! $clientDataUpdateRequest->read_at) {
            $clientDataUpdateRequest->forceFill(['read_at' => now()])->save();
        }

        $clientDataUpdateRequest->load(['client.city', 'seller', 'zone', 'loadedBy']);

        return view('client-data-update-requests.show', [
            'updateRequest' => $clientDataUpdateRequest,
        ]);
    }

    public function export(Request $request): StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        $selectedIds = collect($request->input('ids', []))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $ids = $selectedIds->isNotEmpty()
            ? $selectedIds
            : $this->filteredQuery($request)->pluck('id');

        if ($ids->isEmpty()) {
            return redirect()
                ->route('admin.client-data-update-requests.index', $request->except('ids'))
                ->with('error', $selectedIds->isNotEmpty()
                    ? 'No hay solicitudes seleccionadas para descargar.'
                    : 'No hay solicitudes para descargar con esos filtros.');
        }

        ClientDataUpdateRequest::query()
            ->whereIn('id', $ids)
            ->whereNull('downloaded_at')
            ->update(['downloaded_at' => now()]);

        $filename = 'actualizacion_datos_'.now()->format('Y-m-d_His').'.csv';

        return response()->streamDownload(function () use ($ids) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'ID',
                'Fecha',
                'Documento',
                'Nombre',
                'Razon social',
                'Correo',
                'Telefono',
                'Celular',
                'WhatsApp',
                'Direccion',
                'Ciudad',
                'Zona',
                'Ruta',
                'Dia',
                'CustRuteroID',
                'Vendedor',
                'Notas',
                'Cambios',
                'Estado',
                'Mensaje Dynamics',
            ], ';');

            $entries = ClientDataUpdateRequest::query()
                ->with(['seller:id,name', 'zone:id,code'])
                ->whereIn('id', $ids)
                ->orderByDesc('id')
                ->get();

            foreach ($entries as $entry) {
                $changes = collect($entry->changedFields())
                    ->map(fn (array $change) => $change['label'].': '.($change['old'] ?: '-').' -> '.$change['new'])
                    ->implode(' | ');

                fputcsv($out, [
                    $entry->id,
                    $entry->created_at?->format('Y-m-d H:i:s'),
                    $entry->document,
                    $entry->name,
                    $entry->business_name,
                    $entry->email,
                    $entry->phone,
                    $entry->mobile_phone,
                    $entry->whatsapp,
                    $entry->address,
                    $entry->city_name,
                    $entry->zone_code,
                    $entry->route,
                    $entry->day,
                    $entry->zone?->code,
                    $entry->seller?->name,
                    $entry->seller_notes,
                    $changes,
                    $entry->statusLabel(),
                    $entry->dynamics_message,
                ], ';');
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function load(Request $request, ClientDataUpdateDynamicsService $dynamics)
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_DYNAMICS_BATCH],
            'ids.*' => ['integer', 'distinct', 'exists:client_data_update_requests,id'],
        ], [
            'ids.required' => 'Selecciona al menos una solicitud para cargar a Dynamics.',
            'ids.max' => 'Puedes cargar hasta '.self::MAX_DYNAMICS_BATCH.' solicitudes por vez.',
        ]);

        $entries = ClientDataUpdateRequest::query()
            ->with(['client.city.state', 'zone'])
            ->whereIn('id', $validated['ids'])
            ->orderBy('id')
            ->get();

        $loaded = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($entries as $entry) {
            if ($entry->dynamics_status === ClientDataUpdateRequest::DYNAMICS_LOADED) {
                $skipped++;

                continue;
            }

            $result = $dynamics->push($entry);
            $message = Str::limit($result['message'], 2000, '');

            if ($result['success']) {
                $localNote = $dynamics->applyToLocalClient($entry);
                if ($localNote) {
                    $message = Str::limit($message.' '.$localNote, 2000, '');
                }

                $entry->forceFill([
                    'dynamics_status' => ClientDataUpdateRequest::DYNAMICS_LOADED,
                    'dynamics_loaded_at' => now(),
                    'dynamics_message' => $message,
                    'dynamics_loaded_by' => $request->user()?->id,
                    'read_at' => $entry->read_at ?: now(),
                ])->save();
                $loaded++;

                continue;
            }

            $entry->forceFill([
                'dynamics_status' => ClientDataUpdateRequest::DYNAMICS_FAILED,
                'dynamics_message' => $message,
                'dynamics_loaded_by' => $request->user()?->id,
                'read_at' => $entry->read_at ?: now(),
            ])->save();
            $failed++;
        }

        $summary = "Carga a Dynamics finalizada. Actualizadas: {$loaded}. Con error: {$failed}. Omitidas porque ya estaban cargadas: {$skipped}.";

        return back()->with($failed > 0 && $loaded === 0 ? 'error' : 'success', $summary);
    }

    private function filteredQuery(Request $request): Builder
    {
        return ClientDataUpdateRequest::query()
            ->with(['client:id,name,document', 'seller:id,name', 'zone:id,address,code,zone,route'])
            ->when($request->filled('q'), function (Builder $query) use ($request) {
                $term = (string) $request->input('q');
                $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $query->where(function (Builder $sub) use ($term, $operator) {
                    $sub->where('document', 'like', "%{$term}%")
                        ->orWhere('name', $operator, "%{$term}%")
                        ->orWhere('business_name', $operator, "%{$term}%");
                });
            })
            ->when($request->filled('date_from'), function (Builder $query) use ($request) {
                $query->whereDate('created_at', '>=', (string) $request->input('date_from'));
            })
            ->when($request->filled('date_to'), function (Builder $query) use ($request) {
                $query->whereDate('created_at', '<=', (string) $request->input('date_to'));
            })
            ->when($request->filled('status'), function (Builder $query) use ($request) {
                match ((string) $request->input('status')) {
                    'new' => $query->whereNull('read_at')->whereNull('dynamics_status'),
                    'read' => $query->whereNotNull('read_at')->whereNull('downloaded_at')->whereNull('dynamics_status'),
                    'downloaded' => $query->whereNotNull('downloaded_at')->whereNull('dynamics_status'),
                    'loaded' => $query->where('dynamics_status', ClientDataUpdateRequest::DYNAMICS_LOADED),
                    'failed' => $query->where('dynamics_status', ClientDataUpdateRequest::DYNAMICS_FAILED),
                    default => null,
                };
            })
            ->orderByDesc('id');
    }
}
