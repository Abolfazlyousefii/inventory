<?php

namespace App\Support;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class BundlePublication
{
    public const TIMEZONE = 'Asia/Tehran';
    public const CHANNELS = ['erp' => 'فقط ERP', 'site' => 'فقط سایت', 'both' => 'ERP و سایت'];

    /** Only automatic bundles opt in. An omitted channel on create must never publish. */
    public static function attributes(Request $request, ?Product $product = null): array
    {
        $channel = $request->input('bundle_channel', $product ? null : 'erp');
        if (!in_array($channel, array_keys(self::CHANNELS), true)) {
            throw ValidationException::withMessages(['bundle_channel' => 'کانال فروش بسته را انتخاب کنید.']);
        }
        $site = $channel !== 'erp';
        if ($product || $site) {
            abort_unless($request->user()?->hasPermission('products.change_status'), 403);
        }
        $at = null;
        if ($site) {
            $mode = $request->input('bundle_publish_mode');
            if (!in_array($mode, ['immediate', 'scheduled'], true)) {
                throw ValidationException::withMessages(['bundle_publish_mode' => 'روش انتشار سایت را انتخاب کنید.']);
            }
            if ($mode === 'scheduled') {
                $at = self::scheduledTime($request->input('bundle_publish_date'), $request->input('bundle_publish_time'));
                if (!$at->isFuture() && !$product?->bundlePublicationTime()?->equalTo($at)) {
                    throw ValidationException::withMessages(['bundle_publish_date' =>
                        'تاریخ و ساعت آینده را به وقت تهران انتخاب کنید یا انتشار فوری را بزنید.']);
                }
            }
        }

        return [
            'bundle_erp_sales_enabled' => $channel !== 'site',
            'bundle_site_auto_publish' => $site,
            'bundle_site_publish_at' => $at?->toDateTimeString(),
        ];
    }

    public static function scheduledTime(mixed $date, mixed $time): CarbonImmutable
    {
        $date = is_string($date) ? PhoneNormalizer::normalizeDigits(trim($date)) : '';
        $time = is_string($time) ? PhoneNormalizer::normalizeDigits(trim($time)) : '';
        $errors = [];
        if (!preg_match('~^[0-9]{4}/[0-9]{2}/[0-9]{2}$~D', $date)
            || !($gregorian = JalaliDate::toGregorianDate($date))) {
            $errors['bundle_publish_date'] = 'تاریخ شمسی معتبر را با قالب ۱۴۰۵/۰۹/۲۹ وارد کنید.';
        }
        if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
            $errors['bundle_publish_time'] = 'ساعت تهران را با قالب ۲۴ ساعته مانند ۲۱:۰۰ وارد کنید.';
        }
        if ($errors) throw ValidationException::withMessages($errors);

        return CarbonImmutable::createFromFormat('!Y-m-d H:i', $gregorian.' '.$time, self::TIMEZONE)->utc();
    }

    /** The Site's published scope compares local wall time to Carbon::now() in Tehran. */
    public static function siteFields(Product $product): array
    {
        return [
            'published' => $product->is_sellable && !$product->bundle_archived_at && $product->bundle_site_auto_publish,
            'publish_date' => $product->bundlePublicationTime()?->setTimezone(self::TIMEZONE)->toDateTimeString(),
        ];
    }
}
