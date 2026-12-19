<?php
namespace App\Http\Controllers\Back;

use App\Http\Controllers\Controller;
use App\Models\Price;
use App\Models\Product;
use App\Services\Sales\ScheduledDirectDiscount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductBulkDirectDiscountController extends Controller
{
    /** Atomic update of direct discounts on ALL currently active price rows of one physical product. */
    public function applyAll(Request $request, Product $product)
    {
        if (!$product->isPhysical()) abort(422, 'Only physical product variants are supported.');
        $data = $request->validate([
            'mode' => ['required','in:percent,fixed_amount,fixed_final'],
            'value' => ['required','integer','min:0','max:999999999'],
            'site_discount_starts_at' => ['nullable','string','max:24'],
            'site_discount_ends_at' => ['nullable','string','max:24'],
        ]);
        $mode = (string) $data['mode'];
        $value = (int) $data['value'];
        $removing = $value === 0 && $mode !== 'fixed_final';
        [$startsAt, $endsAt] = ScheduledDirectDiscount::windowFromInput(
            $data['site_discount_starts_at'] ?? null, $data['site_discount_ends_at'] ?? null, $removing
        );
        $updatedCount = DB::transaction(function () use ($product, $mode, $value, $startsAt, $endsAt, $removing): int {
            $variants = Price::query()->where('product_id', $product->id)
                ->orderBy('id')->lockForUpdate()->get();
            if ($variants->isEmpty() || $variants->count() > 5000) {
                throw ValidationException::withMessages(['value'=>'تعداد تنوع‌های محصول برای ثبت یکجا معتبر نیست.']);
            }
            // Validate every variant before writing any rule.
            foreach ($variants as $variant) {
                if (!$removing && ScheduledDirectDiscount::quote(
                    (int) $variant->regular_price, (float) $variant->regularPrice(),
                    $mode, $value, fn ($raw) => $variant->toRoundPrice($raw)
                ) === null) {
                    throw ValidationException::withMessages(['value'=>'مقدار تخفیف برای همه تنوع‌ها معتبر نیست؛ قیمت نهایی تمام تنوع‌ها باید مثبت و کمتر از قیمت پایه باشد.']);
                }
            }
            foreach ($variants as $variant) {
                ScheduledDirectDiscount::saveRule($variant, $mode, $value, $startsAt, $endsAt);
            }
            return $variants->count();
        }, 3);
        Product::clearCache();

        return redirect()->route('admin.products.edit', ['product' => $product->id])
            ->with('ariya_bulk_direct_discount_saved',
                'تخفیف اختصاصی با موفقیت برای '.number_format($updatedCount).' تنوع ذخیره شد.');
    }

}
