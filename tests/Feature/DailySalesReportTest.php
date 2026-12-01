<?php

use App\Exports\DailySalesExport;
use App\Models\Order;
use App\Models\OrderProduct;
use App\Models\Product;
use App\Models\Tax;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

it('shows full prices with tax on every daily sales sheet', function () {
    $tax = Tax::factory()->create(['tax' => 19]);
    $product = Product::factory()->create([
        'tax_id' => $tax->id,
        'package_quantity' => 1,
        'calculate_package_price' => false,
    ]);

    $client = User::factory()->create();
    $seller = User::factory()->create(['name' => 'Vendedor IVA']);

    $order = Order::create([
        'user_id' => $client->id,
        'seller_id' => $seller->id,
        'status_id' => Order::STATUS_PROCESSED,
        'total' => 1000,
        'discount' => 0,
    ]);

    OrderProduct::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 2,
        'price' => 1000,
        'discount' => 0,
        'percentage' => 10,
        'package_quantity' => 1,
        'discount_type' => 'percentage',
    ]);

    $binary = Excel::raw(
        new DailySalesExport(now()->toDateString(), now()->toDateString(), null, $seller->id),
        \Maatwebsite\Excel\Excel::XLSX
    );

    $path = tempnam(sys_get_temp_dir(), 'daily-sales-');
    file_put_contents($path, $binary);
    $spreadsheet = IOFactory::load($path);
    @unlink($path);

    $sheets = [];
    foreach ($spreadsheet->getAllSheets() as $sheet) {
        $sheets[$sheet->getTitle()] = $sheet->toArray(null, true, true, false);
    }

    expect(array_keys($sheets))->toBe(['BD', 'Resumen por Región', 'Resumen por Vendedor']);

    // 1000 * 2 * 0.9 * 1.19 = 2142. The stored order total (1000) is pre-tax.
    expect($sheets['BD'][0][6])->toBe('VALOR CON IVA')
        ->and($sheets['BD'][1][6])->toBe('$ 2.142,00');

    expect($sheets['Resumen por Vendedor'][0][2])->toBe('VENTAS TOTALES CON IVA')
        ->and($sheets['Resumen por Vendedor'][0][3])->toBe('TICKET PROMEDIO CON IVA')
        ->and($sheets['Resumen por Vendedor'][1][0])->toBe('Vendedor IVA')
        ->and((int) $sheets['Resumen por Vendedor'][1][1])->toBe(1)
        ->and($sheets['Resumen por Vendedor'][1][2])->toBe('$ 2.142,00')
        ->and($sheets['Resumen por Vendedor'][1][3])->toBe('$ 2.142,00');

    expect($sheets['Resumen por Región'][0][2])->toBe('VENTAS TOTALES CON IVA')
        ->and($sheets['Resumen por Región'][1][2])->toBe('$ 2.142,00')
        ->and($sheets['Resumen por Región'][1][3])->toBe('$ 2.142,00');
});
