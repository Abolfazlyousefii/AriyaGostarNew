<?php
namespace App\Services\Sales;

/** A website-owned direct discount; ERP legacy price fields are not its source. */
final class ScheduledDirectDiscount
{
    public static function activeAt(?string $starts, ?string $ends, string $now): bool
    {
        return $starts !== null && $ends !== null && $starts <= $now && $now < $ends;
    }

    public static function quote(int $raw, float $regular, string $mode, int $value, callable $roundRaw): ?float
    {
        if ($raw <= 0 || $regular <= 0 || $value <= 0) return null;
        try {
            $final = $mode === 'percent'
                ? (float) $roundRaw(DirectDiscountPricing::discountedRaw($raw, $value))
                : (float) DirectDiscountPricing::finalToman((int) round($regular), $mode, $value);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        return $final > 0 && $final < $regular ? $final : null;
    }

    /** Strict Jalali wall time in the existing application timezone. */
    public static function windowFromInput(?string $start, ?string $end, bool $removing): array
    {
        if ($removing) return [null, null];
        $s = self::parseJalali($start, 'site_discount_starts_at', 'شروع');
        $e = self::parseJalali($end, 'site_discount_ends_at', 'پایان');
        if ($e <= $s || $e <= now()->format('Y-m-d H:i:s')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'site_discount_ends_at'=>'پایان تخفیف باید بعد از شروع و زمان فعلی باشد.',
            ]);
        }
        return [$s, $e];
    }

    private static function parseJalali(?string $input, string $field, string $label): string
    {
        $digits = ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                   '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'];
        $input = strtr(trim((string) $input), $digits);
        try {
            if (!preg_match('/^[0-9]{4}\/[0-9]{2}\/[0-9]{2} [0-9]{2}:[0-9]{2}$/D', $input)) {
                throw new \InvalidArgumentException('Invalid date format');
            }
            $date = \Morilog\Jalali\Jalalian::fromFormat('Y/m/d H:i', $input)->toCarbon();
            if (strtr(\Morilog\Jalali\Jalalian::fromCarbon($date)->format('Y/m/d H:i'), $digits) !== $input) {
                throw new \InvalidArgumentException('Invalid Jalali date');
            }
            return $date->format('Y-m-d H:i:00');
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                $field=>"تاریخ و ساعت {$label} تخفیف را به صورت معتبر وارد کنید.",
            ]);
        }
    }

    /** Replace a rule without writing ERP base prices, stock or mappings. */
    public static function saveRule(\App\Models\Price $variant, string $mode, int $value, ?string $start, ?string $end): void
    {
        $removing = $value === 0 && $mode !== 'fixed_final';
        $variant->forceFill([
            'site_discount_mode' => $removing ? null : $mode,
            'site_discount_value' => $removing ? null : $value,
            'site_discount_starts_at' => $start,
            'site_discount_ends_at' => $end,
            // Old direct rule is replaced. ERP may continue to maintain its legacy fields.
            'discount' => 0,
            'discount_price' => $variant->regular_price,
            'discount_expire_at' => null,
            'direct_discount_mode' => null,
            'direct_discount_value' => null,
        ])->save();
    }

    /** SQL equivalent of Price::toRoundPrice for scheduled rules only. */
    private static function roundedTomanSql(string $raw, string $amount, string $type): string
    {
        $t = "(($raw) / 10.0)";
        $step = "(CASE $amount WHEN '100' THEN 100 WHEN '1000' THEN 1000 WHEN '10000' THEN 10000 WHEN '100000' THEN 100000 ELSE 1 END)";
        return "(CASE WHEN $amount IN ('100','1000','10000','100000') THEN (CASE $type WHEN 'up' THEN CEIL($t / $step) WHEN 'down' THEN FLOOR($t / $step) ELSE ROUND($t / $step,0) END) * $step ELSE $t END)";
    }

    /** Valid active site price in raw rials, or NULL. Two timestamp bindings. */
    public static function candidateRawSql(string $defaultAmount='no', string $defaultType='close'): string
    {
        $defaultAmount = in_array($defaultAmount,['no','100','1000','10000','100000'],true) ? $defaultAmount : 'no';
        $defaultType = in_array($defaultType,['up','down','close'],true) ? $defaultType : 'close';
        $amount = "(CASE WHEN ddp.rounding_amount='default' THEN '$defaultAmount' ELSE ddp.rounding_amount END)";
        $type = "(CASE WHEN ddp.rounding_type='default' THEN '$defaultType' ELSE ddp.rounding_type END)";
        $base = self::roundedTomanSql('prices.regular_price', $amount, $type);
        $percent = self::roundedTomanSql('ROUND(prices.regular_price * (100-prices.site_discount_value)/100.0,0)', $amount, $type);
        $fixedAmount = "(ROUND($base,0)-prices.site_discount_value)";
        $v = 'prices.site_discount_value';
        $candidate = "(CASE
            WHEN prices.site_discount_mode='percent' AND $v BETWEEN 1 AND 99 AND $percent > 0 AND $percent < $base THEN $percent * 10
            WHEN prices.site_discount_mode='fixed_amount' AND $v > 0 AND $v < ROUND($base,0) THEN $fixedAmount * 10
            WHEN prices.site_discount_mode='fixed_final' AND $v > 0 AND $v < ROUND($base,0) THEN $v * 10
            END)";
        // Evaluate the expression only for a valid window, without relying on ERP discount fields.
        return "(CASE WHEN prices.site_discount_mode IS NOT NULL AND prices.site_discount_starts_at <= ? AND prices.site_discount_ends_at > ? AND prices.regular_price > 0 THEN (SELECT $candidate FROM products ddp WHERE ddp.id=prices.product_id) END)";
    }

    /** Legacy data remains valid for rows that do not yet have a website-owned rule. */
    public static function legacyActiveSql(): string
    {
        return "(prices.site_discount_mode IS NULL AND prices.discount > 0 AND (prices.discount_expire_at IS NULL OR prices.discount_expire_at > ?) AND prices.discount_price < prices.regular_price)";
    }

    public static function effectiveRawSql(string $defaultAmount='no', string $defaultType='close'): string
    {
        $candidate = self::candidateRawSql($defaultAmount,$defaultType);
        $legacy = self::legacyActiveSql();
        return "(CASE WHEN prices.site_discount_mode IS NOT NULL THEN COALESCE($candidate,prices.regular_price) WHEN $legacy THEN prices.discount_price ELSE prices.regular_price END)";
    }
}
