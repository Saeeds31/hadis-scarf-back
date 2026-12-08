<?php

namespace Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\Services\NotificationService;
use Modules\Orders\Models\OrderItem;
use Modules\Products\Http\Requests\ProductVariantStoreRequest;
use Modules\Products\Http\Requests\ProductVariantUpdateRequest;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductVariant;
use Modules\Products\Services\ProductActivityLogService;
use Modules\Products\Services\ProductStockService;

class ProductVariantController extends Controller
{
    public function __construct(
        protected ProductStockService $productStockService,
        protected ProductActivityLogService $activityLogger,
    ) {}
    // لیست واریانت‌های یک محصول
    public function index($id)
    {
        $product = Product::findOrFail($id);
        return response()->json($product->variants()->with('values')->get());
    }

    // ایجاد واریانت
    public function store(ProductVariantStoreRequest $request, Product $product, NotificationService $notifications)
    {
        // حذف تنوع پیشفرض که در کنترلر محصول متد استور ساخته شده
        $data = $request->validated();
        $product->variants()->delete();
        $variants = [];
        foreach ($data['variants'] as $variantData) {
            $variant = $product->variants()->create([
                'sku'   => $variantData['sku'] ?? null,
                'admin_note'   => $variantData['admin_note'] ?? null,
                'price' => $variantData['price'],
                'stock' => $variantData['stock'] ?? 0,
            ]);
            $variant->values()->sync($variantData['values']);
            $variants[] = $variant->load('values');
        }
        $notifications->create(
            "ثبت تنوع محصول",
            "تنوع محصول {$product->title} در سیستم ثبت شد",
            "notification_product",
            ['product' => $product->id, 'variant' => $variant->id]
        );
        $this->productStockService->sync($product);

        return response()->json($variants);
    }

    // نمایش یک واریانت
    public function show(Product $product, ProductVariant $variant)
    {
        if ($variant->product_id !== $product->id) {
            return response()->json(['error' => 'تنوع به این محصول متعلق نیست'], 403);
        }

        return response()->json($variant->load('values'));
    }

    // آپدیت واریانت
    public function update(ProductVariantUpdateRequest $request, Product $product, ProductVariant $variant, NotificationService $notifications)
    {
        if ($variant->product_id !== $product->id) {
            return response()->json(['error' => 'تنوع به این محصول متعلق نیست'], 403);
        }

        $data = $request->validated();

        $variant->update($data);

        if (!empty($data['values'])) {
            $variant->values()->sync($data['values']);
        }
        $notifications->create(
            "ویرایش محصول",
            "تنوع محصول {$product->title} در سیستم ویرایش شد",
            "notification_product",
            ['product' => $product->id, 'variant' => $variant->id]
        );
        $this->productStockService->sync($product);
        return response()->json($variant->load('values'));
    }

    // حذف واریانت
    public function destroy(Product $product, ProductVariant $variant, NotificationService $notifications)
    {
        if ($variant->product_id !== $product->id) {
            return response()->json(['error' => 'تنوع به این محصول متعلق نیست'], 403);
        }
        $order = OrderItem::where('product_variant_id', $variant->id)->exists();
        if ($order) {
            return response()->json([
                'message' => 'برای این تنوع یک سفارش ثبت شده و قابل حذف نیست',
                'success' => false
            ], 403);
        }
        $notifications->create(
            "حذف تنوع محصول",
            "تنوع محصول {$product->title} از سیستم حذف شد",
            "notification_product",
            ['product' => $product->id, 'variant' => $variant->id]
        );
        $variant->delete();
        return response()->json(['message' => 'Variant deleted successfully']);
    }
    public function updateAll(Request $request, Product $product, NotificationService $notifications)
    {
        $data = $request->validate([
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|exists:product_variants,id',
            'variants.*.sku' => 'nullable|string|max:255',
            'variants.*.price' => 'exclude_if:variants,[]|required|numeric',
            'variants.*.stock' => 'nullable|integer',
            'variants.*.admin_note' => 'nullable|string|min:3',
            'variants.*.values' => 'exclude_if:variants,[]|required|array',
            'variants.*.values.*' => 'exists:attribute_values,id',
        ]);
        return DB::transaction(function () use ($data, $product, $notifications) {
            // ============================================================
            // ۰. اگه variants خالی ارسال شد: حذف همه تنوع‌ها + ساخت تنوع فیک
            // ============================================================
            if (empty($data['variants'])) {
                // حذف همه واریانت‌ها (با چک سفارش)
                foreach ($product->variants()->get() as $variant) {
                    $this->safeDeleteVariant($variant);
                }

                // ساخت تنوع فیک جدید
                $fakeVariant = $product->variants()->create([
                    'price'    => $product->price,
                    'admin_note'   =>  null,
                    'stock'    => $product->stock ?? 0,
                    'sku'      => $product->sku,
                ]);

                $this->productStockService->sync($product);

                $notifications->create(
                    "ویرایش تنوع‌های محصول",
                    "تنوع‌های محصول {$product->title} ویرایش شد",
                    "notification_product",
                    ['product' => $product->id]
                );

                return response()->json([$fakeVariant->load('values')]);
            }
            // ============================================================
            // ۱. حذف واریانت پیش‌فرض فیک  values خالی
            // ============================================================
            $fakeVariants = $product->variants()
                ->whereDoesntHave('values')
                ->get();

            // فقط اگه دقیقاً یکی بود، به عنوان fake حذفش کن
            if ($fakeVariants->count() === 1) {
                $this->safeDeleteVariant($fakeVariants->first());
            }

            // ============================================================
            // ۲. حذف واریانت‌های  که توی درخواست نیومدن
            // ============================================================
            $sentVariantIds = collect($data['variants'])
                ->pluck('id')
                ->filter()
                ->toArray();

            $variantsToDelete = $product->variants()
                ->whereHas('values')  // فقط واریانت‌هایی که values دارند
                ->whereNotIn('id', $sentVariantIds)
                ->get();

            foreach ($variantsToDelete as $variantToDelete) {
                $this->activityLogger->logVariantDeleted($variantToDelete);
                $this->safeDeleteVariant($variantToDelete);
            }

            // ============================================================
            // ۳. آپدیت/ایجاد واریانت‌های ارسال‌شده 
            // ============================================================
            $variants = [];

            foreach ($data['variants'] as $variantData) {
                if (!empty($variantData['id'])) {
                    // واریانت قدیمی -> آپدیت
                    $variant = ProductVariant::where('product_id', $product->id)
                        ->where('id', $variantData['id'])
                        ->firstOrFail();
                    // 🆕 اسنپ‌شات قبل از تغییر
                    $original = $variant->getOriginal();
                    $variant->update([
                        'sku'   => $variantData['sku'] ?? null,
                        'admin_note'   => $variantData['admin_note'] ?? null,
                        'price' => $variantData['price'],
                        'stock' => $variantData['stock'] ?? 0,
                    ]);
                    $this->activityLogger->logVariantUpdated($variant, $original);
                } else {
                    // واریانت جدید -> ایجاد
                    $variant = $product->variants()->create([
                        'sku'   => $variantData['sku'] ?? null,
                        'admin_note'   => $variantData['admin_note'] ?? null,
                        'price' => $variantData['price'],
                        'stock' => $variantData['stock'] ?? 0,
                    ]);
                    // 🆕 لاگ ثبت تنوع جدید
                    $this->activityLogger->logVariantCreated($variant);
                }

                $variant->values()->sync($variantData['values']);
                $variants[] = $variant->load('values');
            }

            // ============================================================
            // ۴. sync نهایی موجودی محصول
            // ============================================================
            $this->productStockService->sync($product);


            $notifications->create(
                "ویرایش تنوع‌های محصول",
                "تنوع‌های محصول {$product->title} ویرایش شد",
                "notification_product",
                ['product' => $product->id]
            );

            return response()->json($variants);
        });
    }
    protected function safeDeleteVariant(ProductVariant $variant): void
    {
        $usageCount = OrderItem::where('product_variant_id', $variant->id)->count();

        if ($usageCount > 0) {
            throw new \Exception(
                "تنوع با شناسه {$variant->id} (SKU: {$variant->sku}) در {$usageCount} سفارش استفاده شده و قابل حذف نیست."
            );
        }

        // حذف pivot values
        $variant->values()->detach();

        // حذف خود واریانت
        $variant->delete();
    }
}
