<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Label;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Transliterator;
use App\Models\City;
use App\Models\Contact;
use App\Models\CustomerServiceRequest;
use App\Models\Setting;
use App\Models\State;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use App\Services\MailingService;

class PageController extends Controller
{
    public function home()
    {
        $productsPre = Product::active()->with('images')->orderBy('created_at', 'desc')->limit(12);
        $products = $productsPre->paginate(4);
        $categories = Category::active()->whereNull('parent_id')->with(['children' => function ($query) {
            $query->where('active', 1);
        }])->get();
        $banners = Banner::active()->whereTypeId(1)->orderBy('id')->get();
        $lateral = Banner::active()->whereTypeId(2)->orderBy('id')->get();
        // Removed hardcoded featured categories - now using API

        $context = compact('products', 'categories', 'banners', 'lateral');
        return view('pages.home', $context);
    }

    public function search(Request $request, $order = '1', $category_id = '0', $brand_id = '0')
    {
        $brands = Brand::whereActive(1)->orderBy('name')->get();
        $categories = Category::with('parent')->get();

        $transliterator = Transliterator::createFromRules(':: NFD; :: [:Mn:] Remove; :: NFC;');
        $q = $request->input('q');
        $q = $transliterator->transliterate($q);

        $params = compact('q', 'order', 'category_id', 'brand_id');

        // Split search query into individual words and filter out empty ones
        $searchWords = [];
        if ($q && trim($q) !== '') {
            $words = explode(' ', trim($q));
            foreach ($words as $word) {
                $word = trim($word);
                if ($word !== '' && strlen($word) >= 2) { // Only include words with 2+ characters
                    $searchWords[] = $word;
                }
            }
        }

        $productsQuery = Product::active()->with(['brand.vendor', 'inventories', 'categories', 'bonifications']);

        // Only apply search filter if we have valid search words
        if (!empty($searchWords)) {
            $searchTerm = strtolower(trim($q));
            $searchTermUnaccent = $transliterator->transliterate($searchTerm);
            
            // Add relevance score for prioritization
            // Priority: SKU exact (100) > SKU partial (90) > Name exact (80) > Name starts with (70) > Name contains (60) > Description (30) > Other (10)
            $productsQuery->selectRaw('products.*, 
                CASE 
                    WHEN LOWER(unaccent(sku)) = ? THEN 100
                    WHEN LOWER(unaccent(sku)) LIKE ? THEN 90
                    WHEN LOWER(unaccent(name)) = ? THEN 80
                    WHEN LOWER(unaccent(name)) LIKE ? THEN 70
                    WHEN LOWER(unaccent(name)) LIKE ? THEN 60
                    WHEN LOWER(unaccent(description)) LIKE ? OR LOWER(unaccent(short_description)) LIKE ? THEN 30
                    ELSE 10
                END as search_priority',
                [
                    $searchTermUnaccent,                    // SKU exact match
                    $searchTermUnaccent . '%',             // SKU starts with
                    $searchTermUnaccent,                   // Name exact match
                    $searchTermUnaccent . '%',             // Name starts with
                    '%' . $searchTermUnaccent . '%',       // Name contains
                    '%' . $searchTermUnaccent . '%',       // Description contains
                    '%' . $searchTermUnaccent . '%'        // Short description contains
                ]
            );
            
            $productsQuery->where(function ($query) use ($searchWords) {
                $isFirst = true;
                foreach ($searchWords as $word) {
                    if ($isFirst) {
                        // First word uses 'where' to start the condition - supporting partial matches
                        $query->where(function ($subQuery) use ($word) {
                            $subQuery->whereRaw("unaccent(name) ~* ?", [$word])
                                ->orWhereRaw("unaccent(description) ~* ?", [$word])
                                ->orWhereRaw("unaccent(short_description) ~* ?", [$word])
                                ->orWhereRaw("unaccent(sku) ~* ?", [$word])
                                ->orWhereHas('brand', function ($brandQuery) use ($word) {
                                    $brandQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                })
                                ->orWhereHas('brand.vendor', function ($vendorQuery) use ($word) {
                                    $vendorQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                });
                        });
                        $isFirst = false;
                    } else {
                        // Subsequent words use 'orWhere' for OR logic - supporting partial matches
                        $query->orWhere(function ($subQuery) use ($word) {
                            $subQuery->whereRaw("unaccent(name) ~* ?", [$word])
                                ->orWhereRaw("unaccent(description) ~* ?", [$word])
                                ->orWhereRaw("unaccent(short_description) ~* ?", [$word])
                                ->orWhereRaw("unaccent(sku) ~* ?", [$word])
                                ->orWhereHas('brand', function ($brandQuery) use ($word) {
                                    $brandQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                })
                                ->orWhereHas('brand.vendor', function ($vendorQuery) use ($word) {
                                    $vendorQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                });
                        });
                    }
                }
            });
        } else if ($q && trim($q) !== '') {
            // If search query exists but no valid words found, return no results
            $productsQuery->whereRaw('1 = 0');
        }

        if ($category_id) {
            $productsQuery->whereHas('categories', function ($query) use ($category_id) {
                $query->where('category_id', $category_id);
            });
        }

        if ($brand_id) {
            $productsQuery->where('brand_id', $brand_id);
        }

        // Update brand filtering to match the same search logic
        if (!empty($searchWords)) {
            $productBrandIds = Product::active()
                ->with(['brand.vendor'])
                ->where(function ($query) use ($searchWords) {
                    $isFirst = true;
                    foreach ($searchWords as $word) {
                        if ($isFirst) {
                            $query->where(function ($subQuery) use ($word) {
                                $subQuery->whereRaw("unaccent(name) ~* ?", [$word])
                                    ->orWhereRaw("unaccent(description) ~* ?", [$word])
                                    ->orWhereRaw("unaccent(short_description) ~* ?", [$word])
                                    ->orWhereRaw("unaccent(sku) ~* ?", [$word])
                                    ->orWhereHas('brand', function ($brandQuery) use ($word) {
                                        $brandQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                    })
                                    ->orWhereHas('brand.vendor', function ($vendorQuery) use ($word) {
                                        $vendorQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                    });
                            });
                            $isFirst = false;
                        } else {
                            $query->orWhere(function ($subQuery) use ($word) {
                                $subQuery->whereRaw("unaccent(name) ~* ?", [$word])
                                    ->orWhereRaw("unaccent(description) ~* ?", [$word])
                                    ->orWhereRaw("unaccent(short_description) ~* ?", [$word])
                                    ->orWhereRaw("unaccent(sku) ~* ?", [$word])
                                    ->orWhereHas('brand', function ($brandQuery) use ($word) {
                                        $brandQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                    })
                                    ->orWhereHas('brand.vendor', function ($vendorQuery) use ($word) {
                                        $vendorQuery->whereRaw("unaccent(name) ~* ?", [$word]);
                                    });
                            });
                        }
                    }
                })
                ->pluck('brand_id')->toArray();
        } else {
            // If no search words, get all brand IDs for active products
            $productBrandIds = Product::active()->pluck('brand_id')->toArray();
        }

        $brands = $brands->filter(fn($brand) => in_array($brand->id, $productBrandIds));

        // Determine user's mapped bodega code for availability sorting
        $bodegaCode = $this->getUserBodegaCode();
        if (!$bodegaCode) {
            $bodegaCode = 'MDTAT'; // Default for non-authenticated users
        }

        // Check if using default ordering (order = '1' is default for search)
        $isDefaultOrdering = ($order == '1' || !$order);

        // Push unavailable products to end only when using default ordering
        // Get all products, sort by availability, then paginate
        if ($isDefaultOrdering) {
            // Always prioritize by search relevance first (if searching)
            if (!empty($searchWords)) {
                $productsQuery->orderBy('search_priority', 'desc');
            }
            
            // Apply default ordering
            $productsQuery = $productsQuery->orderBy('created_at', 'desc');
            
            // Get all products first (without pagination)
            $allProducts = $productsQuery->get();
            
            // Sort to push unavailable products to end
            $sortedProducts = $this->sortProductsByAvailability($allProducts, $bodegaCode);
            
            // Now paginate the sorted collection
            $perPage = 15; // Default pagination size
            $currentPage = request()->get('page', 1);
            $offset = ($currentPage - 1) * $perPage;
            $itemsForCurrentPage = $sortedProducts->slice($offset, $perPage)->values();
            
            $products = new \Illuminate\Pagination\LengthAwarePaginator(
                $itemsForCurrentPage,
                $sortedProducts->count(),
                $perPage,
                $currentPage,
                [
                    'path' => request()->url(),
                    'pageName' => 'page',
                ]
            );
        } else {
            // User-selected ordering - apply ordering and paginate normally
            // Always prioritize by search relevance first (if searching)
            if (!empty($searchWords)) {
                $productsQuery->orderBy('search_priority', 'desc');
            }
            
            switch ($order) {
                case 1:
                    $products = $productsQuery->orderBy('created_at', 'desc')->paginate();
                    break;
                case 2:
                    $products = $productsQuery->orderBy('price', 'asc')->paginate();
                    break;
                case 3:
                    $products = $productsQuery->orderBy('price', 'desc')->paginate();
                    break;
                case 4:
                    $products = $productsQuery->orderBy('name', 'asc')->paginate();
                    break;
                case 5:
                    $products = $productsQuery->orderBy('name', 'desc')->paginate();
                    break;
                case 6:
                    $products = $productsQuery->orderBy('sales_count', 'desc')->paginate();
                    break;
                default:
                    $products = $productsQuery->paginate();
                    break;
            }
        }

        $categoriesArray = [];
        foreach ($products as $item) {
            $values = $item->categories()->pluck('id')->toArray();
            $categoriesArray = array_merge($categoriesArray, $values);
        }

        $categories = $categories->filter(fn($category) => in_array($category->id, $categoriesArray));

        return view('pages.search', compact('products', 'brands', 'categories', 'params', 'bodegaCode'));
    }


    public function product($slug)
    {
        $product = Product::query()
            ->active()
            ->with([
                'brand.vendor',
                'related.images',
                'related.brand.vendor',
                'related.bonifications',
                'related.categories',
                'related.tags',
                'related.items',
                'items',
                'variation',
                'labels',
                'inventories',
                'bonifications',
                'categories',
                'images',
                'tags',
            ])
            ->where('slug', $slug)->firstOrFail();
        
        // Get related products for "Complementa tu compra" section
        $related = $product->related;
        if (!$related->count()) {
            $related = Product::active()
                ->with(['brand.vendor', 'images', 'bonifications', 'categories', 'tags', 'items'])
                ->where('brand_id', $product->brand_id)
                ->where('id', '!=', $product->id)
                ->limit(4)
                ->get();
        }

        $quantity = $product->step;

        $cart = session()->get('cart');
        if ($cart) {
            $product_id = $product->id;
            //check if product_id exists in cart  array_key_exists
            if (array_key_exists($product_id, $cart)) {
                $quantity = $cart[$product_id]['quantity'];
            }
        }

        $lateral = Banner::active()->whereTypeId(2)->orderBy('id')->get();
        $intermedio = Banner::active()->whereTypeId(3)->orderBy('id')->get();

        // Determine user's mapped bodega code (match catalog pages: MDTAT when unset)
        $bodegaCode = $this->getUserBodegaCode();
        if (! $bodegaCode) {
            $bodegaCode = 'MDTAT';
        }

        $context = compact('product', 'related', 'quantity', 'lateral', 'intermedio', 'bodegaCode');

        return view('pages.product', $context);
    }

    public function category($slug, $slug2 = '0', $order = '1', $category_id = '0', $brand_id = '0')
    {
        $brands = Brand::whereActive(1)->orderBy('name')->get();
        $categories = Category::with('parent')->get();
        $params = compact('slug', 'slug2', 'order', 'category_id', 'brand_id');

        $category = $slug2
            ? Category::with('parent')->where('slug', $slug2)->firstOrFail()
            : Category::with('children')->where('slug', $slug)->firstOrFail();


        if ($slug2) {
            $productsQuery = Product::active()->with(['brand.vendor', 'inventories', 'categories', 'bonifications'])->whereHas('categories', function ($query) use ($category) {
                $query->where('category_id', $category->id);
            });
        } else {
            $ids = $category->children->pluck('id')->toArray();
            $ids[] = $category->id;

            $productsQuery = Product::active()->with(['brand.vendor', 'inventories', 'categories', 'bonifications'])->whereHas('categories', function ($query) use ($ids) {
                $query->whereIn('category_id', $ids);
            });
        }

        if ($category_id) {
            $productsQuery->whereHas('categories', function ($query) use ($category_id) {
                $query->where('category_id', $category_id);
            });
        }

        if ($brand_id) {
            $productsQuery->where('brand_id', $brand_id);
        }

        $productBrandIds = (clone $productsQuery)->pluck('brand_id')->unique()->toArray();

        $brands = $brands->filter(fn($brand) => in_array($brand->id, $productBrandIds));

        // Determine user's mapped bodega code for availability sorting
        $bodegaCode = $this->getUserBodegaCode();
        if (!$bodegaCode) {
            $bodegaCode = 'MDTAT'; // Default for non-authenticated users
        }

        // Apply sorting - use category default if order is 0 or not specified
        $isDefaultOrdering = ($order == '0' || !$order);
        if ($isDefaultOrdering) {
            // Use category's default sorting
            $sortOrder = $category->default_sort_order ?? 'most_recent';
            $productsQuery = $this->applyCategorySorting($productsQuery, $sortOrder);
        } else {
            // Use user-selected sorting
            switch ($order) {
                case 1:
                    $productsQuery = $productsQuery->orderBy('created_at', 'desc');
                    break;
                case 2:
                    $productsQuery = $productsQuery->orderBy('price', 'asc');
                    break;
                case 3:
                    $productsQuery = $productsQuery->orderBy('price', 'desc');
                    break;
                case 4:
                    $productsQuery = $productsQuery->orderBy('name', 'asc');
                    break;
                case 5:
                    $productsQuery = $productsQuery->orderBy('name', 'desc');
                    break;
                case 6:
                    $productsQuery = $productsQuery->orderBy('sales_count', 'desc');
                    break;
                default:
                    $productsQuery = $productsQuery->orderBy('created_at', 'desc');
                    break;
            }
        }

        // Handle highlighting and get final products
        // If default ordering, we need to get all products, sort by availability, then paginate
        if ($isDefaultOrdering) {
            // Get all products first (without pagination)
            $allProducts = $this->getProductsWithHighlighting($category, $productsQuery, $order, $category_id, $brand_id, true);
            
            // Sort to push unavailable products to end
            $sortedProducts = $this->sortProductsByAvailability($allProducts, $bodegaCode);
            
            // Now paginate the sorted collection
            $perPage = 15; // Default pagination size
            $currentPage = request()->get('page', 1);
            $offset = ($currentPage - 1) * $perPage;
            $itemsForCurrentPage = $sortedProducts->slice($offset, $perPage)->values();
            
            $products = new \Illuminate\Pagination\LengthAwarePaginator(
                $itemsForCurrentPage,
                $sortedProducts->count(),
                $perPage,
                $currentPage,
                [
                    'path' => request()->url(),
                    'pageName' => 'page',
                ]
            );
        } else {
            // User-selected ordering - get products, sort by availability, then paginate
            $allProducts = $this->getProductsWithHighlighting($category, $productsQuery, $order, $category_id, $brand_id, true);
            
            // Sort to push unavailable products to end (secondary sort after user's selected ordering)
            $sortedProducts = $this->sortProductsByAvailability($allProducts, $bodegaCode);
            
            // Now paginate the sorted collection
            $perPage = 15; // Default pagination size
            $currentPage = request()->get('page', 1);
            $offset = ($currentPage - 1) * $perPage;
            $itemsForCurrentPage = $sortedProducts->slice($offset, $perPage)->values();
            
            $products = new \Illuminate\Pagination\LengthAwarePaginator(
                $itemsForCurrentPage,
                $sortedProducts->count(),
                $perPage,
                $currentPage,
                [
                    'path' => request()->url(),
                    'pageName' => 'page',
                ]
            );
        }

        $categoriesArray = [];
        foreach ($products as $item) {
            $values = $item->categories()->pluck('id')->toArray();
            $categoriesArray = array_merge($categoriesArray, $values);
        }

        $categories = $categories->filter(fn($category) => in_array($category->id, $categoriesArray));

        return view('pages.category', compact('products', 'brands', 'categories', 'params', 'category', 'bodegaCode'));
    }

    public function label($slug)
    {
        $label = Label::whereActive(1)->where('slug', $slug)->firstOrFail();
        $products = $label->products()->with(['brand.vendor', 'bonifications'])->paginate();
        $context = compact('label', 'products');
        return view('pages.label', $context);
    }

    public function brands()
    {
        $brands = Brand::whereActive(1)->orderBy('name')->get();
        $context = compact('brands');
        return view('pages.brands', $context);
    }


    public function brand($slug)
    {
        $brand = Brand::whereActive(1)->where('slug', $slug)->firstOrFail();
        $products = $brand->products()->with(['brand.vendor', 'bonifications'])->paginate();
        $context = compact('brand', 'products');
        return view('pages.brand', $context);
    }


    public function form()
    {
        $states = State::orderBy('name')->pluck('name', 'id')->prepend('Selecciona departamento', '');
        $cities = City::forRegistration()->orderBy('name')->pluck('name', 'id')->prepend('Selecciona tu ciudad', '');
        return view('pages.form', compact('cities', 'states'));
    }

    public function form_post(Request $request)
    {
        $validated = $request->validate([
            'reg_person_type' => 'required|in:natural,juridica',
            'reg_nit'         => 'required',
            'reg_name'        => 'required',
            'reg_email'       => 'required|email',
            'reg_phone'       => 'required',
            'reg_department'  => 'required|string',
            'reg_city_id'     => 'required|exists:cities,id',
            'reg_address'     => 'required|string',
            'terms_accepted'  => 'required|accepted',
            'documents'       => 'nullable|array|max:10',
            'documents.*'     => 'file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        $documentPaths = [];
        if ($request->hasFile('documents')) {
            foreach ($request->file('documents') as $file) {
                $documentPaths[] = $file->store('contact-documents', 'public');
            }
        }

        $contactData = [
            'person_type'    => $validated['reg_person_type'],
            'name'           => $validated['reg_name'],
            'email'          => $validated['reg_email'],
            'phone'          => $validated['reg_phone'],
            'city_id'        => $validated['reg_city_id'],
            'department'     => $validated['reg_department'],
            'nit'            => $validated['reg_nit'],
            'address'        => $validated['reg_address'],
            'terms_accepted' => true,
            'documents'      => $documentPaths,
            'status'         => 'interesado',
        ];

        Contact::create($contactData);

        return back()->with('success', 'Solicitud enviada correctamente. Nos pondremos en contacto contigo pronto.');
    }

    public function customerService()
    {
        $contact = [
            'address' => Setting::getByKeyWithDefault(
                'customer_service_address',
                'Cra. 67 #1 S-92, Guayabal, Medellín, Antioquia'
            ),
            'phone' => Setting::getByKeyWithDefault('customer_service_phone', '44488090'),
            'whatsapp' => Setting::getByKeyWithDefault('customer_service_whatsapp', ''),
            'whatsapp_note' => Setting::getByKeyWithDefault(
                'customer_service_whatsapp_note',
                ''
            ),
        ];

        return view('pages.customer-service', compact('contact'));
    }

    public function customerServiceStore(Request $request)
    {
        $validated = $request->validate([
            'full_name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'city' => 'required|string|max:120',
            'phone' => 'required|string|max:50',
            'request_type' => 'required|in:pregunta,queja,reclamo',
            'subject' => 'required|string|max:255',
            'message' => 'required|string|max:5000',
        ]);

        $pqrs = CustomerServiceRequest::create($validated);

        try {
            $emailSent = app(MailingService::class)->sendCustomerServiceRequestNotification($pqrs);
        } catch (\Throwable $e) {
            \Log::error('PQRS email dispatch failed', [
                'request_id' => $pqrs->id,
                'error' => $e->getMessage(),
            ]);
            $emailSent = false;
        }

        if (! $emailSent) {
            return back()->with(
                'warning',
                'Tu solicitud fue registrada, pero tuvimos un problema notificando al equipo de servicio. Si es urgente, contáctanos por teléfono o WhatsApp.'
            );
        }

        return back()->with('success', 'Tu solicitud fue enviada correctamente. Te contactaremos pronto.');
    }

    /**
     * AJAX endpoint: check if a NIT/cédula or email already belongs to an existing user.
     */
    public function checkExistingClient(Request $request)
    {
        $request->validate([
            'nit' => 'nullable|string',
            'email' => 'nullable|email',
        ]);

        $exists = false;
        if ($request->nit) {
            $exists = User::where('document', $request->nit)->exists();
        }
        if (!$exists && $request->email) {
            $exists = User::where('email', $request->email)->exists();
        }

        return response()->json(['exists' => $exists]);
    }

    /**
     * AJAX endpoint: get cities for a given state (department).
     */
    public function citiesByState(Request $request)
    {
        $request->validate(['state_id' => 'required|exists:states,id']);

        $cities = City::where('state_id', $request->state_id)
            ->active()
            ->orderBy('name')
            ->pluck('name', 'id');

        return response()->json($cities);
    }

    private function getUserBodegaCode(): ?string
    {
        if (!Auth::check()) {
            return null;
        }

        /** @var User $user */
        $user = Auth::user();

        // Any signed-in profile building an order for a selected client
        // (seller, supervisor, supernumerario or admin) sees that client's
        // warehouse, not the viewer's own city. Guests have no client
        // context: getUserBodegaCode() returns null and callers default to
        // MDTAT explicitly — that default must never apply when a client
        // is selected.
        $clientId = session()->get('user_id');
        if ($clientId && (int) $clientId !== (int) $user->id && ($user->isStaffSeller() || $user->hasRole('admin'))) {
            $client = User::query()->find((int) $clientId);
            if ($client) {
                return $client->catalogBodegaCode();
            }
        }

        return $user->catalogBodegaCode();
    }

    /**
     * Apply category-specific sorting to a query
     */
    private function applyCategorySorting($query, $sortOrder)
    {
        switch ($sortOrder) {
            case 'most_recent':
                return $query->orderBy('created_at', 'desc');
            case 'price_asc':
                return $query->orderBy('price', 'asc');
            case 'price_desc':
                return $query->orderBy('price', 'desc');
            case 'name_asc':
                return $query->orderBy('name', 'asc');
            case 'name_desc':
                return $query->orderBy('name', 'desc');
            case 'best_selling':
                return $query->orderBy('sales_count', 'desc');
            default:
                return $query->orderBy('created_at', 'desc');
        }
    }

    /**
     * Sort products collection to push unavailable products to the end
     * Sorts ALL products first - ensures available products appear first across all pages
     */
    private function sortProductsByAvailability($products, ?string $bodegaCode = null): \Illuminate\Support\Collection
    {
        if (!$bodegaCode) {
            $bodegaCode = 'MDTAT'; // Default for non-authenticated users
        }

        // Sort products: available first, unavailable last
        return $products->sortBy(function ($product) use ($bodegaCode) {
            // Check if product is unavailable
            if ($product->isInventoryManaged()) {
                $orderableStock = $product->getOrderableStockForBodega($bodegaCode);
                // Return 1 for unavailable (will be sorted last), 0 for available
                return $orderableStock <= 0 ? 1 : 0;
            }
            // Products not inventory managed are always available
            return 0;
        })->values();
    }

    /**
     * Get products with highlighting applied
     * @param bool $returnCollection If true, returns collection instead of paginator
     */
    private function getProductsWithHighlighting($category, $productsQuery, $order, $category_id, $brand_id, bool $returnCollection = false)
    {
        // If highlighting is disabled for this category, return normal pagination or collection
        if (!$category->enable_highlighting) {
            return $returnCollection 
                ? $productsQuery->with('inventories')->get()
                : $productsQuery->with('inventories')->paginate();
        }

        // Get all products first (always get collection when highlighting is enabled)
        $allProducts = $productsQuery->with('inventories')->get();

        // Get highlighted products
        $highlightedProductIds = [];
        $highlightedByBrandIds = [];

        // Get specifically highlighted products (up to 4 positions)
        $specificHighlights = $category->highlightedProducts()
            ->with('product')
            ->orderBy('position')
            ->get();

        foreach ($specificHighlights as $highlight) {
            if ($highlight->product) {
                $highlightedProductIds[] = $highlight->product->id;
            }
        }

        // Get products from highlighted brands
        if (!empty($category->highlighted_brand_ids)) {
            $brandHighlights = $allProducts->whereIn('brand_id', $category->highlighted_brand_ids)
                ->whereNotIn('id', $highlightedProductIds); // Exclude already highlighted products

            foreach ($brandHighlights as $product) {
                $highlightedByBrandIds[] = $product->id;
            }
        }

        // Separate highlighted and regular products
        $highlighted = $allProducts->whereIn('id', array_merge($highlightedProductIds, $highlightedByBrandIds));
        $regular = $allProducts->whereNotIn('id', array_merge($highlightedProductIds, $highlightedByBrandIds));

        // Sort highlighted products by position (specific highlights first, then brand highlights)
        $sortedHighlighted = collect();

        // Add specifically highlighted products in position order
        foreach ($highlightedProductIds as $productId) {
            $product = $highlighted->where('id', $productId)->first();
            if ($product) {
                $sortedHighlighted->push($product);
            }
        }

        // Add brand highlighted products
        foreach ($highlightedByBrandIds as $productId) {
            $product = $highlighted->where('id', $productId)->first();
            if ($product) {
                $sortedHighlighted->push($product);
            }
        }

        // Merge highlighted and regular products
        $finalProducts = $sortedHighlighted->merge($regular);

        // Return collection if requested, otherwise paginate
        if ($returnCollection) {
            return $finalProducts;
        }

        // Create a paginator manually
        $perPage = 15; // Default pagination size
        $currentPage = request()->get('page', 1);
        $offset = ($currentPage - 1) * $perPage;
        $itemsForCurrentPage = $finalProducts->slice($offset, $perPage)->values();

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $itemsForCurrentPage,
            $finalProducts->count(),
            $perPage,
            $currentPage,
            [
                'path' => request()->url(),
                'pageName' => 'page',
            ]
        );
    }
}
