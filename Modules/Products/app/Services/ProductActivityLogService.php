<?php

namespace Modules\Products\Services;

use Illuminate\Support\Facades\Auth;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductActivityLog;
use Modules\Products\Models\ProductVariant;

class ProductActivityLogService
{
    /**
     * فیلدهای مهم که تغییرشون باید ثبت بشه
     * می‌تونی لیست رو گسترش بدی
     */
    protected array $watchedProductFields = [
        'title',
        'price',
        'stock',
        'discount_value',
        'discount_type',
        'status',
        'main_image',
    ];

    protected array $watchedVariantFields = [
        'price',
        'stock',
    ];

    public function logProductCreated(Product $product): void
    {
        $this->write([
            'product_id' => $product->id,
            'action' => 'created',
            'subject_type' => 'product',
            'product_title_snapshot' => $product->title,
            'description' => "محصول «{$product->title}» ایجاد شد.",
        ]);
    }

    public function logProductDeleted(Product $product): void
    {
        $this->write([
            'product_id' => $product->id,
            'action' => 'deleted',
            'subject_type' => 'product',
            'product_title_snapshot' => $product->title,
            'description' => "محصول «{$product->title}» حذف شد.",
        ]);
    }

    /**
     * قبل از update باید اسنپ‌شات قبلی رو داشته باشیم
     */
    public function logProductUpdated(Product $product, array $original): void
    {
        $changes = $this->diffFields($original, $product->getAttributes(), $this->watchedProductFields);

        foreach ($changes as $field => [$old, $new]) {
            $this->write([
                'product_id' => $product->id,
                'action' => 'updated',
                'subject_type' => 'product',
                'field' => $field,
                'old_value' => $this->stringify($old),
                'new_value' => $this->stringify($new),
                'product_title_snapshot' => $product->title,
                'description' => $this->humanizeProductChange($product, $field, $old, $new),
            ]);
        }
    }

    public function logVariantCreated(ProductVariant $variant): void
    {
        $this->write([
            'product_id' => $variant->product_id,
            'variant_id' => $variant->id,
            'action' => 'created',
            'subject_type' => 'variant',
            'variant_label_snapshot' => $this->variantLabel($variant),
            'description' => "تنوع «{$this->variantLabel($variant)}» ایجاد شد.",
        ]);
    }

    public function logVariantDeleted(ProductVariant $variant): void
    {
        $this->write([
            'product_id' => $variant->product_id,
            'variant_id' => $variant->id,
            'action' => 'deleted',
            'subject_type' => 'variant',
            'variant_label_snapshot' => $this->variantLabel($variant),
            'description' => "تنوع «{$this->variantLabel($variant)}» حذف شد.",
        ]);
    }

    public function logVariantUpdated(ProductVariant $variant, array $original): void
    {
        $changes = $this->diffFields($original, $variant->getAttributes(), $this->watchedVariantFields);

        foreach ($changes as $field => [$old, $new]) {
            $this->write([
                'product_id' => $variant->product_id,
                'variant_id' => $variant->id,
                'action' => 'updated',
                'subject_type' => 'variant',
                'field' => $field,
                'old_value' => $this->stringify($old),
                'new_value' => $this->stringify($new),
                'variant_label_snapshot' => $this->variantLabel($variant),
                'description' => $this->humanizeVariantChange($variant, $field, $old, $new),
            ]);
        }
    }

    // ---------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------

    protected function write(array $data): void
    {
        $data['user_id'] = $data['user_id'] ?? Auth::id();
        $data['meta'] = array_merge($data['meta'] ?? [], [
            'ip' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        ProductActivityLog::create($data);
    }

    protected function diffFields(array $old, array $new, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            $oldVal = $old[$field] ?? null;
            $newVal = $new[$field] ?? null;

            // مقایسه نرم برای اعداد
            if (is_numeric($oldVal) && is_numeric($newVal)) {
                if ((float) $oldVal === (float) $newVal) continue;
            } elseif ($oldVal === $newVal) {
                continue;
            }

            $changes[$field] = [$oldVal, $newVal];
        }
        return $changes;
    }

    protected function stringify($value): ?string
    {
        if (is_null($value)) return null;
        if (is_bool($value)) return $value ? '1' : '0';
        if (is_array($value)) return json_encode($value, JSON_UNESCAPED_UNICODE);
        return (string) $value;
    }

    protected function variantLabel(ProductVariant $variant): string
    {
        $values = $variant->values()
            ->with('attribute:id,name')
            ->get()
            ->map(fn($v) => "{$v->attribute->name}: {$v->value}")
            ->implode(' / ');

        return $values ?: "تنوع #{$variant->id}";
    }

    protected function humanizeProductChange(Product $product, string $field, $old, $new): string
    {
        $map = [
            'price' => 'قیمت',
            'stock' => 'موجودی',
            'title' => 'عنوان',
            'status' => 'وضعیت',
            'discount_value' => 'مقدار تخفیف',
            'discount_type' => 'نوع تخفیف',
            'sku' => 'SKU',
            'barcode' => 'بارکد',
        ];
        $label = $map[$field] ?? $field;

        return "«{$product->title}» – {$label} از «{$old}» به «{$new}» تغییر کرد.";
    }

    protected function humanizeVariantChange(ProductVariant $variant, string $field, $old, $new): string
    {
        $label = $this->variantLabel($variant);
        $fieldMap = ['price' => 'قیمت', 'stock' => 'موجودی', 'sku' => 'SKU'];
        $fieldLabel = $fieldMap[$field] ?? $field;

        return "تنوع «{$label}» – {$fieldLabel} از «{$old}» به «{$new}» تغییر کرد.";
    }
}
