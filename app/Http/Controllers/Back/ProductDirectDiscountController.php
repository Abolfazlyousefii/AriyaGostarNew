<?php
namespace App\Http\Controllers\Back;

use App\Http\Controllers\Controller;
use App\Models\Price;
use App\Models\Product;
use App\Services\Sales\ScheduledDirectDiscount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductDirectDiscountController extends Controller
{
    /** Standalone per-variant discount update; never writes base price, stock or ERP IDs. */
    public function update(Request $request, Product $product)
    {
        if (! $product->isPhysical()) abort(422, 'Only physical product variants are supported.');

        $data = $request->validate([
            'price_id' => ['required','integer','min:1'],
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

        DB::transaction(function () use ($product, $data, $mode, $value, $startsAt, $endsAt, $removing) {
            $variant = Price::query()->where('product_id', $product->id)
                ->whereKey((int) $data['price_id'])->lockForUpdate()->firstOrFail();
            if (!$removing && ScheduledDirectDiscount::quote(
                (int) $variant->regular_price, (float) $variant->regularPrice(),
                $mode, $value, fn ($raw) => $variant->toRoundPrice($raw)
            ) === null) {
                throw ValidationException::withMessages(['value'=>'مقدار تخفیف باید قیمت فروش مثبت و کمتر از قیمت پایه ایجاد کند.']);
            }
            ScheduledDirectDiscount::saveRule($variant, $mode, $value, $startsAt, $endsAt);
        }, 3);
        Product::clearCache();

        return redirect()->route('admin.products.edit',['product'=>$product->id])
            ->with('ariya_direct_discount_saved','تخفیف اختصاصی این تنوع با موفقیت ذخیره شد.');
    }

}
