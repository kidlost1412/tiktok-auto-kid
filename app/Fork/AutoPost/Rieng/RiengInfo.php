<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng;

use App\Fork\AutoPost\Media\ProductImageLookup;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\SentArchive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/** Thông tin hiển thị riêng của video riêng: cờ trùng video và sản phẩm đã gắn. Dùng chung cho trang Kho riêng và khung xem video. */
final class RiengInfo
{
    /**
     * Cờ "trùng video" cho nhiều video một lượt (một truy vấn lấy video gốc).
     *
     * @param  iterable<AutoVideo>  $videos
     * @return array<int, array{id: int, where: string, state: string, text: string, link: ?string, sent: bool, channel: ?string, at: ?string}> theo id video, chỉ video bị trùng
     */
    public function duplicates(iterable $videos): array
    {
        $map = [];

        foreach ($videos as $v) {
            $of = data_get($v->meta, 'duplicate_of');

            if ($v->isRieng() && is_numeric($of)) {
                $map[(int) $v->id] = (int) $of;
            } elseif ($v->isRieng() && is_array($print = data_get($v->meta, 'sent_print'))) {
                // Video gốc không còn trong DB, chỉ còn dấu vân tay (json) trong "Đã đăng/_dau-van-tay".
                $prints[(int) $v->id] = $print;
            }
        }

        $out = [];

        foreach ($prints ?? [] as $id => $print) {
            $out[$id] = $this->fromPrint($print);
        }

        if ($map === []) {
            return $out;
        }

        $originals = AutoVideo::query()->with('socialAccount:id,username,display_name')->whereIn('id', array_unique(array_values($map)))->get()->keyBy('id');

        foreach ($map as $id => $of) {
            $out[$id] = $this->describe($of, $originals[$of] ?? null);
        }

        return $out;
    }

    /**
     * Video đã gửi TikTok (hẹn giờ hoặc đã đăng)? Dùng để chặn tự đăng lại: video gốc trong DB, hoặc dấu vân tay còn lại.
     * Trả mô tả như `describe()` khi video trùng với một video đã gửi, ngược lại null.
     *
     * @return array{id: int, where: string, state: string, text: string, link: ?string, sent: bool, channel: ?string, at: ?string}|null
     */
    public function sentDuplicate(AutoVideo $v): ?array
    {
        $of = data_get($v->meta, 'duplicate_of');

        if (is_numeric($of)) {
            $original = AutoVideo::query()->with('socialAccount:id,username,display_name')->find((int) $of);
            $d = $this->describe((int) $of, $original);

            return $d['sent'] ? $d : null;
        }

        return is_array($print = data_get($v->meta, 'sent_print')) ? $this->fromPrint($print) : null;
    }

    /**
     * @param  array<string, mixed>  $print
     * @return array{id: int, where: string, state: string, text: string, link: ?string, sent: bool, channel: ?string, at: ?string}
     */
    private function fromPrint(array $print): array
    {
        $channel = filled($print['kenh'] ?? null) ? '@'.ltrim((string) $print['kenh'], '@') : null;
        $at = filled($print['luc'] ?? null) ? (string) $print['luc'] : null;
        $link = $print['tiktok_link'] ?? null;
        $state = ($print['trang_thai'] ?? null) === 'da_hen' ? AutoVideo::SCHEDULED : AutoVideo::POSTED;

        return [
            'id' => 0, 'where' => 'print', 'state' => $state, 'sent' => true, 'channel' => $channel, 'at' => $at,
            'text' => self::sentText($state, $channel, $at),
            'link' => is_string($link) && preg_match('#^https://#i', $link) === 1 ? $link : null,
        ];
    }

    /** "Đã đăng trên @kênh · 14:30 09/12" (đã hẹn thì "Đã hẹn trên ..."). */
    public static function sentText(string $state, ?string $channel, ?string $at): string
    {
        $when = null;

        if ($at !== null) {
            try {
                $when = CarbonImmutable::parse($at)->setTimezone(RiengScanner::TZ)->format('H:i d/m');
            } catch (Throwable) {
            }
        }

        return ($state === AutoVideo::POSTED ? 'Đã đăng' : 'Đã hẹn').' trên '.($channel ?? 'TikTok').($when !== null ? ' · '.$when : '');
    }

    /** @return array{id: int, where: string, state: string, text: string, link: ?string, sent: bool, channel: ?string, at: ?string} */
    public function describe(int $originalId, ?AutoVideo $original): array
    {
        if ($original === null) {
            return ['id' => $originalId, 'where' => 'gone', 'state' => 'gone', 'text' => 'Trùng một video đã có (video gốc không còn trong app)', 'link' => null, 'sent' => false, 'channel' => null, 'at' => null];
        }

        $tz = RiengScanner::TZ;
        $held = $original->status === AutoVideo::POSTED && $original->posted_at?->isFuture();
        $state = $original->effectiveStatus();
        $link = data_get($original->stats, 'link');
        $link = is_string($link) && preg_match('#^https://#i', $link) === 1 ? $link : null;
        $where = $original->isRieng() ? 'rieng' : 'hub';

        $statePart = match ($state) {
            AutoVideo::SCHEDULED, AutoVideo::RESERVED => 'đã hẹn '.(($held ? $original->posted_at : $original->scheduled_for)?->copy()->timezone($tz)->format('H:i d/m') ?? 'giờ đăng'),
            AutoVideo::POSTED => 'đã đăng',
            AutoVideo::FAILED => 'đăng lỗi',
            AutoVideo::SKIPPED => 'đã bỏ qua',
            default => $where === 'rieng' ? null : 'chưa đăng',
        };

        // Video gốc đã nằm trên TikTok (hẹn giờ hoặc đã đăng): nói thẳng "Đã đăng trên @kênh · giờ", kèm link khi có.
        if ($original->status === AutoVideo::POSTED || ($original->status === AutoVideo::SCHEDULED && SentArchive::onTikTok($original))) {
            $channel = $original->socialAccount ? '@'.($original->socialAccount->username ?: $original->socialAccount->display_name) : null;
            $when = ($state === AutoVideo::POSTED ? ($original->posted_at ?? $original->scheduled_for) : ($held ? $original->posted_at : $original->scheduled_for)) ?? $original->updated_at;
            $at = $when?->copy()->timezone($tz)->toIso8601String();

            return ['id' => (int) $original->id, 'where' => $where, 'state' => $state, 'text' => self::sentText($state, $channel, $at), 'link' => $link, 'sent' => true, 'channel' => $channel, 'at' => $at];
        }

        $text = 'Trùng video #'.$original->id.' · '.($where === 'rieng' ? 'trùng video riêng khác' : 'Kho Xưởng Video').($statePart !== null ? ' · '.$statePart : '');

        return ['id' => (int) $original->id, 'where' => $where, 'state' => $state, 'text' => $text, 'link' => $state === AutoVideo::POSTED ? $link : null, 'sent' => false, 'channel' => null, 'at' => null];
    }

    /**
     * Sản phẩm đã gắn cho video riêng (có sau khi hẹn giờ): tên + ảnh nhỏ. null nếu chưa gắn.
     *
     * @param  Collection<string, AutoProduct>  $products
     * @return array{code: string, name: string, image: ?string}|null
     */
    public function product(AutoVideo $v, Collection $products, ProductImageLookup $images): ?array
    {
        if (! filled($v->product_code)) {
            return null;
        }

        $p = $products[$v->product_code] ?? null;

        return [
            'code' => (string) $v->product_code,
            'name' => (string) ($p?->short_name ?: $v->product_code),
            'image' => $images->forSlot($v->social_account_id ? (string) $v->social_account_id : null, (string) $v->product_code, $v->quy_cach),
        ];
    }
}
