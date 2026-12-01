<?php

namespace Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Products\Models\ProductActivityLog;

class ProductActivityLogController extends Controller
{
    /**
     * لیست لاگ‌ها با فیلتر
     * GET /api/products/activity-logs?product_id=1&action=updated&user_id=2&date_from=...&date_to=...
     */
    public function index(Request $request)
    {
        $query = ProductActivityLog::query()
            ->with(['user:id,name,email', 'product:id,title'])
            ->latest();

        if ($request->filled('product_id')) {
            $query->forProduct((int) $request->product_id);
        }

        if ($request->filled('action')) {
            $query->action($request->action);
        }

        if ($request->filled('subject_type')) {
            $query->where('subject_type', $request->subject_type);
        }

        if ($request->filled('user_id')) {
            $query->byUser((int) $request->user_id);
        }

        if ($request->filled('field')) {
            $query->where('field', $request->field);
        }

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('description', 'like', "%{$s}%")
                    ->orWhere('product_title_snapshot', 'like', "%{$s}%")
                    ->orWhere('variant_label_snapshot', 'like', "%{$s}%");
            });
        }

        $query->betweenDates(
            $request->get('date_from'),
            $request->get('date_to')
        );

        $perPage = (int) $request->get('per_page', 20);

        return response()->json($query->paginate($perPage));
    }

    /**
     * لاگ‌های یک محصول خاص
     * GET /api/products/{product}/activity-logs
     */
    public function forProduct(Request $request, $productId)
    {
        $request->merge(['product_id' => $productId]);

        return $this->index($request);
    }
}
