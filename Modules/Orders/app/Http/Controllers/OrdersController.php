<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Addresses\Models\Address;
use Modules\Cart\Models\Cart;
use Modules\Club\Services\ClubService;
use Modules\Coupons\Models\Coupon;
use Modules\Coupons\Services\CouponService;
use Modules\Gateway\Models\GatewayTransaction;
use Modules\Notifications\Services\NotificationService;
use Modules\Orders\Http\Requests\OrderStoreRequest;
use Modules\Orders\Http\Requests\OrderUpdateRequest;
use Modules\Orders\Models\Order;
use Modules\Payment\Services\PaymentCompletionService;
use Modules\Payment\Services\PaymentService;
use Modules\Products\Models\ProductVariant;
use Modules\Products\Services\ProductStockService;
use Modules\Settings\Models\Setting;
use Modules\Shipping\Models\Shipping;
use Modules\Shipping\Services\ShippingService;
use Modules\Users\Models\User;
use Modules\Wallet\Models\Wallet;
use Modules\Wallet\Services\WalletService;

class OrdersController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService,
        protected WalletService $walletService,
        protected PaymentCompletionService $paymentCompletionService,
        protected ProductStockService $productStockService,
        protected NotificationService $notifications,
        protected SmsService $smsService,
        protected ClubService $clubService
    ) {}

    /**
     * لیست سفارش‌ها
     */
    public function index(Request $request)
    {
        $query = Order::with([
            'user',
            'anipoOrder',
            'address',
            'shipping'
        ]);

        // ============ جستجو ============
        if ($search = $request->get('search')) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($q2) use ($search) {
                    $q2->where('full_name', 'like', "%{$search}%")
                        ->orWhere('mobile', 'like', "%{$search}%");
                })->orWhereHas('address.user', function ($q2) use ($search) {
                    $q2->where('full_name', 'like', "%{$search}%")
                        ->orWhere('mobile', 'like', "%{$search}%");
                });
            });
        }

        // ============ فیلتر وضعیت سفارش ============
        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        // ============ فیلتر وضعیت پرداخت ============
        if ($payment_status = $request->get('payment_status')) {
            $query->where('payment_status', $payment_status);
        }

        // ============ فیلتر روش پرداخت ============
        if ($payment_method = $request->get('payment_method')) {
            $query->where('payment_method', $payment_method);
        }

        // ============ فیلتر تاریخ ============
        if ($from_date = $request->get('from_date')) {
            $query->whereDate('created_at', '>=', $from_date);
        }

        if ($to_date = $request->get('to_date')) {
            $query->whereDate('created_at', '<=', $to_date);
        }

        // دریافت سفارشات
        $orders = $query->latest()->paginate(20);

        // ============== آمار ==============
        $statsQuery = clone $query;

        // آمار با فیلترهای اعمال شده
        $stats = [
            'total_orders' => $statsQuery->count(),
            'paid_orders' => (clone $statsQuery)->where('payment_status', 'paid')->count(),
            'cancelled_orders' => (clone $statsQuery)->where('status', 'cancelled')->count(),
            'wallet_payments' => (clone $statsQuery)->where('payment_method', 'wallet')->count(),
            'online_payments' => (clone $statsQuery)->where('payment_method', 'online')->count(),
            'total_sales' => (clone $statsQuery)->sum('total') ?? 0,
            'total_discount' => (clone $statsQuery)->sum('discount_amount') ?? 0,
        ];

        return response()->json([
            'message' => "لیست سفارشات",
            'success' => true,
            'data' => $orders,
            'stats' => $stats,
        ]);
    }
    /**
     * ایجاد سفارش جدید
     */
    public function store(OrderStoreRequest $request)
    {
        $data = $request->validate([
            'user_id'            => 'required|exists:users,id',
            'address_id'         => 'required|exists:addresses,id',
            'shipping_id' => 'required|exists:shippings,id',
            'subtotal'           => 'required|numeric|min:0',
            'discount_amount'    => 'nullable|numeric|min:0',
            'shipping_cost'      => 'nullable|numeric|min:0',
            'total'              => 'required|numeric|min:0',
            'payment_method'     => 'nullable|string|max:50',
            'payment_status'     => 'nullable|in:pending,paid,failed',
            'status'             => 'nullable|in:pending,paid,completed,cancelled',
        ]);

        $order = Order::create($data);
        $this->notifications->create(
            "ثبت سفارش",
            " یک سفارش در سیستم ثبت  شد",
            "notification_order",
            ['order' => $order->id]
        );
        return response()->json($order->load(['user', 'address', 'shipping']), 201);
    }

    /**
     * نمایش جزئیات سفارش
     */
    public function show(Order $order)
    {
        return response()->json(
            [
                'message' => 'جزئیات سفارش',
                'success' => true,
                'data' => $order->load(['user', 'anipoOrder', 'address.province', 'address.city', 'gatewayTransactions', 'shipping', 'items.product', 'items.variant.values', 'cardTransferReceipt'])
            ]
        );
    }

    /**
     * بروزرسانی سفارش
     */
    public function update(OrderUpdateRequest $request, Order $order)
    {
        $data = $request->validate([
            'user_id'            => 'sometimes|exists:users,id',
            'address_id'         => 'sometimes|exists:addresses,id',
            'shipping_id' => 'sometimes|exists:shippings,id',
            'subtotal'           => 'sometimes|numeric|min:0',
            'discount_amount'    => 'nullable|numeric|min:0',
            'shipping_cost'      => 'nullable|numeric|min:0',
            'total'              => 'sometimes|numeric|min:0',
            'payment_method'     => 'nullable|string|max:50',
            'payment_status'     => 'nullable|in:pending,paid,failed',
            'status'             => 'nullable|in:pending,paid,completed,cancelled',
        ]);

        $order->update($data);
        $this->notifications->create(
            "ویرایش سفارش",
            " یک سفارش در سیستم ویرایش  شد",
            "notification_order",
            ['order' => $order->id]
        );
        return response()->json($order->load(['user', 'address', 'shipping', 'items']));
    }

    /**
     * حذف سفارش
     */
    public function destroy(Order $order)
    {
        // $order->delete();
        // return response()->json(['message' => 'Order deleted successfully']);
    }


    public function storeInAdmin(Request $request)
    {
        // پرداخت در پنل ادمین فقط با کیف پول هست
        $data = $request->validate([
            'user_id'            => 'required|exists:users,id',
            'address_id'         => 'required|exists:addresses,id',
            'shipping_id' => 'required|exists:shippings,id',
            'subtotal'           => 'required|numeric|min:0',
            'discount_amount'    => 'nullable|numeric|min:0',
            'shipping_cost'      => 'nullable|numeric|min:0',
            'total'              => 'required|numeric|min:0',
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.product_variant_id' => 'required|exists:product_variants,id',
            'items.*.quantity'   => 'required|integer|min:1',
            'items.*.price'      => 'required|numeric|min:0',
        ]);

        return DB::transaction(function () use ($data) {
            $user = User::with(['wallet'])->findOrFail($data['user_id']);
            // 1. چک موجودی کیف پول
            if (empty($user->wallet)) {
                Wallet::create([
                    'user_id' => $user->id,
                    'balance' => 0,
                ]);
                $user->load('wallet');
            }
            if ($user->wallet->balance < $data['total']) {
                return response()->json(['message' => 'موجودی کیف پول کافی نیست'], 422);
            }
            // 2. چک موجودی محصولات
            foreach ($data['items'] as $item) {
                $variant = ProductVariant::findOrFail($item['product_variant_id']);
                if ($variant->stock < $item['quantity']) {
                    return response()->json([
                        'message' => "موجودی تنوع  {$variant->id} کافی نیست"
                    ], 422);
                }
            }
            // 3. ایجاد سفارش
            $order = Order::create([
                'user_id'            => $data['user_id'],
                'address_id'         => $data['address_id'],
                'shipping_id' => $data['shipping_id'],
                'subtotal'           => $data['subtotal'],
                'discount_amount'    => $data['discount_amount'] ?? 0,
                'shipping_cost'      => $data['shipping_cost'] ?? 0,
                'total'              => $data['total'],
                'payment_method'     => "wallet",
                'payment_status'     => "paid",
                'status'             => "paid",
            ]);

            // 4. ثبت آیتم‌ها + کم کردن موجودی
            foreach ($data['items'] as $item) {
                $variant = ProductVariant::with(['product'])->findOrFail($item['product_variant_id']);

                $order->items()->create([
                    'product_id'         => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'],
                    'quantity'           => $item['quantity'],
                    'price'              => $item['price'],
                ]);

                // کم کردن موجودی
                $variant->decrement('stock', $item['quantity']);
                $this->productStockService->sync($variant->product);
            }
            // 5. کم کردن موجودی کیف پول
            $user->wallet()->update([
                'balance' => $user->wallet->balance - $data['total'],
            ]);
            $user->wallet->transactions()->create([
                'type' => 'debit',
                'amount' => $data['total'],
                'description' => "پرداخت برای سفارش #{$order->id}",
            ]);
            $this->notifications->create(
                "ثبت سفارش",
                "یک سفارش در پنل ادمین ثبت شد",
                "notification_order",
                ['order' => $order->id]
            );
            return response()->json($order->load(['items', 'user', 'address', 'shipping']), 201);
        });
    }
    public function changeStatus(Request $request, Order $order)
    {
        $data = $request->validate([
            'status' => 'required|in:pending,paid,completed,canceled,returned,reserved,failed',
        ]);

        $newStatus = $data['status'];
        $oldStatus = $order->status;

        return DB::transaction(function () use ($order, $newStatus, $oldStatus) {
            if ($order->payment_status === 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'این سفارش در انتظار پرداخت است و قابل تغییر وضعیت نیست',
                ], 422);
            }
            // ================================================================
            // 0) بارگذاری فرزندان
            // ================================================================
            $order->load(['items.variant']);

            // ================================================================
            // 1) تغییر وضعیت به paid → فقط سفارش والد پرداخت می‌شود
            // ================================================================
            if (
                $newStatus === 'paid'
                && $oldStatus !== 'paid'
                && $order->payment_status !== 'paid'
            ) {
                $user = $order->user;

                if (!$user) {
                    return response()->json([
                        'success' => false,
                        'message' => 'کاربر سفارش یافت نشد',
                    ], 422);
                }

                // ★ بررسی موجودی محصولات (قبل از هر تغییری)
                $variantsToDeduct = [];
                $stockErrors = [];

                // اگر یک واریانت در چند آیتم تکرار شده باشد، تعدادها جمع می‌شوند
                foreach ($order->items->groupBy('product_variant_id') as $variantId => $items) {
                    $needed = (int) $items->sum('quantity');

                    // قفل ردیف برای جلوگیری از رقابت همزمان
                    $variant = $items->first()->variant()->lockForUpdate()->first();

                    if (!$variant) {
                        $stockErrors[] = "یکی از محصولات سفارش (تنوع #{$variantId}) یافت نشد";
                        continue;
                    }

                    if ($variant->stock < $needed) {
                        $name = $variant->product?->title ?? "تنوع #{$variant->id}";
                        $stockErrors[] = "«{$name}» موجودی کافی ندارد (موجودی: {$variant->stock} - درخواستی: {$needed})";
                        continue;
                    }

                    $variantsToDeduct[] = ['variant' => $variant, 'quantity' => $needed];
                }

                if (!empty($stockErrors)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'تایید سفارش ممکن نیست: ' . implode(' | ', $stockErrors),
                        'errors'  => $stockErrors,
                    ], 422);
                }

                // ایجاد کیف پول در صورت نبود
                if (empty($user->wallet)) {
                    Wallet::create([
                        'user_id' => $user->id,
                        'balance' => 0,
                    ]);
                    $user->load('wallet');
                }

                $totalAmount = $order->total;

                if ($user->wallet->balance < $totalAmount) {
                    return response()->json([
                        'success' => false,
                        'message' => 'موجودی کیف پول کاربر کافی نیست. موجودی فعلی: '
                            . number_format($user->wallet->balance)
                            . ' - مبلغ سفارش: '
                            . number_format($totalAmount),
                    ], 422);
                }

                // کسر از کیف پول
                $user->wallet->decrement('balance', $totalAmount);
                $user->wallet->refresh();

                $user->wallet->transactions()->create([
                    'type' => 'debit',
                    'order_id' => $order->id,
                    'amount' => $totalAmount,
                    'description' => "پرداخت سفارش #{$order->id} توسط ادمین",
                    'gateway_transaction_id' => null,
                    'balance_after' => $user->wallet->balance,
                ]);

                // ★ کسر موجودی محصولات
                foreach ($variantsToDeduct as $row) {
                    $row['variant']->decrement('stock', $row['quantity']);
                    $this->productStockService->sync($row['variant']->product);
                }

                $order->payment_status = 'paid';
                $order->payment_method = 'wallet';
                $order->wallet_payment = $totalAmount;
            }
            // ================================================================
            // 2) تغییر وضعیت به canceled/failed/returned → لغو  paid
            // ================================================================
            if (
                in_array($newStatus, ['failed', 'canceled', 'returned'])
                && $order->payment_status === 'paid'
            ) {
                $user = $order->user;

                if ($user) {
                    if (empty($user->wallet)) {
                        Wallet::create([
                            'user_id' => $user->id,
                            'balance' => 0,
                        ]);
                        $user->load('wallet');
                    }
                    // محاسبه مبلغ برگشتی
                    $refundAmount = $order->sum('total');

                    if ($refundAmount > 0) {
                        $user->wallet->increment('balance', $refundAmount);
                        $user->wallet->refresh();

                        $user->wallet->transactions()->create([
                            'type' => 'credit',
                            'order_id' => $order->id,
                            'amount' => $refundAmount,
                            'description' => "بازگشت مبلغ سفارش #{$order->id} و فرزندان پرداخت‌شده آن بابت تغییر وضعیت به {$newStatus}",
                            'gateway_transaction_id' => null,
                            'balance_after' => $user->wallet->balance,
                        ]);
                    }

                    // برگشت موجودی محصولات + آپدیت payment_status
                    foreach ($order->items as $item) {
                        $variant = $item->variant;
                        if ($variant) {
                            $variant->increment('stock', $item->quantity);
                            $this->productStockService->sync($variant->product);
                        }
                    }
                    $order->payment_status = 'failed';
                    $order->save();
                }
            }

            // ================================================================
            // 3) به‌روزرسانی وضعیت سفارش والد
            // ================================================================
            $order->status = $newStatus;
            $order->save();


            // ================================================================
            // 4) نوتیفیکیشن
            // ================================================================
            $this->notifications->create(
                "تغییر وضعیت",
                "یک سفارش در سیستم تغییر وضعیت پیدا کرد",
                "notification_order",
                ['order' => $order->id]
            );

            // ================================================================
            // 6) پیامک
            // ================================================================
            try {
                if ($order->user && $order->user->mobile) {
                    $this->smsService->sendToKavenegar(
                        'change-order-status',
                        $order->user->mobile,
                        $order->id,
                        [
                            'token20' => $order->user->getDisplayName($order->address?->receiver_name),
                            'token10' => $order->status_label,
                        ]
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('SMS send failed for order #' . $order->id, [
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json([
                'message' => 'وضعیت سفارش با موفقیت تغییر کرد',
                'order' => $order->load(['items', 'user', 'address', 'shipping'])
            ]);
        });
    }
    public function todaysOrders()
    {
        $today = Carbon::today();
        $orders = Order::with([
            'items',
            'anipoOrder',
            'user',
            'address',
            'shipping'
        ])
            ->whereDate('created_at', $today)->where('status', "paid")
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'تعداد سفارشات امروز',
            'data'    => $orders
        ]);
    }
    /**
     * لیست سفارش‌هایی که پرداختشون verify شده ولی به هر دلیل paid نشدن
     * از تاریخ 2026-09-10 به بعد
     */
    public function problematicOrders(Request $request)
    {


        // --------------------------------------------------------
        // 1) نوع مشکل
        // --------------------------------------------------------
        $type = $request->get('type', 'all'); // all | verified_not_paid | failed_with_payment | stuck

        $query = Order::with([
            'user',
            'address.province',
            'address.city',
            'anipoOrder',
            'shipping',
            'gatewayTransactions',
            'items.product',
            'items.variant.values',
        ]);

        // --------------------------------------------------------
        // 2) اعمال فیلتر بر اساس نوع مشکل
        // --------------------------------------------------------
        switch ($type) {

            case 'verified_not_paid':
                $query->where('payment_status', '!=', 'paid')
                    ->whereHas('gatewayTransactions', function ($q) {
                        $q->whereNotNull('paid_at')
                            ->where('status', 'paid');
                    });
                break;

            case 'failed_with_payment':
                $query->where('status', 'failed')
                    ->whereHas('gatewayTransactions', function ($q) {
                        $q->whereNotNull('verify_data');
                    });
                break;

            case 'stuck':
                $query->whereIn('status', ['pending', 'reserved'])
                    ->whereHas('gatewayTransactions', function ($q) {
                        $q->whereNotNull('paid_at')
                            ->where('status', 'paid');
                    });
                break;

            case 'all':
            default:
                $query->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('payment_status', '!=', 'paid')
                            ->whereHas('gatewayTransactions', function ($gt) {
                                $gt->whereNotNull('paid_at')
                                    ->where('status', 'paid');
                            });
                    })
                        ->orWhere(function ($sub) {
                            $sub->where('status', 'failed')
                                ->whereHas('gatewayTransactions', function ($gt) {
                                    $gt->whereNotNull('verify_data');
                                });
                        });
                });
                break;
        }

        // --------------------------------------------------------
        // 3) فیلترهای اختیاری
        // --------------------------------------------------------

        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', $request->date_to);
        }

        if ($request->filled('gateway')) {
            $query->whereHas('gatewayTransactions', function ($q) use ($request) {
                $q->where('gateway', $request->gateway);
            });
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('id', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('full_name', 'like', "%{$search}%")
                            ->orWhere('mobile', 'like', "%{$search}%");
                    });
            });
        }

        // --------------------------------------------------------
        // 4) بدون صفحه‌بندی
        // --------------------------------------------------------
        $orders = $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        // --------------------------------------------------------
        // 5) تحلیل مشکل هر سفارش
        // --------------------------------------------------------
        $orders->each(function ($order) {
            $order->problem_analysis = $this->analyzeOrderProblem($order);
        });

        // --------------------------------------------------------
        // 6) آمار
        // --------------------------------------------------------
        $stats = [
            'total' => $orders->count(),
            'by_status' => $orders->groupBy('status')->map->count(),
            'by_payment_status' => $orders->groupBy('payment_status')->map->count(),
            'total_amount_at_risk' => $orders->where('payment_status', '!=', 'paid')->sum('total'),
            // برای نمایش توی پاسخ
        ];

        return response()->json([
            'success' => true,

            'stats' => $stats,
            'data' => $orders,
        ]);
    }
    /**
     * تحلیل مشکل هر سفارش
     */
    private function analyzeOrderProblem(Order $order): array
    {
        $problems = [];
        $hasVerifiedTransaction = false;
        $hasPaidTransaction = false;
        $latestTransaction = $order->gatewayTransactions
            ->sortByDesc('created_at')
            ->first();

        foreach ($order->gatewayTransactions as $t) {
            // چک کردن verify موفق (بر اساس درگاه)
            if ($this->isTransactionVerified($t)) {
                $hasVerifiedTransaction = true;
            }

            if ($t->paid_at) {
                $hasPaidTransaction = true;
            }
        }

        // تشخیص نوع مشکل
        if ($hasVerifiedTransaction && $order->payment_status !== 'paid') {
            $problems[] = 'پرداخت verify شده ولی سفارش paid نشده';
        }

        if ($order->status === 'failed' && $hasVerifiedTransaction) {
            $problems[] = 'سفارش failed شده ولی پرداخت موفق بوده';
        }

        if ($order->status === 'failed' && $latestTransaction) {
            $problems[] = 'علت fail: ' . ($latestTransaction->message ?? 'نامشخص');
        }

        if ($hasPaidTransaction && !$order->paid_at) {
            $problems[] = 'تراکنش paid_at دارد ولی سفارش هنوز pending است';
        }

        return [
            'problems' => $problems,
            'has_verified_transaction' => $hasVerifiedTransaction,
            'has_paid_transaction' => $hasPaidTransaction,
            'latest_transaction' => $latestTransaction ? [
                'id' => $latestTransaction->id,
                'gateway' => $latestTransaction->gateway,
                'status' => $latestTransaction->status,
                'message' => $latestTransaction->message,
                'paid_at' => $latestTransaction->paid_at,
                'verify_data' => $latestTransaction->verify_data,
            ] : null,
        ];
    }
    /**
     * بررسی verify موفق بر اساس نوع درگاه
     */
    private function isTransactionVerified($transaction): bool
    {
        $data = $transaction->verify_data;
        if (empty($data)) {
            return false;
        }

        return match ($transaction->gateway) {
            'parsian'  => ($data['status'] ?? -1) == 0,
            'zarinpal' => in_array($data['code'] ?? $data['Status'] ?? null, [100, 101]),
            'zibal'    => in_array($data['result'] ?? null, [100, 201]),
            default    => false,
        };
    }

    public function getPrintData(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:orders,id'
        ]);

        $orders = Order::with([
            'user',
            'address.province',
            'address.city',
            'shipping',
            'items.product',
            'items.variant.values.attribute'
        ])->whereIn('id', $request->ids)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $orders
        ]);
    }
    /**
     * پردازش تسویه حساب و ثبت سفارش
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     * @throws \Exception
     */
    public function checkout(Request $request)
    {
        $user = $request->user();

        // 1. اعتبارسنجی درخواست
        $request->validate([
            'address_id' => 'required|exists:addresses,id',
            'shipping_id' => 'required|exists:shippings,id',
            'user_note' => 'nullable|string|min:1',
            'payment_method' => 'required|in:wallet,online',
            'gateway' => 'required_if:payment_method,online|string',
            'coupon_code' => 'nullable|string',
            'source' => 'nullable|in:google,torob,instagram,emalls,snapp,direct,referral,other',
        ]);

        // 2. دریافت آدرس
        $address = Address::with(['city', 'province'])
            ->where('user_id', $user->id)
            ->findOrFail($request->address_id);

        // 3. دریافت سبد خرید
        $cartItems = Cart::with(['variant', 'variant.product'])
            ->where('user_id', $user->id)
            ->get();

        if ($cartItems->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'سبد خرید خالی است'
            ], 422);
        }

        // 4. محاسبه سابتوتال
        $subtotal = $cartItems->sum(fn($item) => $item->price_final * $item->quantity);

        // 5. بررسی و محاسبه تخفیف کوپن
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

        // 6. محاسبه هزینه حمل و نقل
        $shippingMethod = Shipping::findOrFail($request->shipping_id);
        $shippingCost = (new ShippingService)->calculateCost(
            $request->shipping_id,
            $address->province_id,
            $address->city_id,
            $subtotal
        );
        $packaging_cost = Setting::where('key', 'packaging_cost')->first()?->value ?? 0;

        // 7. محاسبه مبلغ نهایی
        $total = $subtotal - $discountAmount + $shippingCost + $packaging_cost;
        $club_volume_discount = $this->clubService->calculateVolumeDiscount($cartItems, $total);
        $total = $total - $club_volume_discount['discount_amount'];

        // 8. محاسبه پرداخت از کیف پول و آنلاین
        $walletBalance = $user->wallet?->balance ?? 0;
        $fromWallet = 0;
        $toPayOnline = $total;

        if ($request->payment_method === 'wallet') {
            if ($walletBalance >= $total) {
                $fromWallet = $total;
                $toPayOnline = 0;
            } else {
                $fromWallet = $walletBalance;
                $toPayOnline = $total - $walletBalance;
            }
        }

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
            $fromWallet,
            $toPayOnline,
            $request,
            $coupon,
            $shippingMethod,
            $address,
            $club_volume_discount,
            $packaging_cost
        ) {
            // ================================================================
            // مرحله 1: قفل کردن و بررسی موجودی همه تنوع‌ها
            // ================================================================

            // گرفتن ID همه تنوع‌های موجود در سبد خرید
            $variantIds = $cartItems->pluck('variant.id')->unique()->toArray();

            // ★ قفل کردن همه تنوع‌ها برای جلوگیری از خرید همزمان
            $variants = ProductVariant::whereIn('id', $variantIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // بررسی موجودی برای هر آیتم
            foreach ($cartItems as $item) {
                $variant = $variants->get($item->variant->id);

                // اگر تنوع وجود نداشت
                if (!$variant) {
                    throw new \Exception("تنوع محصول یافت نشد: {$item->variant->id}");
                }

                // اگر موجودی کافی نبود
                if ($variant->stock < $item->quantity) {
                    throw new \Exception(
                        "موجودی {$variant->product->title} کافی نیست. " .
                            "موجودی فعلی: {$variant->stock} - درخواستی: {$item->quantity}"
                    );
                }
            }

            // ================================================================
            // مرحله 2: ایجاد سفارش
            // ================================================================
            $order = Order::create([
                'user_id' => $user->id,
                'club_volume_discount' => $club_volume_discount['discount_amount'],
                'address_id' => $address->id,
                'shipping_id' => $shippingMethod->id,
                'subtotal' => $subtotal,
                'packaging_cost' => $packaging_cost,
                'source' => $request->source ?? 'direct',
                'discount_amount' => $discountAmount,
                'shipping_cost' => $shippingCost,
                'total' => $total,
                'payment_method' => $request->payment_method,
                'user_note' => $request->user_note ?? null,
                'payment_status' => $toPayOnline > 0 ? 'pending' : 'paid',
                'status' => $toPayOnline > 0 ? 'pending' : 'paid',
            ]);

            // ================================================================
            // مرحله 3: ثبت آیتم‌ها و کم کردن موجودی
            // ================================================================

            foreach ($cartItems as $item) {
                // گرفتن تنوع قفل شده
                $variant = $variants->get($item->variant->id);

                // ثبت آیتم سفارش
                $order->items()->create([
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'quantity' => $item->quantity,
                    'price' => $item->price_final,
                ]);

                // ★ کم کردن موجودی از روی مدل قفل شده
                $variant->decrement('stock', $item->quantity);

                // ★ همگام‌سازی موجودی محصول اصلی
                $this->productStockService->sync($variant->product);
            }

            // ================================================================
            // مرحله 4: اعمال کوپن (اگر وجود داشته باشد)
            // ================================================================

            if ($coupon) {
                (new CouponService)->applyCoupon($coupon, $user->id);
                $order->coupon_id = $coupon->id;
                $order->save();
            }

            // ================================================================
            // مرحله 5: پرداخت از کیف پول (اگر مبلغی از کیف پول استفاده شود)
            // ================================================================

            if ($fromWallet > 0) {
                $this->walletService->withdraw(
                    wallet: $user->wallet,
                    amount: $fromWallet,
                    description: "پرداخت سفارش #{$order->id}",
                    order: $order,
                );
            }

            // ================================================================
            // مرحله 6: پاک کردن سبد خرید
            // ================================================================

            Cart::where('user_id', $user->id)->delete();

            // ================================================================
            // مرحله 7: پرداخت آنلاین (اگر نیاز باشد)
            // ================================================================

            if ($toPayOnline > 0) {
                $gateway = $request->gateway ?? config('payment.default');

                try {
                    $gatewayUrl = $this->paymentService->pay(
                        payable: $order,
                        user: $user,
                        amount: $toPayOnline,
                        gateway: $gateway,
                    );
                } catch (\Exception $e) {
                    // اگر درگاه خطا داد، تراکنش Rollback می‌شود
                    throw new \Exception("خطا در اتصال به درگاه پرداخت: " . $e->getMessage());
                }

                // ثبت نوتیفیکیشن
                $this->notifications->create(
                    "سفارش در انتظار پرداخت",
                    "یک سفارش برای پرداخت به درگاه منتقل شد",
                    "notification_order",
                    ['order' => $order->id]
                );

                return response()->json([
                    'success' => true,
                    'order' => $order->load('items'),
                    'status' => 'gateway',
                    'gateway_url' => $gatewayUrl,
                    'message' => 'سفارش ایجاد شد. لطفاً پرداخت را تکمیل کنید.',
                ], 201);
            }

            // ================================================================
            // مرحله 8: تکمیل سفارش (پرداخت با کیف پول)
            // ================================================================

            $this->paymentCompletionService->completeWalletOrder($order);

            return response()->json([
                'success' => true,
                'order' => $order->load('items'),
                'status' => 'wallet',
                'message' => 'سفارش با موفقیت ثبت شد.',
            ], 201);
        }); // پایان تراکنش
    }
    public function checkoutSummary(Request $request)
    {
        $user = $request->user();

        // --------------------------------------------------------
        // 1) دریافت سبد خرید
        // --------------------------------------------------------
        $cartItems = Cart::where('user_id', $user->id)
            ->with(['variant.product'])
            ->get();

        if ($cartItems->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'سبد خرید خالی است'
            ], 400);
        }

        // --------------------------------------------------------
        // 2) انتخاب آدرس
        // --------------------------------------------------------
        $address = null;

        if ($request->address_id) {
            $address = Address::where('id', $request->address_id)
                ->where('user_id', $user->id)
                ->first();
        }

        if (!$address) {
            $address = Address::where('user_id', $user->id)->first();
        }

        if (!$address) {
            return response()->json([
                'success' => false,
                'message' => 'هیچ آدرسی برای کاربر ثبت نشده است'
            ], 400);
        }

        $provinceId = $address->province_id;
        $cityId     = $address->city_id;

        // --------------------------------------------------------
        // 3) محاسبه subtotal + product discounts (نسخه جدید)
        // --------------------------------------------------------
        $subtotal = 0;
        $productDiscount = 0;

        foreach ($cartItems as $item) {

            $subtotal += $item->price_original * $item->quantity;

            // مقدار تخفیف محصول = قیمت اصلی - قیمت بعد تخفیف
            if ($item->price_final != $item->price_original) {
                $discountPerItem = $item->price_original - $item->price_final;

                if ($discountPerItem > 0) {
                    $productDiscount += ($discountPerItem * $item->quantity);
                }
            }
        }


        // --------------------------------------------------------
        // 4) محاسبه هزینه حمل
        // --------------------------------------------------------
        $shipping = Shipping::find($request->shipping_id);

        if (!$shipping) {
            return response()->json([
                'success' => false,
                'message' => 'روش حمل معتبر نیست'
            ], 400);
        }

        $shippingCost = (new ShippingService)->calculateCost(
            $request->shipping_id,
            $address->province_id,
            $address->city_id,
            $subtotal
        );


        // --------------------------------------------------------
        // 5) محاسبه تخفیف کپن
        // --------------------------------------------------------
        $couponDiscount = 0;

        if ($request->coupon_code) {
            $coupon = Coupon::where('code', $request->coupon_code)
                ->where('status', true)
                ->where('start_date', '<=', now())
                ->where('end_date', '>=', now())
                ->first();

            if ($coupon && $subtotal >= $coupon->min_purchase) {

                if ($coupon->type === 'percent') {
                    $couponDiscount = ($subtotal * $coupon->value) / 100;
                } else {
                    $couponDiscount = $coupon->value;
                }

                if (
                    $coupon->max_discount &&
                    $couponDiscount > $coupon->max_discount
                ) {
                    $couponDiscount = $coupon->max_discount;
                }
            }
        }

        // --------------------------------------------------------
        // 6) مبلغ پرداختی
        // --------------------------------------------------------
        $payable_before_discount_volume = max(0, $subtotal - $productDiscount - $couponDiscount + $shippingCost);

        $packaging_cost = Setting::where('key', 'packaging_cost')->first()?->value ?? 0;
        $club_volume_discount = $this->clubService->calculateVolumeDiscount($cartItems, $payable_before_discount_volume);
        $payable = max(0, $subtotal + $packaging_cost - $productDiscount - $couponDiscount + $shippingCost - $club_volume_discount['discount_amount']);
        return response()->json([
            'success' => true,

            'summary' => [
                'packaging_cost'          => (int)$packaging_cost,
                'subtotal'          => (int)$subtotal,
                'club_volume_discount'          => (int)$club_volume_discount['discount_amount'],
                'product_discount'  => (int)$productDiscount,
                'shipping_cost'     => (int)$shippingCost,
                'coupon_discount'   => (int)$couponDiscount,
                'payable_amount'    => (int)$payable,
            ],

            'address' => $address,
            'shipping_method' => [
                'id' => $shipping->id,
                'name' => $shipping->title,
                'cost' => $shippingCost
            ],
            'coupon' => $request->coupon_code ?? null,
        ]);
    }
    public function userDashboardOrders(Request $request)
    {
        $user = $request->user();

        $query = Order::with(['items.product', 'address', 'shipping'])
            ->where('user_id', $user->id);

        // فیلتر وضعیت سفارش
        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        // فیلتر وضعیت پرداخت
        if ($paymentStatus = $request->get('payment_status')) {
            $query->where('payment_status', $paymentStatus);
        }

        // فیلتر تاریخ از
        if ($fromDate = $request->get('from_date')) {
            $query->whereDate('created_at', '>=', $fromDate);
        }

        // فیلتر تاریخ تا
        if ($toDate = $request->get('to_date')) {
            $query->whereDate('created_at', '<=', $toDate);
        }

        // مرتب‌سازی اختیاری
        $query->orderBy('created_at', 'desc');

        // Pagination یا همه
        $orders = $query->paginate(15);

        return response()->json([
            'orders' => $orders,
        ]);
    }
    public function userDashboardOrderDetail(Request $request, $orderId)
    {
        $user = $request->user();

        // پیدا کردن سفارش با تمام روابط
        $order = Order::with([
            'items.product',
            'items.variant.values.attribute',
            'address.province',
            'address.city',
            'shipping',
            'user',
            'cardTransferReceipt', // اضافه کردن رابطه رسید
            'cardTransferReceipt.admin', // اطلاعات ادمین تایید کننده
        ])->where('id', $orderId)
            ->where('user_id', $user->id)
            ->first();

        if (!$order) {
            return response()->json([
                'message' => 'سفارش پیدا نشد یا دسترسی ندارید.'
            ], 404);
        }

        // اضافه کردن فیلدهای محاسباتی
        $orderData = $order->toArray();

        // اضافه کردن اطلاعات تکمیلی رسید
        if ($order->cardTransferReceipt) {
            $orderData['receipt'] = [
                'id' => $order->cardTransferReceipt->id,
                'image_url' => $order->cardTransferReceipt->image_path,
                'tracking_code' => $order->cardTransferReceipt->tracking_code,
                'status' => $order->cardTransferReceipt->status,
                'status_label' => $order->cardTransferReceipt->status_label,
                'description' => $order->cardTransferReceipt->description,
                'admin_name' => $order->cardTransferReceipt->admin?->full_name ?? null,
                'created_at' => $order->cardTransferReceipt->created_at,
                'updated_at' => $order->cardTransferReceipt->updated_at,
            ];
        }

        // اضافه کردن وضعیت‌های سفارش
        $orderData['status_label'] = $order->status_label;
        $orderData['payment_status_label'] = $order->payment_status_label;

        // زمان باقی‌مونده برای آپلود رسید (فقط برای وضعیت card_transfer_pending)
        if ($order->status === 'card_transfer_pending') {
            $expiresAt = $order->created_at->addMinutes(10);
            $orderData['receipt_expires_at'] = $expiresAt->toISOString();
            $orderData['receipt_remaining_seconds'] = max(0, now()->diffInSeconds($expiresAt, false));
        }

        return response()->json([
            'order' => $orderData,
        ]);
    }
}
