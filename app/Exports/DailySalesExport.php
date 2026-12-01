<?php

namespace App\Exports;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

class DailySalesExport implements WithMultipleSheets
{
    protected $dateFrom;
    protected $dateTo;
    protected $region;
    protected $seller;

    public function __construct($dateFrom = null, $dateTo = null, $region = null, $seller = null)
    {
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->region = $region;
        $this->seller = $seller;
    }

    public function sheets(): array
    {
        $sheets = [];
        
        // Main data sheet (BD)
        $sheets[] = new DailySalesDataSheet($this->dateFrom, $this->dateTo, $this->region, $this->seller);
        
        // Summary sheet by region
        $sheets[] = new DailySalesRegionSummarySheet($this->dateFrom, $this->dateTo, $this->region, $this->seller);
        
        // Summary sheet by seller
        $sheets[] = new DailySalesSellerSummarySheet($this->dateFrom, $this->dateTo, $this->region, $this->seller);
        
        return $sheets;
    }

    public static function filteredOrders($dateFrom, $dateTo, $seller): Builder
    {
        return Order::query()
            ->when($dateFrom, function ($query) use ($dateFrom) {
                $query->whereDate('created_at', '>=', $dateFrom);
            })
            ->when($dateTo, function ($query) use ($dateTo) {
                $query->whereDate('created_at', '<=', $dateTo);
            })
            ->when($seller, function ($query) use ($seller) {
                $query->where('seller_id', $seller);
            })
            ->where('status_id', Order::STATUS_PROCESSED);
    }
}

/**
 * Main data sheet with all orders (like BD sheet)
 */
class DailySalesDataSheet implements FromQuery, WithMapping, WithHeadings, WithTitle
{
    protected $dateFrom;
    protected $dateTo;
    protected $region;
    protected $seller;

    public function __construct($dateFrom, $dateTo, $region, $seller)
    {
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->region = $region;
        $this->seller = $seller;
    }

    public function title(): string
    {
        return 'BD';
    }

    public function query()
    {
        return DailySalesExport::filteredOrders($this->dateFrom, $this->dateTo, $this->seller)
            ->with(['user', 'seller', 'zone', 'products.product.tax'])
            ->orderBy('created_at', 'desc');
    }

    public function map($order): array
    {
        $region = $this->getRegion($order->zone);
        $cliente = $order->user ? $order->user->name : 'N/A';
        $zoneCode = $order->zone ? $order->zone->zone : '';
        $vendedor = $order->seller ? "{$order->seller->name} {$zoneCode}" : 'N/A';
        $estado = 'Procesada';
        $zona = $order->zone ? $order->zone->zone : 'N/A';
        $ruta = $order->zone ? $order->zone->route : 'N/A';

        return [
            $region,
            $order->id,
            $order->created_at->format('d/m/Y'),
            $cliente,
            $vendedor,
            $estado,
            '$ ' . number_format($order->totalWithTax(), 2, ',', '.'),
            $zona,
            $ruta,
        ];
    }

    public function headings(): array
    {
        return [
            'REGIONAL',
            'PEDIDO TUTI',
            'FECHA Y HORA',
            'CLIENTE',
            'VENDEDOR',
            'ESTADO',
            'VALOR CON IVA',
            'ZONA',
            'RUTA',
        ];
    }

    private function getRegion($zone): string
    {
        if (!$zone) return 'N/A';
        
        // Map zones to regions (simplified - adjust based on your actual zone mapping)
        $zoneCode = $zone->zone ?? '';
        
        // This is a simplified mapping - adjust based on your actual data
        if (str_starts_with($zoneCode, '1')) return 'MEDELLIN';
        if (str_starts_with($zoneCode, '4')) return 'CUCUTA';
        if (str_starts_with($zoneCode, '6')) return 'PEREIRA';
        if (str_starts_with($zoneCode, '7')) return 'BARRANQUILLA';
        if (str_starts_with($zoneCode, '5')) return 'MONTERIA';
        if (str_starts_with($zoneCode, '9')) return 'BOGOTA';
        if (str_starts_with($zoneCode, '62')) return 'CALI';
        
        return 'OTROS';
    }
}

/**
 * Summary by region sheet
 */
class DailySalesRegionSummarySheet implements FromCollection, WithHeadings, WithTitle
{
    protected $dateFrom;
    protected $dateTo;
    protected $region;
    protected $seller;

    public function __construct($dateFrom, $dateTo, $region, $seller)
    {
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->region = $region;
        $this->seller = $seller;
    }

    public function title(): string
    {
        return 'Resumen por Región';
    }

    public function collection(): Collection
    {
        $rows = [];

        DailySalesExport::filteredOrders($this->dateFrom, $this->dateTo, $this->seller)
            ->with(['zone', 'products.product.tax'])
            ->orderBy('id')
            ->chunkById(200, function ($orders) use (&$rows) {
                foreach ($orders as $order) {
                    $zone = (string) ($order->zone->zone ?? '');
                    $code = $zone !== '' ? substr($zone, 0, 1) : '';
                    if (! isset($rows[$code])) {
                        $rows[$code] = ['orders' => 0, 'sales' => 0.0];
                    }
                    $rows[$code]['orders']++;
                    $rows[$code]['sales'] += $order->totalWithTax();
                }
            });

        return collect($rows)
            ->map(function (array $row, $code) {
                $sales = round($row['sales'], 2);

                return [
                    'region' => $this->mapRegionCode($code),
                    'orders' => $row['orders'],
                    'sales' => $sales,
                    'ticket' => $row['orders'] > 0 ? $sales / $row['orders'] : 0,
                ];
            })
            ->sortByDesc('sales')
            ->map(fn (array $row) => [
                $row['region'],
                $row['orders'],
                '$ ' . number_format($row['sales'], 2, ',', '.'),
                '$ ' . number_format($row['ticket'], 2, ',', '.'),
            ])
            ->values();
    }

    public function headings(): array
    {
        return [
            'REGIÓN',
            'TOTAL PEDIDOS',
            'VENTAS TOTALES CON IVA',
            'TICKET PROMEDIO CON IVA',
        ];
    }

    private function mapRegionCode($code): string
    {
        $mapping = [
            '1' => 'MEDELLIN',
            '4' => 'CUCUTA',
            '6' => 'PEREIRA',
            '7' => 'BARRANQUILLA',
            '5' => 'MONTERIA',
            '9' => 'BOGOTA',
        ];
        
        return $mapping[$code] ?? 'OTROS';
    }
}

/**
 * Summary by seller sheet
 */
class DailySalesSellerSummarySheet implements FromCollection, WithHeadings, WithTitle
{
    protected $dateFrom;
    protected $dateTo;
    protected $region;
    protected $seller;

    public function __construct($dateFrom, $dateTo, $region, $seller)
    {
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->region = $region;
        $this->seller = $seller;
    }

    public function title(): string
    {
        return 'Resumen por Vendedor';
    }

    public function collection(): Collection
    {
        $rows = [];

        DailySalesExport::filteredOrders($this->dateFrom, $this->dateTo, $this->seller)
            ->with(['seller', 'products.product.tax'])
            ->whereNotNull('seller_id')
            ->orderBy('id')
            ->chunkById(200, function ($orders) use (&$rows) {
                foreach ($orders as $order) {
                    $name = $order->seller->name ?? 'Sin vendedor';
                    if (! isset($rows[$name])) {
                        $rows[$name] = ['orders' => 0, 'sales' => 0.0];
                    }
                    $rows[$name]['orders']++;
                    $rows[$name]['sales'] += $order->totalWithTax();
                }
            });

        return collect($rows)
            ->map(function (array $row, string $name) {
                $sales = round($row['sales'], 2);

                return [
                    'name' => $name,
                    'orders' => $row['orders'],
                    'sales' => $sales,
                    'ticket' => $row['orders'] > 0 ? $sales / $row['orders'] : 0,
                ];
            })
            ->sortByDesc('sales')
            ->map(fn (array $row) => [
                $row['name'],
                $row['orders'],
                '$ ' . number_format($row['sales'], 2, ',', '.'),
                '$ ' . number_format($row['ticket'], 2, ',', '.'),
            ])
            ->values();
    }

    public function headings(): array
    {
        return [
            'VENDEDOR',
            'TOTAL PEDIDOS',
            'VENTAS TOTALES CON IVA',
            'TICKET PROMEDIO CON IVA',
        ];
    }
}
