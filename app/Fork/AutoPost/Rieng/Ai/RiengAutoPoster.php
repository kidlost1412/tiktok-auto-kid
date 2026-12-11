<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng\Ai;

use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\RiengBatch;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Scheduling\Planner;
use App\Fork\AutoPost\Rieng\RiengInfo;
use App\Fork\AutoPost\Rieng\RiengMusic;
use App\Models\SocialAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Kho riêng tự đăng theo khung: Planner gọi `postNext` cho mỗi giờ trống, TRƯỚC video Xưởng.
 * Video được đăng khi: bật tự đăng, còn file, đã có sản phẩm hợp lệ với giỏ của kênh, kênh nằm trong kênh được phép
 * (video > kênh của thư mục gốc; thư mục chưa chọn kênh thì không tự đăng), caption sẵn sàng theo cài đặt, và video trùng thì chủ app đã bấm "Vẫn đăng" (khi cài "hỏi trước").
 * Mỗi video chỉ đăng một lần trên một kênh (giữ chỗ new → reserved như Đăng hàng loạt).
 */
class RiengAutoPoster
{
    /** Video vừa tạo bài lỗi thì không thử lại tự động trong ngần này giờ. */
    public const int ERROR_PAUSE_HOURS = 6;

    /** Đuôi lý do khi video trùng đang chờ anh: thẻ video không lặp lại lý do này (đã có khung "Trùng video"). */
    public const string DUP_HOLD = ', chờ anh bấm "Vẫn đăng"';

    public function __construct(private readonly RiengBatch $batch) {}

    /**
     * Thử đăng một video riêng vào giờ `$slot` của kênh. true = đã tạo bài.
     *
     * @param  array<string, list<string|null>>  $allowed  mã sản phẩm => quy cách có giỏ hợp lệ trên kênh (CartRules)
     */
    public function postNext(SocialAccount $social, array $allowed, CarbonImmutable $slot, ?CarbonImmutable $now = null): bool
    {
        $settings = RiengAutoSettings::get();

        if (! $settings['enabled'] || $allowed === []) {
            return false;
        }

        foreach ($this->candidates($social, $allowed, $settings, $now ?? CarbonImmutable::now(), $slot) as [$video, $qc, $caption, $tags]) {
            $error = $this->batch->postOne($social, (int) $video->id, (string) $video->product_code, $qc, $caption, $tags, $slot);

            if ($error === null) {
                Log::info('Kho riêng tự đăng: đã xếp video.', ['video_id' => $video->id, 'social_account_id' => $social->id]);

                return true;
            }

            $fresh = AutoVideo::query()->find($video->id);

            if ($fresh !== null) {
                $meta = (array) $fresh->meta;
                $meta['auto_error'] = mb_substr($error, 0, 300);
                $meta['auto_error_at'] = CarbonImmutable::now()->toIso8601String();
                $fresh->forceFill(['meta' => $meta])->save();
            }

            Log::warning('Kho riêng tự đăng: tạo bài lỗi, thử video khác.', ['video_id' => $video->id, 'error' => $error]);
        }

        return false;
    }

    /**
     * Video đăng được lên kênh này (có `$slot` thì theo kế hoạch ngày của thư mục: một sản phẩm, hoặc trộn đều: khác sản phẩm bài trước,
     * sản phẩm có ít bài nhất trong ngày trước, rồi sản phẩm đăng lâu nhất; trong một sản phẩm thì video cũ trước). Mỗi phần tử: [video, quy cách, caption, hashtag AI].
     *
     * @param  array<string, list<string|null>>  $allowed
     * @return list<array{0: AutoVideo, 1: ?string, 2: string, 3: list<string>}>
     */
    public function candidates(SocialAccount $social, array $allowed, ?array $settings = null, ?CarbonImmutable $now = null, ?CarbonImmutable $slot = null): array
    {
        $settings ??= RiengAutoSettings::get();
        $now ??= CarbonImmutable::now();
        $out = [];

        $videos = AutoVideo::query()
            ->where('source', AutoVideo::SOURCE_RIENG)
            ->where('status', AutoVideo::NEW)
            ->whereNull('files_deleted_at')
            ->notHeld()
            ->whereIn('product_code', array_keys($allowed))
            ->orderBy('id')
            ->limit(300)
            ->get();

        $folders = RiengFolder::query()->get()->keyBy('id');
        $date = $slot?->setTimezone(Planner::zone())->format('Y-m-d');

        foreach ($videos as $v) {
            if ($this->blocker($v, (string) $social->id, $allowed, $settings, $now) !== null) {
                continue;
            }

            // Ngày chỉ đăng một sản phẩm: video sản phẩm khác không được lấp chỗ (khung thừa để trống cho nguồn khác).
            $plan = $date !== null ? ($folders[(int) data_get($v->meta, 'folder_id')] ?? null)?->planFor($date) : null;

            if ($plan !== null && $plan !== 'mix' && $plan !== (string) $v->product_code) {
                continue;
            }

            $caption = (string) $this->captionFor($v, $settings);
            $out[] = [$v, $this->quyCachFor($v, $allowed), $caption, $this->hashtagsFor($v, $caption)];
        }

        return $slot !== null ? $this->shuffled($out, $social, $slot) : $out;
    }

    /**
     * Trộn thông minh: xếp ứng viên theo (khác sản phẩm bài ngay trước, ít bài nhất trong ngày trên kênh, sản phẩm đăng lâu nhất), video cũ trước.
     *
     * @param  list<array{0: AutoVideo, 1: ?string, 2: string, 3: list<string>}>  $out
     * @return list<array{0: AutoVideo, 1: ?string, 2: string, 3: list<string>}>
     */
    private function shuffled(array $out, SocialAccount $social, CarbonImmutable $slot): array
    {
        if (count($out) < 2) {
            return $out;
        }

        $zone = Planner::zone();
        $local = $slot->setTimezone($zone);
        $when = 'coalesce(posted_at, scheduled_for)';
        $sent = AutoVideo::query()
            ->where('social_account_id', $social->id)
            ->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED, AutoVideo::POSTED])
            ->whereNotNull('product_code')
            ->whereRaw("$when is not null");
        $before = (clone $sent)->whereRaw("$when < ?", [$slot->utc()->format('Y-m-d H:i:s')])->orderByRaw("$when desc")->first(['product_code']);
        $today = (clone $sent)->whereRaw("$when >= ?", [$local->startOfDay()->utc()->format('Y-m-d H:i:s')])
            ->whereRaw("$when < ?", [$local->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s')])
            ->selectRaw('product_code, count(*) as n')->groupBy('product_code')->pluck('n', 'product_code');
        $last = (clone $sent)->whereRaw("$when < ?", [$slot->utc()->format('Y-m-d H:i:s')])
            ->selectRaw("product_code, max($when) as t")->groupBy('product_code')->pluck('t', 'product_code');
        $prev = $before?->product_code;

        usort($out, function (array $a, array $b) use ($prev, $today, $last): int {
            $ka = (string) $a[0]->product_code;
            $kb = (string) $b[0]->product_code;

            return [$ka === $prev, (int) ($today[$ka] ?? 0), (string) ($last[$ka] ?? ''), $a[0]->id]
                <=> [$kb === $prev, (int) ($today[$kb] ?? 0), (string) ($last[$kb] ?? ''), $b[0]->id];
        });

        return $out;
    }

    /**
     * Lý do (tiếng Việt, ngắn) khiến video chưa tự đăng lên kênh này; null = đăng được.
     * `$channelId` null = xét chung (không theo kênh nào), dùng cho thẻ video.
     *
     * @param  array<string, list<string|null>>|null  $allowed
     */
    public function blocker(AutoVideo $v, ?string $channelId, ?array $allowed, array $settings, ?CarbonImmutable $now = null): ?string
    {
        $now ??= CarbonImmutable::now();
        $meta = (array) $v->meta;
        $ai = (array) ($meta['ai'] ?? []);

        // AI đang xem (kết quả có thể đổi sản phẩm / caption): chờ AI xong rồi mới đăng.
        if (is_array($dang = $ai['dang'] ?? null) && CarbonImmutable::parse((string) ($dang['luc'] ?? 'now'))->diffInMinutes($now, true) < 40) {
            return empty($dang['tong']) ? 'AI sắp xem video' : "AI đang xem (bước {$dang['buoc']}/{$dang['tong']})";
        }

        if (! filled($v->product_code)) {
            $retryAt = (string) ($ai['next_try_at'] ?? '');

            return match ($ai['state'] ?? null) {
                null => 'Chờ AI xem video',
                'error' => (int) ($ai['tries'] ?? 0) > 0 && $retryAt > $now->utc()->toIso8601String()
                    ? 'AI chưa xem được, thử lại lúc '.RiengAiStatus::clock($retryAt, $now)
                    : 'Chờ AI xem lại video',
                'gave_up' => 'AI không xem được, anh chọn sản phẩm',
                default => 'Anh chọn sản phẩm',
            };
        }

        if (filled($meta['auto_error_at'] ?? null) && CarbonImmutable::parse($meta['auto_error_at'])->addHours(self::ERROR_PAUSE_HOURS)->greaterThan($now)) {
            return 'Lần đăng trước lỗi: '.($meta['auto_error'] ?? '');
        }

        // Trùng với video ĐÃ gửi TikTok (hẹn giờ/đã đăng): không tự đăng lại dù cài đặt trùng là "cứ đăng", trừ khi anh bấm "Vẫn đăng".
        if (! ($meta['dup_ok'] ?? false) && (is_numeric($meta['duplicate_of'] ?? null) || is_array($meta['sent_print'] ?? null)) && ($sent = (new RiengInfo)->sentDuplicate($v)) !== null) {
            return $sent['text'].self::DUP_HOLD;
        }

        if (is_numeric($meta['duplicate_of'] ?? null) && $settings['duplicates'] === 'ask' && ! ($meta['dup_ok'] ?? false)) {
            return 'Trùng video'.self::DUP_HOLD;
        }

        if ($this->captionFor($v, $settings) === null) {
            return $settings['caption_mode'] === 'ai'
                ? (in_array($ai['state'] ?? null, ['ok', 'unsure'], true) && filled($ai['caption'] ?? null) && $settings['approve_first'] ? 'Chờ anh duyệt caption' : 'Chờ AI viết caption')
                : 'Chờ anh viết caption';
        }

        $channels = $this->channelsFor($v);

        if ($channels === []) {
            return 'Thư mục chưa chọn kênh đăng';
        }

        if ($channelId !== null && ! in_array($channelId, $channels, true)) {
            return 'Không thuộc kênh này';
        }

        if ($allowed !== null && $this->quyCachFor($v, $allowed) === false) {
            return 'Anh chọn quy cách sản phẩm';
        }

        if (($noMusic = app(RiengMusic::class)->blocker($v)) !== null) {
            return $noMusic;
        }

        return null;
    }

    /** Kênh được đăng: chọn riêng cho video > kênh của thư mục gốc > [] (chưa chọn kênh thì không tự đăng). @return list<string> */
    public function channelsFor(AutoVideo $v): array
    {
        $own = RiengAutoSettings::ids(data_get($v->meta, 'channels'));

        if ($own !== []) {
            return $own;
        }

        $folder = data_get($v->meta, 'folder_id');
        $account = is_numeric($folder) ? RiengFolder::query()->whereKey((int) $folder)->value('social_account_id') : null;

        return filled($account) ? [(string) $account] : [];
    }

    /**
     * Caption sẽ đăng; null = chưa sẵn sàng (chờ AI / chờ duyệt / chờ chủ app viết).
     * Chủ app tự viết (caption_source = kid) luôn được dùng. '' = đăng không caption.
     */
    public function captionFor(AutoVideo $v, array $settings): ?string
    {
        if ($v->caption_source === 'kid' && filled($v->caption)) {
            return trim((string) $v->caption);
        }

        $ai = (array) data_get($v->meta, 'ai', []);

        if ($settings['caption_mode'] === 'ai') {
            $ready = in_array($ai['state'] ?? null, ['ok', 'unsure'], true) && filled($ai['caption'] ?? null);

            if ($ready && (! $settings['approve_first'] || ($ai['approved'] ?? false))) {
                return (string) $ai['caption'];
            }

            // AI đã xem (hoặc bỏ cuộc) mà không có caption dùng được: tuỳ cài đặt cho đăng không chữ.
            $settled = in_array($ai['state'] ?? null, ['ok', 'unsure', 'gave_up'], true);

            return $settled && ! ($ready && $settings['approve_first']) && $settings['empty_caption_ok'] ? '' : null;
        }

        return $settings['empty_caption_ok'] ? '' : null;
    }

    /**
     * Hashtag AI viết (3 cái, như video Xưởng) đi kèm caption; app còn thêm hashtag của sản phẩm theo cài đặt sản phẩm.
     * Đăng không chữ thì không kèm hashtag.
     *
     * @return list<string>
     */
    public function hashtagsFor(AutoVideo $v, string $caption): array
    {
        if ($caption === '') {
            return [];
        }

        // Chủ app đã sửa hashtag thì dùng đúng hashtag đó (kể cả để trống), không thì hashtag AI đề xuất.
        $kid = data_get($v->meta, 'kid_hashtags');

        return array_values(array_filter(is_array($kid) ? $kid : (array) data_get($v->meta, 'ai.hashtags', []), 'is_string'));
    }

    /**
     * Quy cách gắn giỏ trên kênh: video đã chọn thì phải nằm trong danh sách; chưa chọn mà kênh chỉ có một lựa chọn thì dùng nó.
     * false = không xác định được (sản phẩm chưa có giỏ trên kênh, hoặc kênh có nhiều quy cách mà video chưa chọn quy cách nào của kênh này).
     *
     * @param  array<string, list<string|null>>  $allowed
     */
    public function quyCachFor(AutoVideo $v, array $allowed): string|false|null
    {
        $options = $allowed[(string) $v->product_code] ?? [];

        if ($options === []) {
            return false;
        }

        if (in_array('*', $options, true)) {
            return filled($v->quy_cach) ? (string) $v->quy_cach : null;
        }

        // Quy cách đã lưu nằm trong danh sách của kênh này thì dùng. Không nằm trong đó (lưu từ kênh khác / AI) thì bỏ qua,
        // không chặn: xét như video chưa chọn quy cách (kênh chỉ có một lựa chọn thì dùng nó, nhiều thì bắt chọn).
        if (filled($v->quy_cach) && in_array((string) $v->quy_cach, $options, true)) {
            return (string) $v->quy_cach;
        }

        if (in_array(null, $options, true)) {
            return null;
        }

        return count($options) === 1 ? $options[0] : false;
    }
}
