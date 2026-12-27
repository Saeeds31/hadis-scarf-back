<?php

namespace Modules\CardTransfer\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Addresses\Models\Address;
use Modules\CardTransfer\Models\CardTransferReceipt;
use Modules\Cart\Models\Cart;
use Modules\Club\Services\ClubService;
use Modules\Orders\Models\Order;
use Modules\Products\Services\ProductStockService;
use Modules\Wallet\Services\WalletService;
use Modules\Coupons\Services\CouponService;
use Modules\Products\Models\ProductVariant;
use Modules\Settings\Models\Setting;
use Modules\Shipping\Models\Shipping;
use Modules\Shipping\Services\ShippingService;

class CardTransferController extends Controller
{
    protected ProductStockService $productStockService;
    protected ClubService $clubService;
    protected SmsService $smsService;


    public function __construct(ProductStockService $productStockService, ClubService $clubService, SmsService $smsService)
    {
        $this->productStockService = $productStockService;
        $this->clubService = $clubService;
        $this->smsService = $smsService;
    }
    /**
     * لیست رسیدهای کارت به کارت برای ادمین
     */
    public function index(Request $request)
    {
        $query = CardTransferReceipt::with([
            'order',
            'order.user',
            'order.items',
            'admin'
        ])
            ->orderBy('created_at', 'desc');

        // فیلتر بر اساس وضعیت
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        // فیلتر بر اساس کد سفارش
        if ($request->has('order_id') && $request->order_id) {
            $query->whereHas('order', function ($q) use ($request) {
                $q->where('id', $request->order_id);
            });
        }

        $receipts = $query->paginate($request->per_page ?? 15);

        return response()->json([
            'success' => true,
            'data' => $receipts->items(),
            'meta' => [
                'current_page' => $receipts->currentPage(),
                'last_page' => $receipts->lastPage(),
                'per_page' => $receipts->perPage(),
                'total' => $receipts->total(),
            ]
        ]);
    }

    /**
     * نمایش یک رسید
     */
    public function show($id)
    {
        $receipt = CardTransferReceipt::with([
            'order',
            'order.user',
            'order.items',
            'admin'
        ])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $receipt
        ]);
    }
    /**
     * ثبت سفارش کارت به کارت
     */
    public function store(Request $request)
    {
        $user = $request->user();

        // اعتبارسنجی
        $request->validate([
            'address_id' => 'required|exists:addresses,id',
            'shipping_id' => 'required|exists:shippings,id',
            'coupon_code' => 'nullable|string',
            'source' => 'nullable|in:google,torob,instagram,emalls,snapp,direct,referral,other',
        ]);

        // دریافت آدرس
        $address = Address::with(['city', 'province'])
            ->where('user_id', $user->id)
            ->findOrFail($request->address_id);

        // دریافت سبد خرید
        $cartItems = Cart::with(['variant', 'variant.product'])
            ->where('user_id', $user->id)
            ->get();

        if ($cartItems->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'سبد خرید خالی است'
            ], 422);
        }

        // محاسبه سابتوتال
        $subtotal = $cartItems->sum(fn($item) => $item->price_final * $item->quantity);

        // بررسی کوپن
        $discountAmount = 0;
        $coupon = null;

        if ($request->filled('coupon_code')) {
            $couponResult = (new CouponService)->validateAndCalculate(
                $request->coupon_code,
                $subtotal,
                $user->id
            );

            if (!$couponResult['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $couponResult['message']
                ], 422);
            }

            $discountAmount = $couponResult['discount'];
            $coupon = $couponResult['coupon'];
        }

        // محاسبه هزینه حمل و نقل
        $shippingMethod = Shipping::findOrFail($request->shipping_id);
        $shippingCost = (new ShippingService)->calculateCost(
            $request->shipping_id,
            $address->province_id,
            $address->city_id,
            $subtotal
        );
        $packaging_cost = Setting::where('key', 'packaging_cost')->first()?->value ?? 0;
        // محاسبه مبلغ نهایی
        $total = $subtotal - $discountAmount + $shippingCost + $packaging_cost;
        $club_volume_discount = $this->clubService->calculateVolumeDiscount($cartItems, $total);
        $total = $total - $club_volume_discount['discount_amount'];

        // ================================================================
        // ★ شروع تراکنش با قفل کامل ★
        // ================================================================

        return DB::transaction(function () use (
            $user,
            $cartItems,
            $subtotal,
            $discountAmount,
            $shippingCost,
            $total,
            $request,
            $coupon,
            $shippingMethod,
            $address,
            $club_volume_discount,
            $packaging_cost
        ) {
            // گرفتن ID همه تنوع‌ها
            $variantIds = $cartItems->pluck('variant.id')->unique()->toArray();

            // ★ قفل کردن همه تنوع‌ها
            $variants = ProductVariant::whereIn('id', $variantIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // بررسی موجودی
            foreach ($cartItems as $item) {
                $variant = $variants->get($item->variant->id);

                if (!$variant) {
                    throw new \Exception("تنوع محصول یافت نشد: {$item->variant->id}");
                }

                if ($variant->stock < $item->quantity) {
                    throw new \Exception(
                        "موجودی {$variant->product->title} کافی نیست. " .
                            "موجودی فعلی: {$variant->stock} - درخواستی: {$item->quantity}"
                    );
                }
            }
            // ایجاد سفارش با وضعیت کارت به کارت
            $order = Order::create([
                'user_id' => $user->id,
                'club_volume_discount' => $club_volume_discount['discount_amount'],
                'address_id' => $address->id,
                'shipping_id' => $shippingMethod->id,
                'subtotal' => $subtotal,
                'packaging_cost' => $packaging_cost,
                'discount_amount' => $discountAmount,
                'shipping_cost' => $shippingCost,
                'source' => $request->source ?? 'direct',
                'total' => $total,
                'payment_method' => 'card_transfer',
                'payment_status' => 'pending',
                'status' => 'card_transfer_pending',
            ]);

            // ثبت آیتم‌ها و کم کردن موجودی
            foreach ($cartItems as $item) {
                $variant = $variants->get($item->variant->id);

                $order->items()->create([
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'quantity' => $item->quantity,
                    'price' => $item->price_final,
                ]);

                $variant->decrement('stock', $item->quantity);
                $this->productStockService->sync($variant->product);
            }

            // اعمال کوپن
            if ($coupon) {
                (new CouponService)->applyCoupon($coupon, $user->id);
                $order->coupon_id = $coupon->id;
                $order->save();
            }

            // پاک کردن سبد خرید
            Cart::where('user_id', $user->id)->delete();

            return response()->json([
                'success' => true,
                'order' => $order->load('items'),
                'status' => 'card_transfer_pending',
                'message' => 'سفارش ثبت شد. لطفاً رسید پرداخت را آپلود کنید.',
                'order_id' => $order->id
            ], 201);
        });
    }

    /**
     * آپلود رسید کارت به کارت
     */
    public function uploadReceipt(Request $request, $orderId)
    {
        $user = $request->user();

        $request->validate([
            'image' => 'required|image|max:2048', // حداکثر 2 مگابایت
            'tracking_code' => 'nullable|string|max:50',
        ]);

        $order = Order::where('user_id', $user->id)
            ->where('id', $orderId)
            ->where('status', 'card_transfer_pending')
            ->firstOrFail();

        // بررسی اینکه قبلاً رسیدی آپلود نشده باشه
        $existingReceipt = CardTransferReceipt::where('order_id', $order->id)->first();
        if ($existingReceipt) {
            return response()->json([
                'success' => false,
                'message' => 'قبلاً رسیدی برای این سفارش آپلود شده است'
            ], 422);
        }

        // آپلود فایل
        $path = $request->file('image')->store('card-transfer-receipts', 'public');

        // ایجاد رسید
        $receipt = CardTransferReceipt::create([
            'order_id' => $order->id,
            'image_path' => $path,
            'tracking_code' => $request->tracking_code,
            'status' => 'pending',
        ]);

        // تغییر وضعیت سفارش
        $order->update([
            'status' => 'card_transfer_review'
        ]);
        $this->smsService->sendToKavenegar('cardtocardcustomerreciept', $user->mobile, $order->id);
        $this->smsService->sendToAdmins('cardtocardadminreciept', $order->id);
        return response()->json([
            'success' => true,
            'receipt' => $receipt,
            'message' => 'رسید با موفقیت آپلود شد. در انتظار تأیید ادمین.'
        ], 200);
    }

    /**
     * بررسی رسید توسط ادمین (تأیید یا رد)
     */
    public function reviewReceipt(Request $request, $receiptId)
    {
        $admin = $request->user();
        $request->validate([
            'status' => 'required|in:approved,rejected',
            'description' => 'nullable|string|max:500',
        ]);


        return DB::transaction(function () use ($receiptId, $request, $admin) {
            $receipt = CardTransferReceipt::with('order')->lockForUpdate()->findOrFail($receiptId);

            if ($receipt->status === $request->status) {
                return response()->json(['success' => false, 'message' => 'وضعیت رسید تغییر نکرده است'], 422);
            }
            // در صورت رد، موجودی را برگردان
            $user = $receipt->order->user;
            if ($request->status === 'rejected') {
                // بازگردانی موجودی آیتم‌های سفارش
                foreach ($receipt->order->items as $item) {
                    if ($item->variant) {
                        $item->variant->increment('stock', $item->quantity);
                        $this->productStockService->sync($item->variant->product);
                    }
                }

                // تغییر وضعیت سفارش به cancelled
                $receipt->order->update([
                    'status' => 'cancelled',
                    'payment_status' => 'failed'
                ]);

                // بازگردانی کوپن
                if ($receipt->order->coupon) {
                    try {
                        (new CouponService)->releaseCoupon(
                            $receipt->order->coupon,
                            $receipt->order->user_id
                        );
                    } catch (\Exception $e) {
                        Log::error("Coupon release failed: " . $e->getMessage());
                    }
                }
                $this->smsService->sendToKavenegar('rejectcardtocardrecieptcustomer', $user->mobile, $receipt->order->id);
            }

            // در صورت تأیید
            if ($request->status === 'approved') {
                $receipt->order->update([
                    'status' => 'paid',
                    'payment_status' => 'paid'
                ]);
                $this->smsService->sendToKavenegar('approvedcardtocardrecieptcustomer', $user->mobile, $receipt->order->id);
            }

            // بروزرسانی رسید
            $receipt->update([
                'status' => $request->status,
                'admin_id' => $admin->id,
                'description' => $request->description,
            ]);

            return response()->json([
                'success' => true,
                'receipt' => $receipt->fresh(['order']),
                'message' => $request->status === 'approved'
                    ? 'رسید تأیید شد'
                    : 'رسید رد شد'
            ], 200);
        });
    }

    /**
     * دریافت وضعیت رسید
     */
    public function status($orderId)
    {
        $receipt = CardTransferReceipt::with(['order', 'admin'])
            ->where('order_id', $orderId)
            ->first();

        if (!$receipt) {
            return response()->json([
                'success' => false,
                'message' => 'رسیدی برای این سفارش یافت نشد'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'receipt' => $receipt,
        ], 200);
    }
}
