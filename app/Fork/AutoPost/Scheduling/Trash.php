<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Scheduling;

use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoSetting;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\RiengFiles;
use App\Fork\AutoPost\Shop\CartRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thùng rác video: video anh "xoá" (PostEdits::remove) nằm đây DAYS ngày và khôi phục được về kho.
 * Xoá trong thùng rác (hoặc để quá DAYS ngày) là xoá hẳn khỏi app; dòng video vẫn giữ làm dấu để quét lại không nạp lại.
 * Video hub: file gốc không bao giờ bị xoá. Video Kho riêng: file nằm ở <thư mục>/_thung-rac và bị xoá khi xoá hẳn hoặc quá hạn.
 */
final class Trash
{
    /** Số ngày giữ mặc định; anh chọn lại ở trang Thùng rác (AutoSetting `trash.days`). */
    public const int DAYS = 30;

    public const array CHOICES = [1, 7, 15, 30];

    public const string SETTING = 'trash.days';

    public static function days(): int
    {
        $n = (int) AutoSetting::read(self::SETTING, (string) self::DAYS);

        return in_array($n, self::CHOICES, true) ? $n : self::DAYS;
    }

    public static function setDays(int $days): void
    {
        AutoSetting::write(self::SETTING, (string) $days);
    }

    /** @return Builder<AutoVideo> */
    public static function query(): Builder
    {
        return AutoVideo::query()
            ->whereNotNull('trashed_at')
            ->whereNull('purged_at')
            ->where('trashed_at', '>=', CarbonImmutable::now()->subDays(self::days()));
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $hub = AutoProduct::query()->get()->keyBy('code');
        $now = CarbonImmutable::now();

        return self::query()->orderByDesc('trashed_at')->limit(500)->get()
            ->map(function (AutoVideo $v) use ($hub, $now): array {
                $until = CarbonImmutable::instance($v->trashed_at)->addDays(self::days());

                return [
                    'id' => $v->id,
                    'path' => $v->path,
                    'file_name' => $v->file_name,
                    'source' => $v->source,
                    'product_label' => $v->product_code ? CartRules::label($hub[$v->product_code] ?? null, (string) $v->product_code, $v->quy_cach) : null,
                    'caption' => $v->caption,
                    'trashed_at' => $v->trashed_at?->toIso8601String(),
                    'days_left' => max(0, (int) ceil($now->diffInHours($until, false) / 24)),
                    'size' => $v->isRieng() ? RiengFiles::size($v) : null,
                    'file_ok' => is_file((string) $v->path),
                ];
            })->values()->all();
    }

    /**
     * Tổng video + dung lượng file sẽ giải phóng khi "Dọn sạch" (mọi video trong thùng rác, bất kể số ngày giữ).
     *
     * @return array{count: int, bytes: int}
     */
    public static function totals(): array
    {
        $bytes = 0;
        $count = 0;

        self::everything()->each(function (AutoVideo $v) use (&$bytes, &$count): void {
            $count++;
            $bytes += $v->isRieng() && is_file((string) $v->path) ? RiengFiles::size($v) : 0;
        });

        return ['count' => $count, 'bytes' => $bytes];
    }

    /** @return Builder<AutoVideo> mọi video đang trong thùng rác, kể cả quá hạn chưa dọn */
    private static function everything(): Builder
    {
        return AutoVideo::query()->whereNotNull('trashed_at')->whereNull('purged_at');
    }

    public function count(): int
    {
        return self::query()->count();
    }

    /** Khôi phục về kho (chưa xếp lịch). */
    public function restore(AutoVideo $video): string
    {
        $this->assertInTrash($video);
        $meta = (array) $video->meta;
        unset($meta['removed_by_owner']);

        if ($video->isRieng()) {
            // File về chỗ cũ trước (không dời được thì ném lỗi, video vẫn ở thùng rác). Video anh từng đánh dấu đã đăng thì về lại "đã đăng".
            app(RiengFiles::class)->fromTrash($video);
            $meta = (array) $video->meta;
            unset($meta['removed_by_owner']);
        }

        $video->forceFill([
            'status' => $video->isRieng() && ! empty($meta['marked_posted']) ? AutoVideo::POSTED : AutoVideo::NEW,
            'skip_reason' => null,
            'trashed_at' => null,
            'meta' => $meta === [] ? null : $meta,
        ])->save();

        Log::info('Khôi phục video từ thùng rác.', ['video_id' => $video->id]);

        return is_file((string) $video->path)
            ? 'Đã khôi phục video về kho.'
            : 'Đã khôi phục video về kho, nhưng không thấy file video trên ổ đĩa (ổ đĩa đang tắt hoặc file đã bị xoá).';
    }

    /** Xoá hẳn khỏi app (không khôi phục được nữa). File gốc trên ổ đĩa vẫn còn. */
    public function purge(AutoVideo $video): void
    {
        $this->assertInTrash($video);

        if ($video->isRieng()) {
            app(RiengFiles::class)->deleteTrashed($video);
        }

        $video->forceFill(['purged_at' => now(), 'skip_reason' => 'Anh đã xoá hẳn video này'])->save();
        Log::info('Xoá hẳn video trong thùng rác.', ['video_id' => $video->id]);
    }

    /** Dọn sạch: xoá hẳn mọi video trong thùng rác ngay (không xét số ngày giữ). @return array{count: int, bytes: int} */
    public function purgeAll(): array
    {
        $totals = self::totals();

        self::everything()->where('source', AutoVideo::SOURCE_RIENG)->each(fn (AutoVideo $v) => app(RiengFiles::class)->deleteTrashed($v));
        self::everything()->update(['purged_at' => now(), 'skip_reason' => 'Anh đã xoá hẳn video này', 'updated_at' => now()]);

        return $totals;
    }

    /**
     * Video riêng quá hạn thùng rác: xoá file trong `_thung-rac` rồi đánh dấu xoá hẳn. Gọi trong lượt quét (đã giữ khoá quét).
     *
     * @return int số video đã xoá hẳn
     */
    public static function purgeExpired(): int
    {
        $n = 0;

        AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->whereNotNull('trashed_at')->whereNull('purged_at')
            ->where('trashed_at', '<', CarbonImmutable::now()->subDays(self::days()))
            ->each(function (AutoVideo $v) use (&$n): void {
                app(RiengFiles::class)->deleteTrashed($v, true);
                $v->forceFill(['purged_at' => now(), 'skip_reason' => 'Quá hạn thùng rác, đã xoá hẳn'])->save();
                $n++;
            });

        return $n;
    }

    private function assertInTrash(AutoVideo $video): void
    {
        if (! self::query()->whereKey($video->id)->exists()) {
            throw new RuntimeException('Video này không còn trong thùng rác.');
        }
    }
}
