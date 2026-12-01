<?php

namespace Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Notifications\Services\NotificationService;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Products\Http\Requests\ProductStoreRequest;
use Modules\Products\Http\Requests\ProductUpdateRequest;
use Modules\Products\Http\Resources\ProductCardResource;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductVariant;
use Modules\Products\Services\ProductStockService;
use Modules\Wishlist\Models\Wishlist;
use App\Support\CacheService;
use Modules\Products\Services\ProductActivityLogService;

class ProductsController extends Controller
{
    public function __construct(
        protected ProductStockService $productStockService,
        protected ProductActivityLogService $activityLogger,
    ) {}
    // لیست محصولات
    public function index(Request $request)
    {
        $query = Product::with(['categories', 'images', 'variants.values'])->latest();
        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%");
            });
        }
        if ($status = $request->get('status')) {
            $query->where(function ($q) use ($status) {
                $q->where('status', $status);
            });
        }
        $products = $query->paginate(15);
        return response()->json($products);
    }

    // ذخیره محصول
    public function store(ProductStoreRequest $request, NotificationService $notifications)
    {
        $data = $request->validated();

        // main_image
        if ($request->hasFile('main_image')) {
            $data['main_image'] = $request->file('main_image')->store('products/main', 'public');
        }
        // video
        if ($request->hasFile('video')) {
            $data['video'] = $request->file('video')->store('products/videos', 'public');
        }
        $product = Product::create($data);
        // 🆕 لاگ ثبت محصول
        $this->activityLogger->logProductCreated($product);
        // دسته‌بندی‌ها
        if (!empty($data['categories'])) {
            $product->categories()->sync($data['categories']);
        }
        // تصاویر اضافی
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $index => $image) {
                $path = $image->store('products/images', 'public');
                $product->images()->create([
                    'path'       => $path,
                    'alt'        => $product->title,
                    'sort_order' => $index,
                ]);
            }
        }
        // ساخت تنوع پیش فرض    
        $product->variants()->create([
            'price' => $product->price,
            'stock' => $product->stock,
            'sku' => $product->sku,
        ]);
        $notifications->create(
            "ثبت محصول",
            "محصول {$product->title} در سیستم ثبت شد",
            "notification_product",
            ['product' => $product->id]
        );
        $this->productStockService->sync($product);
        return response()->json($product->load('categories', 'images'));
    }
    // نمایش یک محصول
    public function show(Product $product)
    {
        $groupedSpecifications = $product->specifications->groupBy('id')->map(function ($group) {
            $first = $group->first();
            return [
                'id' => $first->id,
                'title' => $first->title,
                'created_at' => $first->created_at,
                'updated_at' => $first->updated_at,
                'values' => $group->pluck('pivot.specification_value_id')->toArray(), // فقط آرایه values
            ];
        })->values();
        $productArray = $product->load('categories', 'images', 'variants.values', 'specifications')->toArray();
        $productArray['specifications'] = $groupedSpecifications;

        return response()->json($productArray);
    }
    // آپدیت محصول
    public function update(ProductUpdateRequest $request, Product $product, NotificationService $notifications)
    {
        $data = $request->validated();
        // 🆕 اسنپ‌شات قبل از تغییر
        $original = $product->getOriginal();
        // main_image
        if ($request->hasFile('main_image')) {
            // حالت 2: فایل جدید اومده
            if ($product->main_image) {
                Storage::disk('public')->delete($product->main_image);
            }
            $data['main_image'] = $request->file('main_image')->store('products/main', 'public');
        } elseif ($request->filled('main_image') && is_string($request->main_image)) {
            // حالت 1: رشته ارسال شده (تصویر قبلی دست نخورده)
            $data['main_image'] = $product->main_image;
        } else {
            // حالت 3: هیچ چیزی نیومده → تصویر پاک بشه
            if ($product->main_image) {
                Storage::disk('public')->delete($product->main_image);
            }
            $data['main_image'] = null;
        }

        // video
        if ($request->hasFile('video')) {
            // حالت 2: فایل جدید اومده
            if ($product->video) {
                Storage::disk('public')->delete($product->video);
            }
            $data['video'] = $request->file('video')->store('products/videos', 'public');
        } elseif ($request->filled('video') && is_string($request->video)) {
            // حالت 1: رشته ارسال شده (ویدیو قبلی دست نخورده)
            $data['video'] = $product->video;
        } else {
            // حالت 3: هیچ چیزی نیومده → ویدیو پاک بشه
            if ($product->video) {
                Storage::disk('public')->delete($product->video);
            }
            $data['video'] = null;
        }
        $product->update($data);
        // 🆕 لاگ تغییرات محصول (بعد از update تا مقادیر جدید در دسترس باشن)
        $this->activityLogger->logProductUpdated($product, $original);
        // دسته‌بندی‌ها
        if (!empty($data['categories'])) {
            $product->categories()->sync($data['categories']);
        }
        // تصاویر حذف‌شده (لیست آیدی‌ها)
        if ($request->filled('deleted_images')) {
            $deletedIds = $request->input('deleted_images'); // [1,2,3,...]
            $oldImages = $product->images()->whereIn('id', $deletedIds)->get();
            foreach ($oldImages as $img) {
                Storage::disk('public')->delete($img->path);
                $img->delete();
            }
        }
        // تصاویر جدید
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $index => $image) {
                $path = $image->store('products/images', 'public');
                $product->images()->create([
                    'path'       => $path,
                    'alt'        => $product->title,
                    'sort_order' => $index,
                ]);
            }
        }
        $this->handleVariantsSyncAfterUpdate($product);

        $notifications->create(
            "ویرایش محصول",
            "محصول {$product->title} در سیستم ویرایش شد",
            "notification_product",
            ['product' => $product->id]
        );
        return response()->json($product->load('categories', 'images', 'variants'));
    }
    protected function handleVariantsSyncAfterUpdate(Product $product): void
    {
        $hasMultipleVariantsWithValues = $product->variants()
            ->whereHas('values') // واریانت‌هایی که حداقل یک value دارن
            ->count() > 1;

        if ($hasMultipleVariantsWithValues) {
            // حالت اول: چند واریانت واقعی (رنگ/سایز) → sync محصول از واریانت‌ها
            $this->productStockService->sync($product);
            return;
        }

        // ۲. حالت دوم: محصول چند واریانت واقعی نداره
        $simpleVariant = $product->variants()
            ->whereDoesntHave('values')
            ->first();
        $original = $simpleVariant;
        if ($simpleVariant) {
            // موجودی محصول رو به این واریانت بده
            $simpleVariant->update([
                'stock' => $product->stock,
                'price'    => $product->price ?? 0,
            ]);
            $this->productStockService->sync($product);
            $this->activityLogger->logVariantUpdated($simpleVariant, $original);

            return;
        }

        // ۳. حالت سوم: چنین واریانتی نداره → یکی بساز
        $product->variants()->create([
            'sku'      => $product->sku,
            'price'    => $product->price ?? 0,
            'stock'    => $product->stock ?? 0,
        ]);
    }
    // حذف محصول
    public function destroy(Product $product, NotificationService $notifications)
    {
        $order = OrderItem::where('product_id', $product->id)->exists();
        if ($order) {
            return response()->json([
                'message' => 'برای این محصول یک سفارش ثبت شده و قابل حذف نیست',
                'success' => false
            ], 403);
        }
        if ($product->main_image) {
            Storage::disk('public')->delete($product->main_image);
        }
        if ($product->video) {
            Storage::disk('public')->delete($product->video);
        }
        foreach ($product->images as $img) {
            Storage::disk('public')->delete($img->path);
            $img->delete();
        }

        $notifications->create(
            "حذف محصول",
            "محصول {$product->title} از سیستم حذف شد",
            "notification_product",
            ['product' => $product->id]
        );
        foreach ($product->variants as $variant) {
            $this->activityLogger->logVariantDeleted($variant);
            $variant->values()->detach(); // unlink attribute values
            $variant->delete();
        }
        // 🆕 لاگ حذف محصول
        $this->activityLogger->logProductDeleted($product);
        $product->delete();
        return response()->json(['message' => 'Product deleted successfully']);
    }
    public function search(Request $request)
    {
        $query = Product::with([
            'categories',
            'variants.values.attribute'
        ]);

        if ($search = trim((string) $request->get('search'))) {
            // نرمال‌سازی: فاصله‌های اضافی، ی/ک عربی، نیم‌فاصله
            $search = str_replace(['ي', 'ك', "\u{200C}"], ['ی', 'ک', ' '], $search);
            $words = array_filter(preg_split('/\s+/u', $search));

            $query->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->where('title', 'like', "%{$word}%");
                }
            });
        }

        $products = $query->take(15)->get();

        return response()->json(ProductCardResource::collection($products));
    }
    private function shouldCacheProductsList(Request $request): bool
    {
        if ($request->filled('search'))           return false;
        if ($request->filled('attribute_values')) return false;
        if ($request->filled('min_price'))        return false;
        if ($request->filled('max_price'))        return false;
        if ($request->filled('in_stock'))         return false;
        return true;
    }
    private function buildProductsCacheKey(Request $request): string
    {
        $params = [
            'category_ids' => null,
            'sort'         => $request->get('sort', 'newest'),
            'page'         => (int) $request->get('page', 1),
        ];

        if ($request->filled('category_ids')) {
            $ids = explode(',', $request->category_ids);
            sort($ids); // یکدست‌سازی ترتیب
            $params['category_ids'] = implode(',', $ids);
        }

        ksort($params);

        return 'products_list_' . md5(json_encode($params));
    }
    private function buildProductsQuery(Request $request)
    {
        $query = Product::with(['categories', 'variants.values.attribute'])->where('status', '!=', "draft")->latest();

        if ($search = trim((string) $request->get('search'))) {
            // نرمال‌سازی: فاصله‌های اضافی، ی/ک عربی، نیم‌فاصله
            $search = str_replace(['ي', 'ك', "\u{200C}"], ['ی', 'ک', ' '], $search);
            $words = array_filter(preg_split('/\s+/u', $search));

            $query->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->where('title', 'like', "%{$word}%");
                }
            });
        }
        if ($request->filled('category_ids')) {
            $categoryIds = explode(',', $request->category_ids);
            $query->whereHas('categories', function ($q) use ($categoryIds) {
                $q->whereIn('categories.id', $categoryIds);
            });
        }

        if ($request->filled('attribute_values')) {
            $query->when($request->filled('attribute_values'), function ($q) use ($request) {
                $valueIds = explode(',', $request->query('attribute_values'));
                $q->whereHas('variants.values', function ($q2) use ($valueIds) {
                    $q2->whereIn('attribute_values.id', $valueIds);
                });
            });
        }

        if ($request->filled('sort')) {
            $query->when($request->filled('sort'), function ($q) use ($request) {
                switch ($request->sort) {
                    case 'newest':
                        $q->latest(); // orderBy('created_at', 'desc')
                        break;
                    case 'cheapest':
                        $q->orderBy('price', 'asc');
                        break;

                    case 'expensive':
                        $q->orderBy('price', 'desc');
                        break;
                    case 'best_seller':
                        $q->withSum('orderItems as total_sold', 'quantity')
                            ->orderByDesc('total_sold');
                        break;
                }
            });
        }

        if ($minPrice = $request->get('min_price')) {
            $query->where(function ($q) use ($minPrice) {
                $q->where('price', '>=', $minPrice)
                    ->orWhereHas('variants', fn($v) => $v->where('price', '>=', $minPrice));
            });
        }
        if ($maxPrice = $request->get('max_price')) {
            $query->where(function ($q) use ($maxPrice) {
                $q->where('price', '<=', $maxPrice)
                    ->orWhereHas('variants', fn($v) => $v->where('price', '<=', $maxPrice));
            });
        }

        $onlyInStock = ($request->get('in_stock') == 1);
        if ($onlyInStock) {
            $query->where('status', 'published');
        } else {
            $query->orderByRaw("
            CASE
                WHEN status = 'published' THEN 0
                ELSE 1
            END ASC
        ");
        }
        return $query;
    }
    public function frontIndex(Request $request)
    {
        $shouldCache = $this->shouldCacheProductsList($request);

        if ($shouldCache) {
            $cacheKey = $this->buildProductsCacheKey($request);

            $products = CacheService::rememberWithTags(
                [CacheService::TAG_PRODUCTS],
                $cacheKey,
                CacheService::TTL_ONE_HOUR,
                fn() => $this->buildProductsQuery($request)->paginate(18)
            );
        } else {
            // کش نمی‌شه
            $products = $this->buildProductsQuery($request)->paginate(18);
        }



        return response()->json([
            'success' => true,
            'message' => 'لیست محصولات',
            'data'    => [
                'data'        => ProductCardResource::collection($products->items()),
                'current_page' => $products->currentPage(),
                'last_page'    => $products->lastPage(),
                'per_page'     => $products->perPage(),
                'total'        => $products->total(),
                'next_page_url' => $products->nextPageUrl(),
                'prev_page_url' => $products->previousPageUrl(),
            ],
        ]);
    }
    private function buildProductDetailPayload($id): array
    {
        $product = Product::with([
            'categories:id,title',
            'images:id,product_id,path',
            'variants.values.attribute',
            'specifications.values',
            'comments'
        ])
            ->withCount('variants')
            ->findOrFail($id);
        $variants = $product->variants;
        $specs = $product->specifications_with_values;

        // --- attributes آماده برای فرانت ---
        $attributesById = [];
        $attributeOrder = [];

        foreach ($variants as $variant) {
            $isAvailable = $variant->stock > 0;
            foreach ($variant->values as $value) {
                $attr = $value->attribute;
                if (!isset($attributesById[$attr->id])) {
                    $attributesById[$attr->id] = [
                        'id' => $attr->id,
                        'name' => $attr->name,
                        'values' => []
                    ];
                    $attributeOrder[] = $attr->id;
                }

                if (!isset($attributesById[$attr->id]['values'][$value->id])) {
                    $attributesById[$attr->id]['values'][$value->id] = [
                        'id' => $value->id,
                        'extra_value' => $value->extra_value,
                        'value' => $value->value,
                        'is_available' => $isAvailable
                    ];
                } else {
                    $attributesById[$attr->id]['values'][$value->id]['is_available'] =
                        $attributesById[$attr->id]['values'][$value->id]['is_available'] || $isAvailable;
                }
            }
        }

        foreach ($attributesById as $aid => $group) {
            $attributesById[$aid]['values'] = array_values($group['values']);
        }

        $attributes = [];
        foreach ($attributeOrder as $aid) {
            $attributes[] = $attributesById[$aid];
        }

        // --- ساخت nested_map تو در تو ---
        $nestedMap = [];
        foreach ($variants as $variant) {
            $valueData = $variant->values->map(function ($v) {
                return [
                    'value_id' => $v->id,
                    'attribute_id' => $v->attribute->id
                ];
            })->toArray();

            if (empty($valueData)) {
                continue;
            }

            usort($valueData, function ($a, $b) use ($attributeOrder) {
                $posA = array_search($a['attribute_id'], $attributeOrder);
                $posB = array_search($b['attribute_id'], $attributeOrder);
                return $posA - $posB;
            });

            $valueIds = array_column($valueData, 'value_id');

            $variantSummary = [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'price' => $variant->price,
                'stock' => $variant->stock,
                'is_available' => $variant->stock > 0,
                'values' => $variant->values->map(function ($v) {
                    return [
                        'id' => $v->id,
                        'attribute_id' => $v->attribute->id,
                        'attribute' => $v->attribute->title,
                        'value' => $v->value
                    ];
                })->values()
            ];

            $ref = &$nestedMap;
            foreach ($valueIds as $vid) {
                if (!isset($ref[$vid])) $ref[$vid] = [];
                $ref = &$ref[$vid];
            }
            $ref = $variantSummary;
            unset($ref);
        }
        $discount = null;
        if ($product->discount_value > 0) {
            if ($product->discount_type === 'percent') {
                $discount = round(($product->price * $product->discount_value) / 100, 2);
            } elseif ($product->discount_type === 'fixed') {
                $discount = $product->discount_value;
            }
        }
        return [
            'specifications' => $specs,
            'product' => [
                'id' => $product->id,
                'title' => $product->title,
                'video' => $product->video,
                'images' => $product->images,
                'discount' => $discount,
                'status' => $product->status,
                'description' => $product->description,
                'price' => $product->price,
                'discount_value' => $product->discount_value,
                'discount_type' => $product->discount_type,
                'final_price' => $product->final_price,
                'main_image' => $product->main_image,
            ],
            'attributes_order' => $attributeOrder,
            'attributes' => $attributes,
            'nested_map' => $nestedMap,
            'variants' => $variants->map(function ($variant) {
                return [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'price' => $variant->price,
                    'stock' => $variant->stock,
                    'is_available' => $variant->stock > 0,
                    'values' => $variant->values->map(function ($v) {
                        return [
                            'id' => $v->id,
                            'attribute_id' => $v->attribute->id,
                            'attribute' => $v->attribute->name,
                            'value' => $v->value
                        ];
                    })->values()
                ];
            })->values(),
        ];
    }
    public function frontDetail(Request $request, $id)
    {
        $user = $request->user();

        $cached = CacheService::remember(
            "product_detail_{$id}",
            CacheService::TTL_ONE_DAY,
            fn() => $this->buildProductDetailPayload($id)
        );

        $isInWishList = false;
        if ($user) {
            $isInWishList = Wishlist::where('user_id', $user->id)
                ->where('product_id', $id)
                ->exists();
        }

        return response()->json([
            'success' => true,
            'data' => array_merge($cached, [
                'wishlist' => $isInWishList,
            ]),
        ]);
    }
    public function similar($id)
    {
        $product = Product::with('categories:id')->findOrFail($id);
        $categoryIds = $product->categories->pluck('id');

        $with = [
            'images:id,product_id,path',
            'variants.values.attribute'
        ];

        $similar = Product::where('status', 'published')
            ->whereHas('categories', function ($q) use ($categoryIds) {
                $q->whereIn('categories.id', $categoryIds);
            })
            ->where('id', '!=', $product->id)
            ->with($with)
            ->limit(10)
            ->get();

        if ($similar->isEmpty()) {
            $similar = Product::where('status', 'published')
                ->where('id', '!=', $product->id)
                ->with($with)
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'similar_products' => ProductCardResource::collection($similar)
            ]
        ]);
    }
}
