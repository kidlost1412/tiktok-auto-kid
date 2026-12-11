<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Shop;

use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\VideoLibrary;
use Illuminate\Support\Facades\DB;

/**
 * "Gộp vào sản phẩm…": chủ app tự chọn sản phẩm đích (không bao giờ tự gộp theo tên).
 * Chuyển giỏ từng kênh (kênh đích đã có giỏ ở ô đó thì giữ giỏ của đích), chuyển video `new` sang mã đích
 * (quy cách chỉ giữ khi hợp lệ với đích; video riêng chưa gửi, kể cả đang lỗi, đổi mã và bỏ quy cách), rồi tắt sản phẩm nguồn. Bài đã xếp lịch không đổi: đăng nốt như cũ.
 */
final class ProductMerge
{
    /** @return array{links: int, dropped: int, videos: int} */
    public function merge(AutoProduct $source, AutoProduct $target): array
    {
        $codes = CartRules::quyCachCodes($target);

        return DB::transaction(function () use ($source, $target, $codes): array {
            $links = 0;
            $dropped = 0;

            foreach (ProductLink::query()->where('auto_product_id', $source->code)->get() as $link) {
                $qc = filled($link->quy_cach) ? (string) $link->quy_cach : null;

                if (in_array($qc, $codes, true) && ! ProductLink::slot((string) $link->social_account_id, $target->code, $qc)->exists()) {
                    $link->update(['auto_product_id' => $target->code]);
                    $links++;
                } else {
                    $link->delete();
                    $dropped++;
                }
            }

            $videos = 0;

            foreach (AutoVideo::query()->where('product_code', $source->code)->whereIn('status', [AutoVideo::NEW, AutoVideo::FAILED])->get() as $video) {
                $qc = filled($video->quy_cach) ? (string) $video->quy_cach : null;

                if ($video->isRieng()) {
                    // Quy cách đã chọn là của sản phẩm cũ: để anh/AI chọn lại theo giỏ của sản phẩm đích.
                    $video->update(['product_code' => $target->code, 'quy_cach' => null]);
                } elseif ($video->status === AutoVideo::NEW) {
                    $video->update(['product_code' => $target->code, 'quy_cach' => in_array($qc, $codes, true) ? $qc : null]);
                } else {
                    continue;
                }

                $videos++;
            }

            // Đã xoá ở Xưởng thì giữ nguyên lý do đó; còn hồ sơ ở Xưởng thì tắt tay (đồng bộ không tự bật lại).
            if ($source->enabled) {
                $source->update(['enabled' => false, 'disabled_reason' => AutoProduct::OFF_USER]);
            }

            return ['links' => $links, 'dropped' => $dropped, 'videos' => $videos];
        });
    }

    /**
     * Các sản phẩm có tên (chuẩn hoá) chứa nhau, vd "kichrecucmanh" nằm trong "kichrecucmanhtc01". Chỉ để gợi ý, không tự gộp.
     *
     * @param  iterable<AutoProduct>  $products
     * @return array<string, list<string>> mã sản phẩm => mã các sản phẩm tên gần giống
     */
    public static function similar(iterable $products): array
    {
        $list = [];

        foreach ($products as $p) {
            if ($p->code !== 'video-vuon') {
                $list[] = [$p, VideoLibrary::nameKeys($p)];
            }
        }

        $out = [];

        foreach ($list as [$a, $ka]) {
            foreach ($list as [$b, $kb]) {
                if ($a->code === $b->code) {
                    continue;
                }

                foreach ($ka as $x) {
                    foreach ($kb as $y) {
                        // Tên quá ngắn (< 4 ký tự) thì chứa nhau là chuyện thường: bỏ qua.
                        if (min(strlen($x), strlen($y)) >= 4 && (str_contains($x, $y) || str_contains($y, $x))) {
                            $out[$a->code][$b->code] = $b->code;
                        }
                    }
                }
            }
        }

        return array_map('array_values', $out);
    }
}
