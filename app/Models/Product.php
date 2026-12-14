<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'short_description',
        'technical_specifications',
        'warranty',
        'other_information',
        'specifications_pdf',
        'sku',
        'slug',
        'active',
        'price',
        'delivery_days',
        'discount',
        'discount_type',
        'first_purchase_only',
        'quantity_min',
        'quantity_max',
        'step',
        'tax_id',
        'brand_id',
        'variation_id',
        'is_combined',
        'parent_id',
        'package_quantity',
        'calculate_package_price',
        'safety_stock',
        'inventory_opt_out',
        'exclude_from_brand_discount',
        'exclude_from_vendor_discount',
        'sales_count',
        'sync_variations_with_dynamics',
        'coordinadora_weight_kg',
        'coordinadora_height_cm',
        'coordinadora_width_cm',
        'coordinadora_length_cm',
    ];

    protected $casts = [
        'exclude_from_brand_discount' => 'boolean',
        'exclude_from_vendor_discount' => 'boolean',
    ];

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    public function labels()
    {
        return $this->belongsToMany(Label::class)->whereActive(1);
    }

    public function related()
    {
        return $this->belongsToMany(Product::class, 'product_related', 'product_id', 'product_related_id')->orderBy('name');
    }

    public function tax()
    {
        return $this->belongsTo(Tax::class);
    }

    public function taxValue()
    {
        return $this->tax->tax;
    }

    public function variation()
    {
        return $this->belongsTo(Variation::class);
    }

    public function combinations()
    {
        return $this->belongsToMany(Product::class, 'product_combination', 'parent_id', 'product_id')
            ->orderBy('name')
            ->withPivot(['price', 'variation_item_id']);
    }

    public function items()
    {
        return $this->belongsToMany(VariationItem::class, 'product_item_variation', 'product_id', 'variation_item_id')
            ->withPivot(['price', 'enabled', 'sku']);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Get inventory records for this product.
     * Variation stock is stored on the parent product, keyed by variation_item_id when
     * each option has its own Dynamics SKU. Options without a SKU may share a parent-level
     * row (variation_item_id null); inventoryForBodega falls back to that shared row.
     */
    public function inventories()
    {
        return $this->hasMany(ProductInventory::class);
    }

    public function selectedVariationSku(?int $variationItemId): ?string
    {
        if (! $variationItemId) {
            return null;
        }

        $variation = $this->relationLoaded('items')
            ? $this->items->firstWhere('id', $variationItemId)
            : $this->items()
                ->where('variation_items.id', $variationItemId)
                ->wherePivot('enabled', true)
                ->first();

        if ($variation && isset($variation->pivot) && ! (bool) ($variation->pivot->enabled ?? true)) {
            return null;
        }

        $sku = trim((string) ($variation?->pivot?->sku ?? ''));

        return $sku !== '' ? $sku : null;
    }

    public function stockProductForSelectedVariation(?int $variationItemId): Product
    {
        return $this;
    }

    public function scopeMatchingSku($query, string $sku)
    {
        $normalizedSku = mb_strtoupper(trim($sku));

        return $query->whereRaw('UPPER(TRIM(sku)) = ?', [$normalizedSku]);
    }

    public function preferredVariationItemIdForBodega(?string $bodegaCode): ?int
    {
        if (! $bodegaCode || ! $this->variation_id) {
            return null;
        }

        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->get();

        $enabledItems = $items
            ->filter(fn ($item) => (bool) ($item->pivot->enabled ?? true))
            ->sortBy('id')
            ->values();

        foreach ($enabledItems as $item) {
            if ($this->getOrderableStockForBodega($bodegaCode, (int) $item->id) > 0) {
                return (int) $item->id;
            }
        }

        $first = $enabledItems->first();

        return $first ? (int) $first->id : null;
    }

    /**
     * Get available inventory for a specific warehouse (bodega).
     */
    public function getInventoryForBodega(?string $bodegaCode, ?int $variationItemId = null): int
    {
        $inv = $this->inventoryForBodega($bodegaCode, $variationItemId);

        return $inv?->available ?? 0;
    }

    /**
     * Units to take from bodega stock for a cart quantity.
     * Package-priced products sell as individual units (the quantity Dynamics receives).
     * Other products sell the line quantity as one unit each.
     */
    public function inventoryUnitsForQuantity(int $quantity, ?int $packageQuantity = null): int
    {
        $quantity = max(0, $quantity);
        $calculatesPackagePrice = filter_var($this->calculate_package_price, FILTER_VALIDATE_BOOLEAN);
        if (! $calculatesPackagePrice) {
            return $quantity;
        }

        $packageQuantity = max(1, (int) ($packageQuantity ?? $this->package_quantity ?? 1));

        return $quantity * $packageQuantity;
    }

    public function inventoryForBodega(?string $bodegaCode, ?int $variationItemId = null): ?ProductInventory
    {
        $inv = $this->inventoryQueryForBodega($bodegaCode, $variationItemId)?->first();

        // Variation options without their own synced row still share the parent pool
        // (variation_item_id IS NULL). Fall back so PDP/cart/cards show that stock.
        if ($inv === null && $variationItemId !== null && $bodegaCode !== null) {
            $inv = $this->inventoryQueryForBodega($bodegaCode, null)?->first();
        }

        return $inv;
    }

    public function inventoryQueryForBodega(?string $bodegaCode, ?int $variationItemId = null): ?HasMany
    {
        if (! $bodegaCode) {
            return null;
        }

        if ($variationItemId) {
            return $this->inventories()
                ->where('bodega_code', $bodegaCode)
                ->where('variation_item_id', $variationItemId);
        }

        return $this->inventories()
            ->where('bodega_code', $bodegaCode)
            ->whereNull('variation_item_id');
    }

    public function inventoriesForSelectedVariation(int $variationItemId): HasMany
    {
        return $this->inventories()->where('variation_item_id', $variationItemId);
    }

    public function getInventoryForMdtat(): int
    {
        return $this->getInventoryForBodega('MDTAT');
    }

    /**
     * Get orderable stock for bodega (available - safety stock)
     * This is what should be shown to clients in frontend views
     */
    public function getOrderableStockForBodega(?string $bodegaCode, ?int $variationItemId = null): int
    {
        if (! $variationItemId && $this->variation_id) {
            $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
            $stocks = $items
                ->filter(fn ($item) => (bool) ($item->pivot->enabled ?? true))
                ->map(fn ($item) => $this->getOrderableStockForBodega($bodegaCode, (int) $item->id));

            if ($stocks->isNotEmpty()) {
                return (int) $stocks->max();
            }
        }

        $available = $this->getInventoryForBodega($bodegaCode, $variationItemId);
        $safety = (int) $this->getEffectiveSafetyStock();
        $globalMin = (int) (Setting::getByKey('global_minimum_inventory') ?? 5);
        $effectiveMinimum = ($safety > 0) ? $safety : $globalMin;

        return max(0, $available - $effectiveMinimum);
    }

    /**
     * Get orderable stock for MDTAT (available - safety stock)
     * This is what should be shown to clients in frontend views
     */
    public function getOrderableStockForMdtat(): int
    {
        return $this->getOrderableStockForBodega('MDTAT');
    }

    /**
     * Get all products that share the same SKU as this product
     */
    public function getProductsWithSameSku()
    {
        if (empty($this->sku)) {
            return collect([$this]);
        }

        return Product::where('sku', $this->sku)->get();
    }

    /**
     * Get the shared inventory for this SKU across all products with the same SKU
     * Useful for duplicate SKUs that should share inventory
     */
    public function getSharedInventoryForBodega(?string $bodegaCode): int
    {
        if (! $bodegaCode || empty($this->sku)) {
            return $this->getInventoryForBodega($bodegaCode);
        }

        // First try to get inventory from this product
        $inventory = $this->getInventoryForBodega($bodegaCode);

        // If this product has no inventory, try to get it from other products with same SKU
        if ($inventory === 0) {
            $productsWithSameSku = $this->getProductsWithSameSku();
            foreach ($productsWithSameSku as $product) {
                if ($product->id !== $this->id) {
                    $sharedInventory = $product->getInventoryForBodega($bodegaCode);
                    if ($sharedInventory > 0) {
                        return $sharedInventory;
                    }
                }
            }
        }

        return $inventory;
    }

    public function getEffectiveSafetyStock(): int
    {
        // Product-specific overrides category; otherwise use category safety or 0
        if (! is_null($this->safety_stock)) {
            return (int) $this->safety_stock;
        }
        $category = $this->categories->first();

        return (int) ($category?->safety_stock ?? 0);
    }

    public function bonifications()
    {
        return $this->belongsToMany(Bonification::class);
    }

    /**
     * Bonifications that clear this product's price. Shared with another product
     * of the same SKU, they do not count. One that allows discounts keeps the price.
     */
    public function bonificationsThatSuppressDiscounts()
    {
        $this->loadMissing('bonifications');

        $applicable = $this->bonifications->reject(function ($bonification) {
            return $this->sharesBonificationWithSkuSibling($bonification);
        });

        if ($applicable->isEmpty() || $applicable->contains(fn ($bonification) => $bonification->allow_discounts)) {
            return collect();
        }

        return $applicable->values();
    }

    /**
     * A bonification removes this product's discounts only when it belongs to this
     * product alone. Another product row with the same SKU keeps its own price.
     */
    public function bonificationSuppressesDiscounts(Bonification $bonification): bool
    {
        if ($bonification->allow_discounts) {
            return false;
        }

        return ! $this->sharesBonificationWithSkuSibling($bonification);
    }

    public function sharesBonificationWithSkuSibling(Bonification $bonification): bool
    {
        $sku = trim((string) $this->sku);
        if ($sku === '') {
            return false;
        }

        $bonification->loadMissing('products');

        return $bonification->products->contains(function ($other) use ($sku) {
            return (int) $other->id !== (int) $this->id
                && trim((string) $other->sku) === $sku;
        });
    }

    /**
     * Tags for this product
     */
    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'tag_product', 'product_id', 'tag_id');
    }

    /**
     * Get the active tag for this product (lowest priority)
     *
     * @deprecated Use getActiveTags() instead
     */
    public function getActiveTag(): ?Tag
    {
        return Tag::getTagForProduct($this);
    }

    /**
     * Get all active tags for this product (manual + auto tags)
     * Returns up to 2 tags, always preferring a configured manual tag when present.
     */
    public function getActiveTags(): array
    {
        $manual = [];
        $autos = [];

        $manualTag = Tag::getTagForProduct($this);
        if ($manualTag) {
            $manual[] = [
                'content' => $manualTag->content,
                'type' => 'manual',
                'priority' => $manualTag->priority,
            ];
        }

        $autoTagNuevoEnabled = Setting::getByKey('auto_tag_nuevo_enabled') === '1';
        $autoTagDescuentoEnabled = Setting::getByKey('auto_tag_descuento_enabled') === '1';

        if ($autoTagNuevoEnabled && $this->created_at && $this->created_at->diffInDays(now()) <= 30) {
            $autos[] = [
                'content' => 'NUEVO',
                'type' => 'auto_nuevo',
                'priority' => 999,
            ];
        }

        if ($autoTagDescuentoEnabled && $this->hasAnyDiscountForAutoTag()) {
            $autos[] = [
                'content' => $this->getAutoDescuentoTagContent(),
                'type' => 'auto_descuento',
                'priority' => 998,
            ];
        }

        usort($autos, function ($a, $b) {
            return $a['priority'] <=> $b['priority'];
        });

        return array_slice(array_merge($manual, $autos), 0, 2);
    }

    /**
     * Check if this product has any type of discount (product, brand, or vendor)
     * Respects exclusion flags and bonification discount-blocking rules.
     */
    public function hasAnyDiscount(): bool
    {
        return $this->discountAppliesFromSources(includeVendor: true);
    }

    /**
     * Whether the auto discount tag should appear on cards.
     * Follows the catalog price: product, brand, or vendor direct discounts that actually apply.
     */
    public function hasAnyDiscountForAutoTag(): bool
    {
        $final = $this->getFinalPriceForUser(false);

        return ! empty($final['has_discount']) && (float) ($final['discount'] ?? 0) > 0;
    }

    /**
     * @param  bool  $includeVendor  When false, vendor-level discount is ignored (e.g. auto tag on product cards).
     */
    protected function discountAppliesFromSources(bool $includeVendor): bool
    {
        if ($this->bonificationsThatSuppressDiscounts()->isNotEmpty()) {
            return false;
        }

        if ($this->discount > 0) {
            return true;
        }

        if (! $this->exclude_from_brand_discount && $this->brand && $this->brand->discount > 0
            && $this->purchaseMeetsVendorDiscountMinimum(null, null)) {
            return true;
        }

        if ($includeVendor
            && ! $this->exclude_from_vendor_discount
            && $this->brand
            && $this->brand->vendor
            && $this->brand->vendor->discount > 0
            && $this->purchaseMeetsVendorDiscountMinimum(null, null)) {
            return true;
        }

        return false;
    }

    /**
     * Label for the auto "DESCUENTO" tag: show the effective discount (e.g. "-15%") instead of the word DESCUENTO.
     */
    protected function getAutoDescuentoTagContent(): string
    {
        $final = $this->getFinalPriceForUser(false);

        if (! empty($final['has_discount']) && ($final['discount'] ?? 0) > 0) {
            return $this->formatPercentageLabelForTag((float) $final['discount']);
        }

        $static = $this->getStaticDiscountInfo();
        if ($static) {
            $type = $static['discount_type'] ?? 'percentage';
            if ($type === 'percentage') {
                return $this->formatPercentageLabelForTag((float) $static['discount']);
            }
            // Fixed amount (brand/vendor): show pesos
            $amount = (float) $static['discount'];
            $formatted = number_format($amount, 0, ',', '.');

            return '-$'.$formatted;
        }

        return 'DESCUENTO';
    }

    /**
     * @return string e.g. "-15%" or "-12.5%"
     */
    protected function formatPercentageLabelForTag(float $pct): string
    {
        if ($pct <= 0) {
            return 'DESCUENTO';
        }

        if (abs($pct - round($pct)) < 0.001) {
            return '-'.(string) (int) round($pct).'%';
        }

        return '-'.rtrim(rtrim(number_format($pct, 1, '.', ''), '0'), '.').'%';
    }

    /**
     * Get static discount information (product, brand, or vendor discounts only)
     * Does NOT include coupons, promociones, or volume discounts
     */
    public function getStaticDiscountInfo(): ?array
    {
        $price = $this->price;
        $variation = $this->items?->first();
        if ($variation) {
            $price = $variation->pivot->price;
        }

        if ($price <= 0) {
            return null;
        }

        $bestDiscount = null;
        $bestDiscountType = 'percentage';
        $bestDiscountSource = null;
        $bestDiscountPercentage = 0; // Always store as percentage equivalent for comparison

        // Product discount (always percentage)
        if ($this->discount > 0) {
            $bestDiscount = $this->discount;
            $bestDiscountType = 'percentage';
            $bestDiscountPercentage = $this->discount;
            $bestDiscountSource = 'product';
        }

        // Brand discount (skip if product explicitly excluded, or the vendor purchase minimum is not met)
        if (! $this->exclude_from_brand_discount && $this->brand && $this->brand->discount > 0
            && $this->purchaseMeetsVendorDiscountMinimum(null, null)) {
            $brandDiscount = $this->brand->discount;
            $brandDiscountType = $this->brand->discount_type ?? 'percentage';

            $brandDiscountPercentage = 0;
            if ($brandDiscountType === 'percentage') {
                $brandDiscountPercentage = $brandDiscount;
            } else {
                // Convert fixed amount to percentage equivalent
                $brandDiscountPercentage = ($brandDiscount / $price) * 100;
            }

            // Brand discount wins if it's better (higher percentage)
            if ($brandDiscountPercentage > $bestDiscountPercentage) {
                $bestDiscount = $brandDiscount;
                $bestDiscountType = $brandDiscountType;
                $bestDiscountPercentage = $brandDiscountPercentage;
                $bestDiscountSource = 'brand';
            }
        }

        // Vendor discount (skip if product explicitly excluded or the purchase minimum is not met)
        if (! $this->exclude_from_vendor_discount && $this->brand && $this->brand->vendor && $this->brand->vendor->discount > 0
            && $this->purchaseMeetsVendorDiscountMinimum(null, null)) {
            $vendorDiscount = $this->brand->vendor->discount;
            $vendorDiscountType = $this->brand->vendor->discount_type ?? 'percentage';

            $vendorDiscountPercentage = 0;
            if ($vendorDiscountType === 'percentage') {
                $vendorDiscountPercentage = $vendorDiscount;
            } else {
                // Convert fixed amount to percentage equivalent
                $vendorDiscountPercentage = ($vendorDiscount / $price) * 100;
            }

            // Vendor discount always wins if it's better or equal
            if ($vendorDiscountPercentage >= $bestDiscountPercentage) {
                $bestDiscount = $vendorDiscount;
                $bestDiscountType = $vendorDiscountType;
                $bestDiscountPercentage = $vendorDiscountPercentage;
                $bestDiscountSource = 'vendor';
            }
        }

        if ($bestDiscount && $bestDiscount > 0) {
            return [
                'has_discount' => true,
                'discount' => $bestDiscount,
                'discount_type' => $bestDiscountType,
                'discount_source' => $bestDiscountSource,
            ];
        }

        return null;
    }

    public function getImageAttribute()
    {
        return $this->images->first()?->path;
    }

    /**
     * Catalog unit price before discounts and IVA (product row or variation pivot).
     *
     * @param  int|null  $variationItemId  When set, uses that variation's pivot price when present; otherwise first variation or product.price.
     */
    protected function resolveUnitBasePrice(?int $variationItemId): float
    {
        if (! $this->items || $this->items->isEmpty()) {
            return (float) $this->price;
        }

        $variation = null;
        if ($variationItemId !== null) {
            $variation = $this->items->firstWhere('id', $variationItemId);
        }
        if ($variation === null) {
            $variation = $this->items->first();
        }

        return (float) ($variation?->pivot?->price ?? $this->price);
    }

    /**
     * Brand and vendor discounts share the vendor purchase minimum.
     * A null cart total is the catalog: this product's own sell price must already reach it.
     * A numeric total (including 0) is that vendor's cart, before this discount.
     */
    protected function purchaseMeetsVendorDiscountMinimum($vendorCartTotal, ?int $variationItemId): bool
    {
        $minimum = (float) ($this->brand?->vendor?->minimum_discount_amount ?? 0);
        if ($minimum <= 0) {
            return true;
        }

        if ($vendorCartTotal !== null) {
            return (float) $vendorCartTotal >= $minimum;
        }

        $price = $this->resolveUnitBasePrice($variationItemId);
        $packageQuantity = $this->package_quantity ?? 1;
        $priceWithTax = $this->taxValue() > 0 ? ($price + ($price * $this->taxValue() / 100)) : $price;

        return ($priceWithTax * $packageQuantity) >= $minimum;
    }

    /**
     * @param  int|null  $variationItemId  Optional variation item id for storefront display (cart, PDP). When null, behaviour matches the original implementation (first variation or product price).
     */
    public function getFinalPriceForUser($has_orders = false, $vendorCartTotal = null, ?int $variationItemId = null)
    {
        $discount = 0;
        $discount_on = false;

        // Check if first purchase discount restrictions are enabled via .env
        $enforce_first_purchase = config('app.enforce_first_purchase_discounts', true);

        // Product discount
        if ($this->discount > 0) {
            // Apply product discount if:
            // 1. Enforce is disabled, OR
            // 2. User has no orders, OR
            // 3. User has orders but first_purchase_only is false
            if (! $enforce_first_purchase || ! $has_orders || ! $this->first_purchase_only) {
                $discount = $this->discount;
                $discount_on = 'Producto';
            }
        }

        // Brand discount (higher priority than product; skip if product excluded).
        // Shares the vendor purchase minimum, so a 5% brand discount does not
        // apply until that vendor's cart reaches minimum_discount_amount.
        if (! $this->exclude_from_brand_discount && $this->brand && $this->brand->discount > $discount) {
            $brandRulesPass = ! $enforce_first_purchase || ! $has_orders || ! $this->brand->first_purchase_only;
            if ($brandRulesPass && $this->purchaseMeetsVendorDiscountMinimum($vendorCartTotal, $variationItemId)) {
                $discount = $this->brand->discount;
                $discount_on = 'Marca';
            }
        }

        // Vendor discount (highest priority; skip if product excluded) - with minimum amount check
        if (! $this->exclude_from_vendor_discount && $this->brand && $this->brand->vendor && $this->brand->vendor->discount >= $discount) {
            $vendor = $this->brand->vendor;

            // Check if vendor discount should apply based on first purchase rules
            $vendorDiscountApplies = ! $enforce_first_purchase || ! $has_orders || ! $vendor->first_purchase_only;
            $vendorMinimumMet = $this->purchaseMeetsVendorDiscountMinimum($vendorCartTotal, $variationItemId);

            if ($vendorDiscountApplies && $vendorMinimumMet) {
                $discount = $vendor->discount;
                $discount_on = 'Vendor';
            }
        }

        // A bonification clears the discount only when every bonification on this product
        // row suppresses discounts. A bonification shared with another product of the
        // same SKU does not. One bonification that allows discounts keeps the price.
        if ($this->bonificationsThatSuppressDiscounts()->isNotEmpty()) {
            $discount_on = false;
            $discount = 0;
        }

        $price = $this->resolveUnitBasePrice($variationItemId);

        $has_discount = false;
        if ($discount > 0) {
            $has_discount = true;
        }

        $discountedPrice = $price - ($price * $discount / 100);
        $finalPrice = $this->taxValue() > 0 ? ($discountedPrice + ($discountedPrice * $this->taxValue() / 100)) : $discountedPrice;

        $packageQuantity = $this->package_quantity ?? 1;

        $finalPriceWithPackage = $finalPrice * $packageQuantity;
        $pricePreDiscount = $price + ($price * $this->taxValue() / 100);

        return [
            'old' => $pricePreDiscount * $packageQuantity,
            'price' => $finalPriceWithPackage,
            'totalDiscount' => ($price * $discount / 100) * $packageQuantity,
            'discount' => $discount,
            'discount_on' => $discount_on,
            'has_discount' => $has_discount,
            'originalPrice' => $price * $packageQuantity,
            'perItemPrice' => $finalPrice,
        ];
    }

    /**
     * Get final price considering coupon discounts
     * This method integrates with the CouponDiscountService results
     */
    public function getFinalPriceWithCoupon($has_orders = false, $couponData = null): array
    {
        $variationId = (is_array($couponData) && isset($couponData['variation_id']))
            ? (int) $couponData['variation_id']
            : null;
        $basePriceInfo = $this->getFinalPriceForUser($has_orders, null, $variationId);

        // If no coupon data provided, return base pricing
        if (! $couponData) {
            return $basePriceInfo;
        }

        // Apply coupon-modified pricing
        $discountType = $couponData['applied_discount_type'] ?? 'percentage';

        if ($discountType === 'fixed_amount') {
            // For fixed amount coupons, use the modified unit price
            $newUnitPrice = $couponData['new_unit_price'];
            $packageQuantity = $this->package_quantity ?? 1;
            $finalPriceWithPackage = $newUnitPrice * $packageQuantity;

            // Calculate tax if applicable
            $finalPriceWithTax = $this->taxValue() > 0
                ? ($finalPriceWithPackage + ($finalPriceWithPackage * $this->taxValue() / 100))
                : $finalPriceWithPackage;

            $originalPrice = $couponData['base_price'] * $packageQuantity;
            $originalPriceWithTax = $this->taxValue() > 0
                ? ($originalPrice + ($originalPrice * $this->taxValue() / 100))
                : $originalPrice;

            return [
                'old' => $originalPriceWithTax,
                'price' => $finalPriceWithTax,
                'totalDiscount' => $couponData['final_discount_amount'],
                'discount' => 0, // Don't use percentage field for fixed amount
                'discount_on' => 'Cupón (Monto Fijo)',
                'has_discount' => true,
                'originalPrice' => $originalPrice,
                'perItemPrice' => $newUnitPrice,
                'coupon_applied' => true,
                'coupon_type' => 'fixed_amount',
            ];
        } else {
            // For percentage coupons or when existing discount is better
            $appliedPercentage = $couponData['applied_discount_percentage'];
            $discountSource = $couponData['discount_source'] ?? 'existing';

            // Use the applied percentage (which is the higher of coupon vs existing)
            $price = $couponData['base_price'];
            $packageQuantity = $this->package_quantity ?? 1;

            $discountedPrice = $price - ($price * $appliedPercentage / 100);
            $finalPrice = $this->taxValue() > 0
                ? ($discountedPrice + ($discountedPrice * $this->taxValue() / 100))
                : $discountedPrice;

            $finalPriceWithPackage = $finalPrice * $packageQuantity;
            $pricePreDiscount = $price + ($price * $this->taxValue() / 100);

            $discountLabel = $discountSource === 'coupon' ? 'Cupón' : $basePriceInfo['discount_on'];

            return [
                'old' => $pricePreDiscount * $packageQuantity,
                'price' => $finalPriceWithPackage,
                'totalDiscount' => ($price * $appliedPercentage / 100) * $packageQuantity,
                'discount' => $appliedPercentage,
                'discount_on' => $discountLabel,
                'has_discount' => $appliedPercentage > 0,
                'originalPrice' => $price * $packageQuantity,
                'perItemPrice' => $finalPrice,
                'coupon_applied' => $discountSource === 'coupon',
                'coupon_type' => 'percentage',
            ];
        }
    }

    public function getFinalPriceAttribute()
    {
        // For backward compatibility, call the new method with has_orders = false
        // This means all discounts are applied by default when using the attribute directly
        return $this->getFinalPriceForUser(false);
    }

    public function scopeActive($query)
    {
        return $query->where('active', 1);
    }

    public function orders()
    {
        return $this->belongsToMany(Order::class, 'order_products');
    }

    public function getCategoryAttribute()
    {
        return $this->categories->first();
    }

    public function isInventoryManaged(): bool
    {
        // Global toggle
        $inventoryEnabled = Setting::getByKey('inventory_enabled');
        $globalOn = ($inventoryEnabled === '1' || $inventoryEnabled === 1 || $inventoryEnabled === true);
        if (! $globalOn) {
            return false;
        }

        // Product-level opt-out (optional column)
        if (! empty($this->inventory_opt_out) && (int) $this->inventory_opt_out === 1) {
            return false;
        }

        // Category-level opt-out (optional column) or default by name 'OFERTAS'
        $category = $this->categories->first();
        if ($category) {
            if (! empty($category->inventory_opt_out) && (int) $category->inventory_opt_out === 1) {
                return false;
            }
            if (mb_strtoupper(trim((string) $category->name)) === 'OFERTAS') {
                return false;
            }
        }

        // Products with variations now respect the inventory_opt_out setting
        // instead of being excluded by default. This allows users to control
        // whether variations have inventory managed on a per-product basis.

        return true;
    }

    public function highlights()
    {
        return $this->hasMany(ProductHighlight::class);
    }

    /**
     * Increment the sales count for this product
     */
    public function incrementSalesCount(int $quantity = 1): void
    {
        $this->increment('sales_count', $quantity);
    }

    /**
     * Scope for best-selling products
     */
    public function scopeBestSelling($query)
    {
        return $query->orderBy('sales_count', 'desc');
    }

    /**
     * Scope for products that have duplicate SKUs
     */
    public function scopeWithDuplicateSkus($query)
    {
        return $query->whereIn('sku', function ($subQuery) {
            $subQuery->select('sku')
                ->from('products')
                ->whereNotNull('sku')
                ->where('sku', '!=', '')
                ->groupBy('sku')
                ->havingRaw('COUNT(*) > 1');
        });
    }
}
