<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng;

use App\Fork\AutoPost\Models\AutoVideo;
use Carbon\CarbonImmutable;

/**
 * Sản phẩm bị xoá ở Xưởng: video riêng chưa đăng mà AI đã gắn sản phẩm đó thì bỏ gắn và cho AI xem lại (nó sẽ chọn trong các
 * sản phẩm còn dùng). Video anh tự chọn giữ nguyên, thẻ video báo "Sản phẩm đã xoá ở Xưởng — chọn lại".
 */
final class RiengProductGone
{
    /** @return int số video đã cho AI xem lại */
    public static function release(string $code): int
    {
        $n = 0;

        AutoVideo::query()
            ->where('source', AutoVideo::SOURCE_RIENG)
            ->where('status', AutoVideo::NEW)
            ->where('product_code', $code)
            ->get()
            ->each(function (AutoVideo $v) use (&$n): void {
                $meta = (array) $v->meta;

                if (($meta['product_by'] ?? null) === 'kid') {
                    return;
                }

                // Giống "Thử lại ngay" của AI: state error + next_try_at là bây giờ thì RiengAnalyzer::pending() lấy lại.
                $ai = (array) ($meta['ai'] ?? []);
                unset($ai['product_code'], $ai['dang']);
                $meta['ai'] = array_merge($ai, ['state' => 'error', 'tries' => 0, 'next_try_at' => CarbonImmutable::now()->utc()->toIso8601String()]);
                $v->forceFill(['product_code' => null, 'quy_cach' => null, 'meta' => $meta])->save();
                $n++;
            });

        return $n;
    }
}
