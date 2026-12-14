<?php

namespace App\Jobs;

use App\Models\InventorySyncLog;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\Setting;
use App\Models\ZoneWarehouse;
use App\Services\MicrosoftTokenService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncProductInventory implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const HOURLY_RETRY_SECONDS = 3600;

    public const SOAP_ATTEMPTS = 3;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 600; // Increased to 10 minutes for large syncs

    /**
     * Immediate + 1 min + 5 min + 1 hour when the whole job throws.
     *
     * @var int
     */
    public $tries = 4;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var array<int, int>
     */
    public $backoff = [60, 300, self::HOURLY_RETRY_SECONDS];

    /**
     * @param  array<int, string>|null  $bodegaCodes  Limit the run to these bodegas (hourly retry of failures).
     * @param  int  $delayedRetryAttempt  0 = nightly/manual run; 1 = already the 1-hour follow-up.
     */
    public function __construct(
        public readonly ?array $bodegaCodes = null,
        public readonly int $delayedRetryAttempt = 0,
    ) {
        // Force Redis queue connection for async processing with Horizon
        // This ensures the job runs async even if default queue is 'sync'
        $this->onConnection('redis');
        $this->onQueue('inventory');
    }

    public function handle(): void
    {
        Log::info('=== INVENTORY SYNC JOB STARTED ===', [
            'timestamp' => now()->toDateTimeString(),
            'job_id' => $this->job ? $this->job->getJobId() : 'N/A',
        ]);

        $bodegas = collect();
        $processedBodegas = 0;

        // Respect inventory enabled setting
        $inventoryEnabled = Setting::getByKeyWithDefault('inventory_enabled', '1');
        if (! ($inventoryEnabled === '1' || $inventoryEnabled === 1 || $inventoryEnabled === true)) {
            Log::info('Inventory sync skipped - inventory is disabled');
            $this->updateSyncProgress('skipped', 'Inventario deshabilitado; sincronización omitida.');

            return;
        }

        $tokenSetting = Setting::where('key', 'microsoft_token')->first();
        if (! $tokenSetting) {
            Log::warning('Inventory sync failed - Missing microsoft_token setting.');
            $this->logToDatabase(null, 'error', 'Missing microsoft_token setting');
            $this->updateSyncProgress('error', 'Falta la configuración microsoft_token.');
            $this->scheduleHourlyRetry($this->configuredBodegaCodes()->all());

            return;
        }

        if (blank($tokenSetting->value)) {
            try {
                Log::info('Microsoft token empty, refreshing before inventory sync...');
                MicrosoftTokenService::refresh();
                $tokenSetting = Setting::where('key', 'microsoft_token')->first();
            } catch (\Throwable $e) {
                Log::error('Inventory sync failed - Token refresh error: '.$e->getMessage());
                $this->logToDatabase(null, 'error', $e->getMessage());
                $this->updateSyncProgress('error', 'No se pudo renovar el token de Microsoft.', null, 0, 0, $e->getMessage());
                $this->scheduleHourlyRetry($this->configuredBodegaCodes()->all());

                return;
            }
        }

        if (! $tokenSetting || blank($tokenSetting->value)) {
            Log::error('Inventory sync failed - microsoft_token setting is empty');
            $this->logToDatabase(null, 'error', 'microsoft_token setting is empty');
            $this->updateSyncProgress('error', 'Falta el valor de microsoft_token. Ejecute php artisan app:get-token.');
            $this->scheduleHourlyRetry($this->configuredBodegaCodes()->all());

            return;
        }

        Log::info('Using stored Microsoft token for inventory sync', [
            'token_updated_at' => $tokenSetting->updated_at->toDateTimeString(),
            'minutes_since_update' => $tokenSetting->updated_at->diffInMinutes(now()),
        ]);

        $token = $tokenSetting->value;

        $bodegas = $this->resolveBodegas();
        if ($bodegas->isEmpty()) {
            Log::warning('Inventory sync failed - No bodegas found for inventory sync');
            $this->logToDatabase(null, 'error', 'No bodegas configured in zone_warehouses table');
            $this->updateSyncProgress('error', 'No hay bodegas configuradas para sincronizar.');

            return;
        }

        $this->updateSyncProgress('running', 'Sincronización iniciada.', null, 0, $bodegas->count());

        Log::info('Starting inventory sync for bodegas', [
            'bodegas' => $bodegas->toArray(),
            'count' => $bodegas->count(),
            'delayed_retry_attempt' => $this->delayedRetryAttempt,
        ]);

        $failedBodegas = [];

        foreach ($bodegas as $bodega) {
            $this->updateSyncProgress('running', "Procesando bodega {$bodega}.", (string) $bodega, $processedBodegas, $bodegas->count());
            Log::info("Processing bodega: {$bodega}");

            $fetch = $this->fetchBodegaSoap((string) $bodega, $token);
            if (! $fetch['ok']) {
                $errorMsg = $fetch['error'];
                Log::error("Inventory sync error for bodega {$bodega}: {$errorMsg}", [
                    'response_body' => substr((string) ($fetch['body'] ?? ''), 0, 1000),
                    'soap_attempts' => self::SOAP_ATTEMPTS,
                ]);

                $this->logToDatabase($bodega, 'error', $errorMsg, null, $fetch['body'] ?? null);
                $failedBodegas[] = (string) $bodega;
                $processedBodegas++;
                $this->updateSyncProgress('running', "Error en bodega {$bodega} tras reintentos; continuando.", (string) $bodega, $processedBodegas, $bodegas->count(), $errorMsg);

                continue;
            }

            $xml = $fetch['xml'];
            $responseBody = $fetch['body'];
            Log::info("SOAP XML parsed successfully for bodega {$bodega}");

            $items = $xml->sBody->obtenerExistenciaDeInventarioEspecificaResponse->result->aobtenerExistenciaDeInventarioEspecificaResult->aListItemExists ?? [];
            $debugSkus = $this->debugSkus();

            // Aggregate totals per SKU for this bodega, excluding specific WMS locations
            $aggregatedBySku = [];
            $excludedByLocation = [];
            $itemCount = is_array($items) || $items instanceof \Traversable ? count($items) : 0;

            Log::info("Found {$itemCount} inventory items in SOAP response for bodega {$bodega}");

            if (empty($items)) {
                Log::info("No inventory items found for bodega {$bodega} - this may indicate all products should be set to 0");
                $this->logToDatabase($bodega, 'warning', 'No inventory items in SOAP response', [
                    'skus_received' => 0,
                    'products_updated' => 0,
                    'products_set_to_zero' => 0,
                ], $responseBody);

                continue;
            }

            foreach ($items as $item) {
                $sku = trim((string) ($item->aItemId ?? ''));
                if ($sku === '') {
                    continue;
                }

                $wmsLocation = strtoupper(trim((string) ($item->aWMSLocation ?? $item->awMSLocation ?? $item->aWmsLocation ?? '')));
                if ($wmsLocation === 'EMPAQUE' || $wmsLocation === 'SALIDA') {
                    $normalizedSku = $this->normalizeSku($sku);
                    $excludedByLocation[$normalizedSku] ??= [];
                    $excludedByLocation[$normalizedSku][] = $wmsLocation;
                    // Skip excluded locations
                    continue;
                }

                $avail = (int) ((string) ($item->aAvailPhysical ?? '0'));
                $phys = (int) ((string) ($item->aPhysicalInvent ?? '0'));
                $resv = (int) ((string) ($item->aReservPhysical ?? '0'));

                if (! isset($aggregatedBySku[$sku])) {
                    $aggregatedBySku[$sku] = [
                        'available' => 0,
                        'physical' => 0,
                        'reserved' => 0,
                    ];
                }

                $aggregatedBySku[$sku]['available'] += $avail;
                $aggregatedBySku[$sku]['physical'] += $phys;
                $aggregatedBySku[$sku]['reserved'] += $resv;
            }

            if (empty($aggregatedBySku)) {
                Log::info("No valid inventory data to sync for bodega {$bodega}");

                continue;
            }

            DB::beginTransaction();
            try {
                // Track which product IDs were updated for THIS specific bodega
                $updatedProductIdsForBodega = [];
                $updatedVariationKeysForBodega = [];
                $matchedProductSkus = [];
                $matchedVariationSkus = [];
                $unmatchedResponseSkus = [];
                $skippedVariableParentSkus = [];

                foreach ($aggregatedBySku as $sku => $totals) {
                    $normalizedSku = $this->normalizeSku($sku);
                    // Simple products always sync to a null variation_item_id row.
                    // Variable parents with per-option SKUs are placeholders and stay skipped.
                    // Variable parents with NO variation SKUs share one pool from the parent SKU.
                    $products = Product::query()
                        ->matchingSku($sku)
                        ->whereNull('variation_id')
                        ->whereDoesntHave('items')
                        ->get();

                    $sharedPoolParents = Product::query()
                        ->matchingSku($sku)
                        ->where(function ($query) {
                            $query->whereNotNull('variation_id')
                                ->orWhereHas('items');
                        })
                        ->whereDoesntHave('items', function ($query) {
                            $query->whereNotNull('product_item_variation.sku')
                                ->where('product_item_variation.sku', '!=', '');
                        })
                        ->get();

                    $dummyVariableParents = Product::query()
                        ->matchingSku($sku)
                        ->where(function ($query) {
                            $query->whereNotNull('variation_id')
                                ->orWhereHas('items');
                        })
                        ->whereHas('items', function ($query) {
                            $query->whereNotNull('product_item_variation.sku')
                                ->where('product_item_variation.sku', '!=', '');
                        })
                        ->get();
                    if ($dummyVariableParents->isNotEmpty()) {
                        $skippedVariableParentSkus[$normalizedSku] = $dummyVariableParents
                            ->pluck('id')
                            ->map(fn ($id) => (int) $id)
                            ->all();
                    }

                    // Update inventory for each product with the same SKU
                    foreach ($products->merge($sharedPoolParents) as $product) {
                        ProductInventory::updateOrCreate([
                            'product_id' => $product->id,
                            'variation_item_id' => null,
                            'bodega_code' => $bodega,
                        ], [
                            'source_sku' => $sku,
                            'available' => (int) ($totals['available'] ?? 0),
                            'physical' => (int) ($totals['physical'] ?? 0),
                            'reserved' => (int) ($totals['reserved'] ?? 0),
                        ]);

                        // Track that this product was updated for THIS bodega
                        $updatedProductIdsForBodega[] = $product->id;
                        $matchedProductSkus[$normalizedSku] = true;
                    }

                    // Variable catalog products store the Dynamics SKU on the variation pivot.
                    // Sync those rows directly on the parent product plus variation item.
                    $variationRows = DB::table('product_item_variation')
                        ->join('products', 'product_item_variation.product_id', '=', 'products.id')
                        ->whereRaw('UPPER(TRIM(product_item_variation.sku)) = ?', [mb_strtoupper(trim($sku))])
                        ->where(function ($query) {
                            $query->where('products.inventory_opt_out', false)
                                ->orWhereNull('products.inventory_opt_out');
                        })
                        ->select('product_item_variation.product_id', 'product_item_variation.variation_item_id')
                        ->get();

                    if (Schema::hasTable('product_variations')) {
                        $legacyVariationRows = DB::table('product_variations')
                            ->join('products', 'product_variations.product_id', '=', 'products.id')
                            ->whereRaw('UPPER(TRIM(product_variations.sku)) = ?', [mb_strtoupper(trim($sku))])
                            ->where(function ($query) {
                                $query->where('products.inventory_opt_out', false)
                                    ->orWhereNull('products.inventory_opt_out');
                            })
                            ->select('product_variations.product_id', 'product_variations.variation_items_id as variation_item_id')
                            ->get();

                        $variationRows = $variationRows
                            ->merge($legacyVariationRows)
                            ->filter(fn ($row) => ! empty($row->variation_item_id))
                            ->unique(fn ($row) => ((int) $row->product_id).':'.((int) $row->variation_item_id))
                            ->values();
                    }

                    foreach ($variationRows as $variationRow) {
                        ProductInventory::updateOrCreate([
                            'product_id' => (int) $variationRow->product_id,
                            'variation_item_id' => (int) $variationRow->variation_item_id,
                            'bodega_code' => $bodega,
                        ], [
                            'source_sku' => $sku,
                            'available' => (int) ($totals['available'] ?? 0),
                            'physical' => (int) ($totals['physical'] ?? 0),
                            'reserved' => (int) ($totals['reserved'] ?? 0),
                        ]);

                        $updatedVariationKeysForBodega[] = ((int) $variationRow->product_id).':'.((int) $variationRow->variation_item_id);
                        $matchedVariationSkus[$normalizedSku] = true;
                    }

                    if ($products->isEmpty() && $variationRows->isEmpty()) {
                        $unmatchedResponseSkus[] = $sku;
                    }
                }

                // Now set inventory to 0 for products NOT in this bodega's SOAP response
                // Only for products that have inventory management enabled
                $managedProducts = Product::where(function ($query) {
                    $query->where('inventory_opt_out', false)
                        ->orWhereNull('inventory_opt_out');
                })
                    ->whereNull('variation_id')
                    ->whereDoesntHave('items')
                    ->get();

                // Only purge parent-level (null variation) rows when the product has at
                // least one variation pivot SKU — those products use per-option inventory.
                // Shared-pool parents (no variation SKUs) keep the null row for PDP/cart.
                $parentIdsWithConfiguredVariationSkus = DB::table('product_item_variation')
                    ->whereNotNull('sku')
                    ->where('sku', '!=', '')
                    ->distinct()
                    ->pluck('product_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if (Schema::hasTable('product_variations')) {
                    $legacyParentIds = DB::table('product_variations')
                        ->whereNotNull('sku')
                        ->where('sku', '!=', '')
                        ->distinct()
                        ->pluck('product_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                    $parentIdsWithConfiguredVariationSkus = array_values(array_unique(array_merge(
                        $parentIdsWithConfiguredVariationSkus,
                        $legacyParentIds
                    )));
                }

                $removedVariableParentInventoryRows = 0;
                if ($parentIdsWithConfiguredVariationSkus !== []) {
                    $removedVariableParentInventoryRows = ProductInventory::query()
                        ->where('bodega_code', $bodega)
                        ->whereNull('variation_item_id')
                        ->whereIn('product_id', $parentIdsWithConfiguredVariationSkus)
                        ->delete();
                }

                $setToZeroCount = 0;
                foreach ($managedProducts as $product) {
                    // If this product was NOT in the SOAP response for this bodega, set to 0
                    if (! in_array($product->id, $updatedProductIdsForBodega)) {
                        ProductInventory::updateOrCreate([
                            'product_id' => $product->id,
                            'variation_item_id' => null,
                            'bodega_code' => $bodega,
                        ], [
                            'available' => 0,
                            'physical' => 0,
                            'reserved' => 0,
                        ]);
                        $setToZeroCount++;
                    }
                }

                $variationRowsToZero = DB::table('product_item_variation')
                    ->join('products', 'product_item_variation.product_id', '=', 'products.id')
                    ->whereNotNull('product_item_variation.sku')
                    ->where('product_item_variation.sku', '!=', '')
                    ->where(function ($query) {
                        $query->where('products.inventory_opt_out', false)
                            ->orWhereNull('products.inventory_opt_out');
                    })
                    ->select('product_item_variation.product_id', 'product_item_variation.variation_item_id', 'product_item_variation.sku')
                    ->get();

                if (Schema::hasTable('product_variations')) {
                    $legacyVariationRowsToZero = DB::table('product_variations')
                        ->join('products', 'product_variations.product_id', '=', 'products.id')
                        ->whereNotNull('product_variations.sku')
                        ->where('product_variations.sku', '!=', '')
                        ->where(function ($query) {
                            $query->where('products.inventory_opt_out', false)
                                ->orWhereNull('products.inventory_opt_out');
                        })
                        ->select('product_variations.product_id', 'product_variations.variation_items_id as variation_item_id', 'product_variations.sku')
                        ->get();

                    $variationRowsToZero = $variationRowsToZero
                        ->merge($legacyVariationRowsToZero)
                        ->filter(fn ($row) => ! empty($row->variation_item_id))
                        ->unique(fn ($row) => ((int) $row->product_id).':'.((int) $row->variation_item_id))
                        ->values();
                }

                foreach ($variationRowsToZero as $variationRow) {
                    $variationKey = ((int) $variationRow->product_id).':'.((int) $variationRow->variation_item_id);
                    if (in_array($variationKey, $updatedVariationKeysForBodega, true)) {
                        continue;
                    }

                    ProductInventory::updateOrCreate([
                        'product_id' => (int) $variationRow->product_id,
                        'variation_item_id' => (int) $variationRow->variation_item_id,
                        'bodega_code' => $bodega,
                    ], [
                        'source_sku' => trim((string) $variationRow->sku),
                        'available' => 0,
                        'physical' => 0,
                        'reserved' => 0,
                    ]);
                    $setToZeroCount++;
                }

                Log::info("Inventory sync completed for bodega {$bodega}", [
                    'bodega' => $bodega,
                    'skus_received' => count($aggregatedBySku),
                    'products_updated' => count($updatedProductIdsForBodega) + count($updatedVariationKeysForBodega),
                    'products_set_to_zero' => $setToZeroCount,
                    'total_managed_products' => $managedProducts->count(),
                    'variable_parent_inventory_rows_removed' => $removedVariableParentInventoryRows,
                ]);

                $configuredVariationSkus = $this->configuredVariationSkus();
                $responseSkuKeys = collect(array_keys($aggregatedBySku))
                    ->map(fn (string $sku) => $this->normalizeSku($sku))
                    ->filter()
                    ->values()
                    ->all();
                $responseSkuLookup = array_fill_keys($responseSkuKeys, true);
                $missingConfiguredVariationSkus = collect(array_keys($configuredVariationSkus))
                    ->reject(fn (string $sku) => isset($responseSkuLookup[$sku]) || isset($excludedByLocation[$sku]))
                    ->values()
                    ->take(50)
                    ->all();

                Log::info("Inventory variation sync diagnostics for bodega {$bodega}", [
                    'bodega' => $bodega,
                    'configured_variation_skus' => count($configuredVariationSkus),
                    'variation_skus_matched_from_response' => count($matchedVariationSkus),
                    'response_skus_without_product_or_variation_match_count' => count($unmatchedResponseSkus),
                    'response_skus_without_product_or_variation_match_sample' => array_slice($unmatchedResponseSkus, 0, 50),
                    'skipped_variable_parent_skus' => $skippedVariableParentSkus,
                    'configured_variation_skus_missing_from_response_sample' => $missingConfiguredVariationSkus,
                    'excluded_by_location_sample' => array_slice($excludedByLocation, 0, 50, true),
                    'debug_skus' => $this->buildDebugSkuReport(
                        debugSkus: $debugSkus,
                        aggregatedBySku: $aggregatedBySku,
                        excludedByLocation: $excludedByLocation,
                        configuredVariationSkus: $configuredVariationSkus,
                        matchedProductSkus: $matchedProductSkus,
                        matchedVariationSkus: $matchedVariationSkus,
                        skippedVariableParentSkus: $skippedVariableParentSkus
                    ),
                ]);

                // Store sync log with full SOAP response
                $this->logToDatabase($bodega, 'success', null, [
                    'skus_received' => count($aggregatedBySku),
                    'products_updated' => count($updatedProductIdsForBodega) + count($updatedVariationKeysForBodega),
                    'products_set_to_zero' => $setToZeroCount,
                    'skus_in_response' => array_keys($aggregatedBySku),
                ], $responseBody);

                DB::commit();
                $processedBodegas++;
                $this->updateSyncProgress('running', "Bodega {$bodega} completada.", (string) $bodega, $processedBodegas, $bodegas->count());
            } catch (Exception $e) {
                DB::rollBack();
                $errorMsg = 'Database error during inventory update: '.$e->getMessage();
                Log::error("Inventory sync error for bodega {$bodega}: {$errorMsg}", [
                    'trace' => $e->getTraceAsString(),
                ]);

                $this->logToDatabase($bodega, 'error', $errorMsg);
                $failedBodegas[] = (string) $bodega;
                $processedBodegas++;
                $this->updateSyncProgress('running', "Error guardando bodega {$bodega}; continuando.", (string) $bodega, $processedBodegas, $bodegas->count(), $errorMsg);
            }
        }

        $this->scheduleHourlyRetry($failedBodegas);

        $failedUnique = array_values(array_unique($failedBodegas));
        $completionStatus = $failedUnique === [] ? 'completed' : 'completed_with_errors';
        $completionMessage = $failedUnique === []
            ? 'Sincronización completada.'
            : ('Sincronización terminada con errores en: '.implode(', ', $failedUnique)
                .($this->delayedRetryAttempt >= 1 ? '.' : '. Reintento programado en 1 hora.'));

        // Update last sync timestamp setting
        try {
            Setting::updateOrCreate(
                ['key' => 'inventory_last_synced_at'],
                ['name' => 'Inventario - última sincronización', 'value' => now()->toDateTimeString(), 'show' => true]
            );
            Log::info('=== INVENTORY SYNC JOB COMPLETED ===', [
                'timestamp' => now()->toDateTimeString(),
                'failed_bodegas' => $failedUnique,
            ]);
            $this->updateSyncProgress(
                $completionStatus,
                $completionMessage,
                null,
                $processedBodegas,
                $bodegas->count(),
                $failedUnique === [] ? null : $completionMessage,
                now()->toDateTimeString(),
                $failedUnique
            );
        } catch (Exception $e) {
            Log::error('Failed to update inventory sync timestamp: '.$e->getMessage());
            $this->updateSyncProgress('error', 'Sincronización terminó, pero no se pudo guardar la fecha final: '.$e->getMessage(), null, $processedBodegas, $bodegas->count(), $e->getMessage(), null, $failedUnique);
        }
    }

    /**
     * After all queue attempts are exhausted, still retry failed bodegas in one hour.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('Inventory sync job failed permanently', [
            'error' => $exception?->getMessage(),
            'bodega_codes' => $this->bodegaCodes,
            'delayed_retry_attempt' => $this->delayedRetryAttempt,
        ]);

        $this->scheduleHourlyRetry($this->resolveBodegas()->all() ?: $this->configuredBodegaCodes()->all());
    }

    /**
     * Helper method to log sync results to database (with error handling)
     */
    private function logToDatabase(?string $bodega, string $status, ?string $errorMessage = null, ?array $stats = null, ?string $soapResponse = null): void
    {
        try {
            InventorySyncLog::create([
                'bodega_code' => $bodega ?? 'GENERAL',
                'skus_received' => $stats['skus_received'] ?? 0,
                'products_updated' => $stats['products_updated'] ?? 0,
                'products_set_to_zero' => $stats['products_set_to_zero'] ?? 0,
                'skus_in_response' => $stats['skus_in_response'] ?? null,
                'soap_response' => $soapResponse,
                'status' => $status,
                'error_message' => $errorMessage,
            ]);
        } catch (Exception $e) {
            // If DB logging fails (e.g., table doesn't exist), log to file instead
            Log::warning('Could not write to inventory_sync_logs table: '.$e->getMessage());
            Log::info('Inventory sync log (DB write failed)', [
                'bodega_code' => $bodega,
                'status' => $status,
                'error_message' => $errorMessage,
                'skus_received' => $stats['skus_received'] ?? 0,
                'products_updated' => $stats['products_updated'] ?? 0,
            ]);
        }
    }

    private function updateSyncProgress(
        string $status,
        string $message,
        ?string $currentBodega = null,
        ?int $processedBodegas = null,
        ?int $totalBodegas = null,
        ?string $errorMessage = null,
        ?string $finishedAt = null,
        array $failedBodegas = []
    ): void {
        $processed = max(0, (int) ($processedBodegas ?? 0));
        $total = max(0, (int) ($totalBodegas ?? 0));
        $percentage = $total > 0 ? min(100, (int) floor(($processed / $total) * 100)) : 0;

        $payload = [
            'status' => $status,
            'message' => $message,
            'current_bodega' => $currentBodega,
            'processed_bodegas' => $processed,
            'total_bodegas' => $total,
            'percentage' => $status === 'completed' ? 100 : $percentage,
            'error_message' => $errorMessage,
            'failed_bodegas' => $failedBodegas,
            'started_at' => data_get($this->currentSyncProgress(), 'started_at') ?? now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'finished_at' => $finishedAt,
        ];

        Setting::updateOrCreate(
            ['key' => 'inventory_sync_progress'],
            ['name' => 'Inventario - progreso de sincronización', 'value' => json_encode($payload), 'show' => false]
        );
    }

    private function currentSyncProgress(): array
    {
        $raw = Setting::getByKey('inventory_sync_progress');
        if (! $raw) {
            return [];
        }

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Fetch inventory SOAP for one bodega, retrying transient HTTP/XML failures.
     *
     * @return array{ok: true, xml: \SimpleXMLElement, body: string}|array{ok: false, error: string, body: ?string}
     */
    private function fetchBodegaSoap(string $bodega, string $token): array
    {
        $lastError = 'Unknown SOAP error';
        $lastBody = null;
        $body = $this->buildSoapBody($bodega);
        $url = config('microsoft.resource').'/soap/services/DIITDWSSalesForceGroup';

        for ($attempt = 1; $attempt <= self::SOAP_ATTEMPTS; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'Content-Type' => 'text/xml;charset=UTF-8',
                    'SOAPAction' => 'http://tempuri.org/DWSSalesForce/obtenerExistenciaDeInventarioEspecifica',
                    'Authorization' => "Bearer {$token}",
                ])->timeout(30)->send('POST', $url, [
                    'body' => $body,
                ]);

                $lastBody = $response->body();

                Log::info("SOAP response received for bodega {$bodega}", [
                    'status' => $response->status(),
                    'body_length' => strlen($lastBody),
                    'attempt' => $attempt,
                ]);

                if (! $response->successful()) {
                    $lastError = "HTTP request failed with status {$response->status()}";
                    $this->pauseBetweenSoapAttempts($attempt);

                    continue;
                }

                $xmlString = preg_replace('/<(\/)?(s|a):/', '<$1$2', $lastBody);
                $xml = @simplexml_load_string($xmlString);
                if (! $xml) {
                    $lastError = 'Failed to parse SOAP XML response';
                    $this->pauseBetweenSoapAttempts($attempt);

                    continue;
                }

                return ['ok' => true, 'xml' => $xml, 'body' => $lastBody];
            } catch (Exception $e) {
                $lastError = 'HTTP/Connection error: '.$e->getMessage();
                Log::warning("Inventory SOAP attempt {$attempt} failed for bodega {$bodega}", [
                    'error' => $e->getMessage(),
                ]);
                $this->pauseBetweenSoapAttempts($attempt);
            }
        }

        return ['ok' => false, 'error' => $lastError, 'body' => $lastBody];
    }

    private function pauseBetweenSoapAttempts(int $attempt): void
    {
        if ($attempt >= self::SOAP_ATTEMPTS || app()->environment('testing')) {
            return;
        }

        sleep(2 * $attempt);
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function resolveBodegas()
    {
        $query = ZoneWarehouse::query()->select('bodega_code')->distinct()->orderBy('bodega_code');

        if (is_array($this->bodegaCodes) && $this->bodegaCodes !== []) {
            $query->whereIn('bodega_code', $this->bodegaCodes);
        }

        return $query->pluck('bodega_code');
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function configuredBodegaCodes()
    {
        return ZoneWarehouse::query()->select('bodega_code')->distinct()->orderBy('bodega_code')->pluck('bodega_code');
    }

    /**
     * Queue a follow-up job one hour later for bodegas that still failed.
     *
     * @param  array<int, string>  $bodegaCodes
     */
    private function scheduleHourlyRetry(array $bodegaCodes): void
    {
        if ($this->delayedRetryAttempt >= 1) {
            return;
        }

        $codes = array_values(array_unique(array_filter($bodegaCodes, fn ($code) => is_string($code) && $code !== '')));
        if ($codes === []) {
            return;
        }

        $connection = $this->connection ?: 'redis';

        self::dispatch($codes, 1)
            ->onConnection($connection)
            ->onQueue('inventory')
            ->delay(now()->addSeconds(self::HOURLY_RETRY_SECONDS));

        Log::info('Scheduled hourly inventory retry for failed bodegas', [
            'bodegas' => $codes,
            'delay_seconds' => self::HOURLY_RETRY_SECONDS,
        ]);
    }

    /**
     * SKUs we always call out while diagnosing variation sync issues.
     */
    private function debugSkus(): array
    {
        $configured = Setting::getByKey('inventory_sync_debug_skus');
        $skus = $configured
            ? preg_split('/[\s,;]+/', (string) $configured)
            : ['S4PANIAMAX10', 'LYGUANT7AMX2', 'LYGUANT9AMX2'];

        return collect($skus)
            ->map(fn ($sku) => $this->normalizeSku((string) $sku))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeSku(string $sku): string
    {
        return mb_strtoupper(trim($sku));
    }

    private function configuredVariationSkus(): array
    {
        $rows = DB::table('product_item_variation')
            ->join('products', 'product_item_variation.product_id', '=', 'products.id')
            ->whereNotNull('product_item_variation.sku')
            ->where('product_item_variation.sku', '!=', '')
            ->where(function ($query) {
                $query->where('products.inventory_opt_out', false)
                    ->orWhereNull('products.inventory_opt_out');
            })
            ->select('product_item_variation.product_id', 'product_item_variation.variation_item_id', 'product_item_variation.sku')
            ->get();

        if (Schema::hasTable('product_variations')) {
            $legacyRows = DB::table('product_variations')
                ->join('products', 'product_variations.product_id', '=', 'products.id')
                ->whereNotNull('product_variations.sku')
                ->where('product_variations.sku', '!=', '')
                ->where(function ($query) {
                    $query->where('products.inventory_opt_out', false)
                        ->orWhereNull('products.inventory_opt_out');
                })
                ->select('product_variations.product_id', 'product_variations.variation_items_id as variation_item_id', 'product_variations.sku')
                ->get();

            $rows = $rows->merge($legacyRows);
        }

        $result = [];
        foreach ($rows as $row) {
            $normalizedSku = $this->normalizeSku((string) $row->sku);
            if ($normalizedSku === '' || empty($row->variation_item_id)) {
                continue;
            }

            $result[$normalizedSku][] = [
                'product_id' => (int) $row->product_id,
                'variation_item_id' => (int) $row->variation_item_id,
            ];
        }

        return $result;
    }

    private function buildDebugSkuReport(
        array $debugSkus,
        array $aggregatedBySku,
        array $excludedByLocation,
        array $configuredVariationSkus,
        array $matchedProductSkus,
        array $matchedVariationSkus,
        array $skippedVariableParentSkus
    ): array {
        $responseSkuLookup = collect(array_keys($aggregatedBySku))
            ->mapWithKeys(fn (string $sku) => [$this->normalizeSku($sku) => $sku])
            ->all();

        $report = [];
        foreach ($debugSkus as $sku) {
            $responseSku = $responseSkuLookup[$sku] ?? null;
            $report[$sku] = [
                'in_soap_response' => $responseSku !== null,
                'excluded_locations' => $excludedByLocation[$sku] ?? [],
                'configured_as_variation_sku' => isset($configuredVariationSkus[$sku]),
                'variation_targets' => $configuredVariationSkus[$sku] ?? [],
                'matched_product_sku' => isset($matchedProductSkus[$sku]),
                'matched_variation_sku' => isset($matchedVariationSkus[$sku]),
                'skipped_variable_parent_product_ids' => $skippedVariableParentSkus[$sku] ?? [],
                'totals' => $responseSku ? ($aggregatedBySku[$responseSku] ?? null) : null,
            ];
        }

        return $report;
    }

    private function buildSoapBody(string $bodega): string
    {
        return '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:dat="http://schemas.microsoft.com/dynamics/2013/01/datacontracts" xmlns:tem="http://tempuri.org" xmlns:dyn="http://schemas.datacontract.org/2004/07/Dynamics.AX.Application">'
            .'<soapenv:Header>'
            .'<dat:CallContext>'
            .'<dat:Company>TRX</dat:Company>'
            .'</dat:CallContext>'
            .'</soapenv:Header>'
            .'<soapenv:Body>'
            .'<tem:obtenerExistenciaDeInventarioEspecifica>'
            .'<tem:_obtenerExistenciaDeInventarioEspecifica>'
            .'<dyn:inventBatchId></dyn:inventBatchId>'
            .'<dyn:inventLocationId>'.htmlspecialchars($bodega).'</dyn:inventLocationId>'
            .'<dyn:inventSerialId></dyn:inventSerialId>'
            .'<dyn:itemBarCode></dyn:itemBarCode>'
            .'<dyn:itemId></dyn:itemId>'
            .'<dyn:wMSLocation></dyn:wMSLocation>'
            .'</tem:_obtenerExistenciaDeInventarioEspecifica>'
            .'</tem:obtenerExistenciaDeInventarioEspecifica>'
            .'</soapenv:Body>'
            .'</soapenv:Envelope>';
    }
}
