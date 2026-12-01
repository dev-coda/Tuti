<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VolumeDiscount;
use App\Models\Product;
use App\Models\Category;
use App\Models\Brand;
use App\Models\Vendor;
use Illuminate\Http\Request;

class VolumeDiscountController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $volumeDiscounts = VolumeDiscount::query()
            ->withCount('products')
            ->when($request->q, function ($query, $q) {
                $query->where('name', 'like', "%{$q}%");
            })
            ->orderBy('created_at', 'desc')
            ->paginate();

        return view('promociones.descuento-volumen', compact('volumeDiscounts'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $products = Product::pluck('name', 'id');
        $categories = Category::pluck('name', 'id');
        $brands = Brand::pluck('name', 'id');
        $vendors = Vendor::pluck('name', 'id');

        return view('promociones.volume-discounts.create', compact('products', 'categories', 'brands', 'vendors'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->merge([
            'applies_to_ids' => $this->idList($request->input('applies_to_ids')),
        ]);

        $validate = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'discount_type' => 'required|in:percentage,fixed_amount',
            'discount_value' => 'required|numeric|min:0',
            'min_quantity' => 'required|integer|min:1',
            'max_quantity' => 'nullable|integer|min:1',
            'applies_to' => 'required|in:products,categories,brands,vendors,cart',
            'applies_to_ids' => 'nullable|array',
            'valid_from' => 'required|date',
            'valid_to' => 'required|date|after:valid_from',
            'active' => 'nullable|boolean',
        ]);

        // Validate discount based on type
        if ($validate['discount_type'] === 'percentage' && $validate['discount_value'] > 100) {
            return back()->withErrors(['discount_value' => 'El descuento porcentual no puede ser mayor a 100%']);
        }

        // Validate max_quantity is greater than min_quantity
        if (! empty($validate['max_quantity']) && $validate['max_quantity'] <= $validate['min_quantity']) {
            return back()->withErrors(['max_quantity' => 'La cantidad máxima debe ser mayor que la cantidad mínima']);
        }

        if ($validate['applies_to'] !== 'cart' && empty($validate['applies_to_ids'])) {
            return back()->withErrors(['applies_to_ids' => 'Selecciona al menos una referencia.'])->withInput();
        }

        $volumeDiscount = VolumeDiscount::create($validate);
        $this->syncScopedProducts($volumeDiscount, $validate['applies_to'], $validate['applies_to_ids'] ?? []);

        return redirect()->route('promociones.descuento-volumen')->with('success', 'Descuento por volumen creado exitosamente');
    }

    /**
     * Display the specified resource.
     */
    public function show(VolumeDiscount $volumeDiscount)
    {
        $volumeDiscount->load('products');
        return view('promociones.volume-discounts.show', compact('volumeDiscount'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(VolumeDiscount $volumeDiscount)
    {
        $products = Product::pluck('name', 'id');
        $categories = Category::pluck('name', 'id');
        $brands = Brand::pluck('name', 'id');
        $vendors = Vendor::pluck('name', 'id');

        $volumeDiscount->load('products');

        return view('promociones.volume-discounts.edit', compact('volumeDiscount', 'products', 'categories', 'brands', 'vendors'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, VolumeDiscount $volumeDiscount)
    {
        $request->merge([
            'applies_to_ids' => $this->idList($request->input('applies_to_ids')),
        ]);

        $validate = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'discount_type' => 'required|in:percentage,fixed_amount',
            'discount_value' => 'required|numeric|min:0',
            'min_quantity' => 'required|integer|min:1',
            'max_quantity' => 'nullable|integer|min:1',
            'applies_to' => 'required|in:products,categories,brands,vendors,cart',
            'applies_to_ids' => 'nullable|array',
            'valid_from' => 'required|date',
            'valid_to' => 'required|date|after:valid_from',
            'active' => 'nullable|boolean',
        ]);

        // Validate discount based on type
        if ($validate['discount_type'] === 'percentage' && $validate['discount_value'] > 100) {
            return back()->withErrors(['discount_value' => 'El descuento porcentual no puede ser mayor a 100%']);
        }

        // Validate max_quantity is greater than min_quantity
        if (! empty($validate['max_quantity']) && $validate['max_quantity'] <= $validate['min_quantity']) {
            return back()->withErrors(['max_quantity' => 'La cantidad máxima debe ser mayor que la cantidad mínima']);
        }

        if ($validate['applies_to'] !== 'cart' && empty($validate['applies_to_ids'])) {
            return back()->withErrors(['applies_to_ids' => 'Selecciona al menos una referencia.'])->withInput();
        }

        $volumeDiscount->update($validate);
        $this->syncScopedProducts($volumeDiscount, $validate['applies_to'], $validate['applies_to_ids'] ?? []);

        return redirect()->route('promociones.descuento-volumen')->with('success', 'Descuento por volumen actualizado exitosamente');
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function syncScopedProducts(VolumeDiscount $volumeDiscount, string $appliesTo, array $ids): void
    {
        if ($appliesTo === 'products') {
            $volumeDiscount->products()->sync($ids);

            return;
        }

        $volumeDiscount->products()->detach();
    }

    /**
     * @return array<int, int>
     */
    private function idList(mixed $value): array
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = preg_split('/\s*,\s*/', $trimmed) ?: [];
            }
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $value))));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(VolumeDiscount $volumeDiscount)
    {
        $volumeDiscount->delete();
        return redirect()->route('promociones.descuento-volumen')->with('success', 'Descuento por volumen eliminado exitosamente');
    }

    /**
     * The picker posts selected ids as a JSON string. Validation expects an array.
     */
    private function normalizeIdList(Request $request, string $key): void
    {
        $value = $request->input($key);
        if (! is_string($value)) {
            return;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            $request->merge([$key => null]);

            return;
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            $request->merge([$key => array_values(array_map('intval', $decoded))]);
        }
    }
}
