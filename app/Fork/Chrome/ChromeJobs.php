<?php

declare(strict_types=1);

namespace App\Fork\Chrome;

use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Persona\CoverStore;
use App\Fork\AutoPost\SentArchive;
use App\Fork\AutoPost\Shop\CartRules;
use App\Fork\AutoPost\Shop\ShopSync;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Fork\Chrome\Models\ChromeClient;
use App\Fork\Chrome\Models\ChromeJob;
use App\Fork\Chrome\Support\ChromeOutcome;
use App\Fork\Chrome\Support\ChromeRefusal;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Services\Social\ContentSanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Máy trạng thái của việc đăng TikTok qua tiện ích Chrome (TikTok Auto Kid), chuyển từ
 * src/web/api/services/ext.py của hệ cũ. Giao thức: extension/autotok/PROTOCOL.md.
 *
 * Luật an toàn:
 *  - authorize và revoke là hai UPDATE có điều kiện, chỉ một bên thắng;
 *  - kết quả đầu tiên được giữ, kết quả trùng chỉ tăng bộ đếm;
 *  - job đã authorized mà quá hạn không có kết quả thì thành uncertain, không bao giờ tự đăng lại;
 *  - không bao giờ đăng thay bằng API TikTok.
 *
 * Mọi hằng số thời gian tính bằng GIÂY.
 */
final class ChromeJobs
{
    public const int PROTOCOL_MIN = 1;

    public const int PROTOCOL_MAX = 1;

    public const int ONLINE_WINDOW = 90;

    /**
     * Chrome phải nhận bài hẹn giờ trước giờ đăng ngần này: tải video lên thực tế 3–5 phút + TikTok đòi hẹn cách >= 15 phút
     * + dự phòng. (Trước là 35 phút, quá dư: bài trong 37 phút tới phải đăng thẳng.)
     */
    public const int SCHEDULE_LEAD = 25 * 60;

    /** Job claimed quá lâu mà chưa có progress thì trả về queued (claim mồ côi). */
    public const int ORPHAN_CLAIM_AFTER = 60;

    /** TikTok chỉ cho hẹn giờ tối đa 10 ngày; giữ 9,5 ngày để còn dư cho thời gian tải video. */
    public const int SCHEDULE_MAX_AHEAD = 9 * 86400 + 43200;

    public const int STALE_AFTER = 120;

    public const int UPLOAD_WITHIN = 15 * 60;

    public const int RESULT_WITHIN = 180;

    public const int PAIR_VALID = 5 * 60;

    public const int PAIR_MAX_TRIES = 5;

    public const int LAUNCH_EVERY = 3 * 60;

    /** Số lần tối đa mở Chrome cho cùng một job. */
    public const int LAUNCH_MAX_PER_JOB = 3;

    /** Số lần tối đa giao cùng một bài cho Chrome. */
    public const int MAX_ATTEMPTS = 3;

    /** Số lần tối đa giao lại MỘT bài khi tiện ích chặn vì giỏ hàng (chưa gửi gì). 19/12: không trần → thử mỗi phút suốt 7 giờ. */
    public const int CART_RETRY_MAX = 5;

    public const string AUTO_OFF_TEXT = 'Kênh đã tắt tự động đăng — chưa đăng.';

    /** Số lần TikTok từ chối mã 5 tối đa cho MỘT bài trước khi app thôi gửi lại. */
    public const int PARAM_RETRY_MAX = 3;

    /** Độ dài caption tối đa tiện ích chấp nhận (extension/autotok/lib.js MAX_CAPTION_LENGTH). */
    public const int MAX_CAPTION_LENGTH = 2200;

    /** TikTok cần hẹn giờ cách hiện tại ít nhất 15 phút; tiện ích được phép đẩy lùi tối đa 10 phút. */
    public const int SCHEDULE_MIN_AHEAD = 15 * 60;

    public const int SCHEDULE_MAX_SHIFT = 10 * 60;

    public const string PAIR_CACHE_KEY = 'fork:chrome:pair';

    /** TikTok từ chối vì kênh đã đủ số bài hẹn giờ tối đa ("Exceeding the scheduled post quantity"). Bài chưa lên, thử lại được. */
    public const int SCHEDULE_QUOTA_CODE = 3013021;

    /** Cache: số bài đang chờ trên TikTok lúc TikTok báo đầy (giới hạn thật có thể thấp hơn cấu hình, vd. có bài hẹn tay). */
    public const string QUOTA_FULL_KEY = 'fork:chrome:tiktok-full:';

    public const string QUOTA_HELD_TEXT = 'Đang giữ trong app: kênh đã đủ số bài hẹn giờ TikTok cho phép — app tự hẹn lên khi có chỗ trống (tới giờ mà vẫn chưa hẹn được thì đăng ngay lúc đó).';

    public const string NO_RESULT_TEXT = 'Chrome đã được phép đăng nhưng không báo kết quả trong 3 phút — có thể đã đăng hoặc chưa; kiểm tra TikTok trước khi thử lại';

    public const string CANCEL_TEXT = 'Chrome đã hủy việc trước khi đăng — chưa đăng';

    public const string STALLED_TEXT = 'Chrome ngừng giữa chừng (không có tín hiệu 2 phút) — chưa đăng';

    public const string TOO_LONG_TEXT = 'Chrome tải quá 15 phút — đã dừng, chưa đăng';

    public const string MISSED_SCHEDULED_TEXT = 'Chrome không mở kịp trước giờ hẹn (cần nhận việc trước giờ hẹn 25 phút) — chưa đăng';

    public const string MISSED_NOW_TEXT = 'Chrome không mở kịp trong thời gian chờ — chưa đăng';

    public const string ANOMALY_TEXT = 'Chrome báo đã đăng khi chưa được cấp quyền — không rõ đã đăng hay chưa; kiểm tra TikTok trước khi thử lại';

    /** Giây một job đăng ngay được chờ Chrome nhận (config fork.chrome.now_claim_within_minutes, mặc định 120 phút). */
    public static function nowClaimWithin(): int
    {
        return max(1, (int) config('fork.chrome.now_claim_within_minutes', 120)) * 60;
    }

    // ---------------------------------------------------------------- Ghép nối và Chrome

    /** @return array{code: string, expires_at: string, valid_s: int} */
    public function newPairCode(string $accountId): array
    {
        $now = CarbonImmutable::now();
        $expires = $now->addSeconds(self::PAIR_VALID);
        $code = sprintf('%06d', random_int(0, 999999));

        Cache::lock(self::PAIR_CACHE_KEY.':lock', 5)->block(3, function () use ($code, $accountId, $expires): void {
            Cache::put(self::PAIR_CACHE_KEY, [
                'code' => $code,
                'account_id' => $accountId,
                'expires_at' => $expires->toIso8601String(),
                'tries' => 0,
            ], $expires);
        });

        return [
            'code' => $code,
            'expires_at' => $expires->utc()->format('Y-m-d\TH:i:s\Z'),
            'valid_s' => self::PAIR_VALID,
        ];
    }

    /** @return array{ok: bool, error: ?string, tries_left: int, account_id: ?string} */
    public function usePairCode(string $code): array
    {
        return Cache::lock(self::PAIR_CACHE_KEY.':lock', 5)->block(3, function () use ($code): array {
            $pair = Cache::get(self::PAIR_CACHE_KEY);
            $now = CarbonImmutable::now();

            if (! is_array($pair) || ! isset($pair['code'], $pair['expires_at']) || $now->greaterThanOrEqualTo(CarbonImmutable::parse($pair['expires_at']))) {
                Cache::forget(self::PAIR_CACHE_KEY);

                return ['ok' => false, 'error' => 'no_code', 'tries_left' => 0, 'account_id' => null];
            }

            if (hash_equals((string) $pair['code'], $code)) {
                Cache::forget(self::PAIR_CACHE_KEY);

                return ['ok' => true, 'error' => null, 'tries_left' => 0, 'account_id' => $pair['account_id'] ?? null];
            }

            $pair['tries'] = (int) ($pair['tries'] ?? 0) + 1;
            $left = self::PAIR_MAX_TRIES - $pair['tries'];

            if ($left <= 0) {
                Cache::forget(self::PAIR_CACHE_KEY);

                return ['ok' => false, 'error' => 'no_code', 'tries_left' => 0, 'account_id' => null];
            }

            Cache::put(self::PAIR_CACHE_KEY, $pair, CarbonImmutable::parse($pair['expires_at']));

            return ['ok' => false, 'error' => 'bad_code', 'tries_left' => $left, 'account_id' => null];
        });
    }

    /** @return array{client: ChromeClient, token: string} */
    public function createClient(string $accountId, string $label, string $extVersion, int $protocol): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $client = ChromeClient::create([
            'account_id' => $accountId,
            'label' => mb_substr($label, 0, 128),
            'token_hash' => hash('sha256', $token),
            'ext_version' => mb_substr($extVersion, 0, 32),
            'protocol' => $protocol,
            'last_seen_at' => CarbonImmutable::now(),
        ]);

        return ['client' => $client, 'token' => $token];
    }

    public function clientForToken(string $token): ?ChromeClient
    {
        if ($token === '') {
            return null;
        }

        return ChromeClient::query()
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->first();
    }

    /** @param array<string, mixed> $fields */
    public function touch(ChromeClient $c, int $protocol, array $fields = []): void
    {
        $c->forceFill(['last_seen_at' => CarbonImmutable::now(), 'protocol' => $protocol, ...$fields])->save();
    }

    public function protocolOk(int $protocol): bool
    {
        return $protocol >= self::PROTOCOL_MIN && $protocol <= self::PROTOCOL_MAX;
    }

    public function isOnline(ChromeClient $c): bool
    {
        return $c->revoked_at === null
            && $c->last_seen_at !== null
            && CarbonImmutable::now()->diffInSeconds($c->last_seen_at, false) > -self::ONLINE_WINDOW;
    }

    public function inConflict(ChromeClient $c): bool
    {
        return $c->tiktok_user_id !== null
            && $this->onlineClientsFor($c->tiktok_user_id)->contains(fn (ChromeClient $other): bool => $other->id !== $c->id);
    }

    public function boundAccount(?string $tiktokUserId): ?ChromeAccount
    {
        if (blank($tiktokUserId)) {
            return null;
        }

        return ChromeAccount::query()
            ->where('enabled', true)
            ->where('tiktok_user_id', $tiktokUserId)
            ->first();
    }

    /** ok|offline|no_identity|conflict|need_reload */
    public function clientStatus(ChromeClient $c): string
    {
        return match (true) {
            ! $this->protocolOk((int) $c->protocol) => 'need_reload',
            ! $this->isOnline($c) => 'offline',
            blank($c->tiktok_user_id) => 'no_identity',
            $this->inConflict($c) => 'conflict',
            default => 'ok',
        };
    }

    /** @return array{ok: bool, reason: string} */
    public function readiness(SocialAccount $a): array
    {
        $chrome = ChromeAccount::query()->where('social_account_id', $a->id)->where('enabled', true)->first();

        if ($chrome === null || blank($chrome->tiktok_user_id)) {
            return ['ok' => false, 'reason' => 'chrome_unbound'];
        }

        $online = $this->onlineClientsFor($chrome->tiktok_user_id);

        if ($online->isEmpty()) {
            return ['ok' => false, 'reason' => 'chrome_offline'];
        }

        if ($online->count() > 1) {
            return ['ok' => false, 'reason' => 'chrome_conflict'];
        }

        if (! $this->protocolOk((int) $online->first()->protocol)) {
            return ['ok' => false, 'reason' => 'chrome_need_reload'];
        }

        return ['ok' => true, 'reason' => 'ok'];
    }

    public function isChromeAccount(SocialAccount $a): bool
    {
        return ChromeAccount::query()->where('social_account_id', $a->id)->where('enabled', true)->exists();
    }

    // ---------------------------------------------------------------- Job: tạo và đọc

    /**
     * Tạo job ở trạng thái queued. Ném ChromeRefusal (chắc chắn chưa đăng) khi bài không hợp lệ.
     */
    public function queueForPost(Post $post, string $mode): ChromeJob
    {
        if (! in_array($mode, ['scheduled', 'now'], true)) {
            throw new ChromeRefusal('Chế độ giao việc cho Chrome không hợp lệ.');
        }

        // Luôn đọc lại bản mới nhất: bài có thể vừa được sửa sau khi caller nạp nó.
        $post = Post::query()->with('socialAccount')->find($post->id)
            ?? throw new ChromeRefusal('Bài không còn tồn tại — chưa đăng.');

        $account = $post->socialAccount;
        $chrome = $account === null ? null : ChromeAccount::query()
            ->where('social_account_id', $account->id)->where('enabled', true)->first();

        if ($chrome === null || blank($chrome->tiktok_user_id)) {
            throw new ChromeRefusal('Tài khoản này chưa được gắn với Chrome — chưa đăng; hãy bật đăng qua Chrome trong Cài đặt → Kết nối Chrome.');
        }

        $item = $post->media_items->first();

        if ($item === null) {
            throw new ChromeRefusal('Bài không có video — chưa đăng.');
        }

        if ($item->isImage()) {
            throw new ChromeRefusal('Đăng ảnh (photo) qua Chrome chưa được hỗ trợ — chưa đăng.');
        }

        if (! $item->isVideo()) {
            throw new ChromeRefusal('Đăng qua Chrome chỉ hỗ trợ video — chưa đăng.');
        }

        $name = $item->original_filename ?: basename($item->path);
        $ext = strtolower(pathinfo($item->path, PATHINFO_EXTENSION) ?: pathinfo($name, PATHINFO_EXTENSION));
        $mime = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm'][$ext] ?? null;

        if ($mime === null) {
            throw new ChromeRefusal('Đăng qua Chrome chỉ nhận video mp4, mov hoặc webm — chưa đăng.');
        }

        // Bài của "Tự động đăng" trên kênh đã tắt tự động đăng: không giao cho Chrome nữa (bài đăng tay không bị chặn).
        if (AutoVideo::query()->where('post_id', $post->id)->exists()
            && AutoAccount::query()->where('social_account_id', $account->id)->where('enabled', false)->exists()) {
            throw new ChromeRefusal(self::AUTO_OFF_TEXT);
        }

        $latest = $this->latestForPost($post);

        if ($latest !== null && in_array($latest->state, ['authorized', 'uncertain', 'posted'], true)) {
            throw new ChromeRefusal('Chrome đã được cấp quyền hoặc đã đăng bài này (trạng thái '.$latest->state.') — không giao lại để tránh đăng trùng; kiểm tra TikTok trước.');
        }

        // TikTok từ chối vì đầy lịch hẹn không tính là một lần thử hỏng (bài chưa lên, chỉ chờ chỗ trống).
        $tries = ChromeJob::query()->where('post_id', $post->id)->get(['state', 'result'])
            ->reject(fn (ChromeJob $j): bool => self::isRetryableRejection($j) || self::isCartBlock($j))->count();

        if ($tries >= self::MAX_ATTEMPTS) {
            throw new ChromeRefusal('Đã thử giao cho Chrome '.self::MAX_ATTEMPTS.' lần mà chưa đăng được — kiểm tra Chrome rồi bấm thử lại bằng cách nhân bản bài.');
        }

        $cartBlocks = ChromeJob::query()->where('post_id', $post->id)->where('state', 'failed')->get(['state', 'result'])
            ->filter(fn (ChromeJob $j): bool => self::isCartBlock($j))->count();

        if ($cartBlocks >= self::CART_RETRY_MAX) {
            throw new ChromeRefusal('Tiện ích đã chặn bài này '.self::CART_RETRY_MAX.' lần vì giỏ hàng TikTok Shop — app dừng gửi lại, video về kho.');
        }

        // Lỗi tham số không tính vào số lần thử (lỗi của app), nhưng có trần để không gửi lại vô hạn.
        $paramRejects = ChromeJob::query()->where('post_id', $post->id)->where('state', 'rejected')
            ->whereRaw("coalesce(result->>'status_code', '') = ?", [(string) ScheduledDispatcher::PARAM_REJECT_CODE])->count();

        if ($paramRejects >= self::PARAM_RETRY_MAX) {
            throw new ChromeRefusal('TikTok đã từ chối bài này '.self::PARAM_RETRY_MAX.' lần vì "Invalid parameters" — app dừng gửi lại; báo để kiểm tra kênh này.');
        }

        $meta = $post->meta ?? [];
        $visibility = match ((string) data_get($meta, 'privacy_level')) {
            'PUBLIC_TO_EVERYONE' => 0,
            'SELF_ONLY' => 1,
            'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR' => throw new ChromeRefusal('Chế độ hiển thị này chưa hỗ trợ khi đăng qua Chrome (chỉ công khai hoặc riêng tư) — chưa đăng.'),
            default => throw new ChromeRefusal('Chưa chọn chế độ hiển thị cho bài TikTok — chưa đăng.'),
        };

        $now = CarbonImmutable::now();
        $scheduleTime = null;

        if ($mode === 'scheduled') {
            if ($post->scheduled_at === null) {
                throw new ChromeRefusal('Bài chưa có giờ hẹn — chưa đăng.');
            }

            if ($visibility === 1) {
                throw new ChromeRefusal('TikTok không cho hẹn giờ bài ở chế độ riêng tư — chưa đăng; hãy chọn công khai hoặc đăng ngay.');
            }

            $when = CarbonImmutable::instance($post->scheduled_at)->utc();

            if ($when->greaterThan($now->addSeconds(self::SCHEDULE_MAX_AHEAD))) {
                throw new ChromeRefusal('TikTok chỉ cho hẹn giờ trong vòng 10 ngày tới (tối đa 9 ngày rưỡi) — chưa đăng.');
            }

            $deliverBy = $when->subSeconds(self::SCHEDULE_LEAD);

            if ($deliverBy->lessThanOrEqualTo($now)) {
                throw new ChromeRefusal('Giờ hẹn quá gần: TikTok cần hẹn trước ít nhất 15 phút và Chrome cần thời gian tải video — chưa đăng.');
            }

            $scheduleTime = $when->format('Y-m-d\TH:i:s\Z');
        } else {
            $deliverBy = $now->addSeconds(self::nowClaimWithin());
        }

        try {
            $disk = Storage::disk();
            $size = $disk->exists($item->path) ? (int) $disk->size($item->path) : 0;
        } catch (\Throwable) {
            $size = 0;
        }

        if ($size <= 0) {
            throw new ChromeRefusal('Không tìm thấy file video hoặc file rỗng — chưa đăng.');
        }

        $cover = config('fork.chrome.cover_enabled', true) ? app(CoverStore::class)->forPost($post) : null;

        $caption = app(ContentSanitizer::class)->forPost($post) ?? '';
        $noDuet = self::noDuetStitch((string) $account->id, $mode);

        if (trim($caption) === '' && data_get($post->meta, 'fork_caption_optional') !== true) {
            throw new ChromeRefusal('Bài không có nội dung (caption) — tiện ích Chrome từ chối caption rỗng; chưa đăng.');
        }

        if (mb_strlen($caption) > self::MAX_CAPTION_LENGTH) {
            throw new ChromeRefusal('Caption dài quá '.self::MAX_CAPTION_LENGTH.' ký tự — chưa đăng.');
        }

        try {
            return DB::transaction(function () use ($post, $account, $chrome, $mode, $item, $name, $mime, $size, $caption, $visibility, $meta, $scheduleTime, $deliverBy, $cover, $noDuet): ChromeJob {
                $attempt = (int) ChromeJob::query()->where('post_id', $post->id)->max('attempt') + 1;

                return ChromeJob::create([
                    'id' => 'ej_'.bin2hex(random_bytes(12)),
                    'post_id' => $post->id,
                    'social_account_id' => $account->id,
                    'attempt' => $attempt,
                    'mode' => $mode,
                    'expect_user_id' => $chrome->tiktok_user_id,
                    'media_path' => $item->path,
                    'video_name' => $name,
                    'video_size' => $size,
                    'video_mime' => $mime,
                    'caption' => $caption,
                    'options' => [
                        'visibility_type' => $visibility,
                        'allow_comment' => (int) (bool) data_get($meta, 'allow_comments', false),
                        'allow_duet' => $noDuet ? null : (int) (bool) data_get($meta, 'allow_duet', false),
                        'allow_stitch' => $noDuet ? null : (int) (bool) data_get($meta, 'allow_stitch', false),
                        'ai_label' => (int) (bool) data_get($meta, 'is_aigc', false),
                        'schedule_time' => $scheduleTime,
                        ...($cover !== null ? ['cover' => $cover] : []),
                    ],
                    'state' => 'queued',
                    'nonce' => bin2hex(random_bytes(16)),
                    'deliver_by' => $deliverBy,
                ])->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ChromeRefusal('Tài khoản này đang có một bài khác chờ Chrome đăng — chưa đăng bài này.', busy: true);
        }
    }

    public function latestForPost(Post $post): ?ChromeJob
    {
        return ChromeJob::query()->where('post_id', $post->id)->orderByDesc('attempt')->first();
    }

    public static function isQuotaRejection(?ChromeJob $j): bool
    {
        return $j !== null && $j->state === 'rejected'
            && (int) data_get(is_array($j->result) ? $j->result : [], 'status_code') === self::SCHEDULE_QUOTA_CODE;
    }

    /**
     * TikTok từ chối mã 5 "Invalid parameters": lỗi do gói app gửi (vd Duet/Stitch ở kênh không có), bài CHẮC CHẮN chưa lên.
     * Bài vẫn đổi giờ / sửa / bỏ lịch / gửi lại được như bài đầy lịch hẹn.
     */
    public static function isParamRejection(?ChromeJob $j): bool
    {
        return $j !== null && $j->state === 'rejected'
            && (int) data_get(is_array($j->result) ? $j->result : [], 'status_code') === ScheduledDispatcher::PARAM_REJECT_CODE;
    }

    /** Bị từ chối nhưng chắc chắn chưa lên và không phải lỗi của video: đầy lịch hẹn hoặc lỗi tham số. */
    public static function isRetryableRejection(?ChromeJob $j): bool
    {
        return self::isQuotaRejection($j) || self::isParamRejection($j);
    }

    /** Chrome dừng vì giỏ hàng trước khi tải gì lên (chưa gửi): sửa giỏ xong được thử lại, không tính vào số lần thử. */
    public static function isCartBlock(?ChromeJob $j): bool
    {
        $r = $j !== null && is_array($j->result) ? $j->result : [];

        return $j !== null && $j->state === 'failed' && ($r['not_sent'] ?? false) === true
            && in_array($r['reason'] ?? null, [...CartRules::FAIL_REASONS, CartRules::RETRY_REASON], true);
    }

    /** Số bài hẹn giờ tối đa mỗi kênh được để chờ trên TikTok (TikTok cho 50). */
    public static function scheduleCap(): int
    {
        return max(1, (int) config('fork.auto.tiktok_schedule_cap', 50));
    }

    /** Số bài của kênh đang nằm chờ trên TikTok: job hẹn giờ đã lên (hoặc đang/không rõ) mà chưa tới giờ đăng. */
    public function pendingOnTikTok(string $accountId, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        return (int) ChromeJob::query()
            ->join('posts', 'posts.id', '=', 'fork_chrome_jobs.post_id')
            ->where('fork_chrome_jobs.social_account_id', $accountId)
            ->where('fork_chrome_jobs.mode', 'scheduled')
            ->whereIn('fork_chrome_jobs.state', ['posted', 'authorized', 'uncertain'])
            ->where('posts.scheduled_at', '>', $now)
            ->distinct()
            ->count('fork_chrome_jobs.post_id');
    }

    /** Giới hạn đang áp cho kênh: cấu hình, hạ xuống mức TikTok vừa báo đầy (nhớ 1 ngày). */
    public function scheduleLimitFor(string $accountId): int
    {
        $full = Cache::get(self::QUOTA_FULL_KEY.$accountId);

        return $full === null ? self::scheduleCap() : min(self::scheduleCap(), max(0, (int) $full));
    }

    /** Còn được hẹn thêm bao nhiêu bài lên TikTok cho kênh này. */
    public function scheduleRoom(string $accountId, ?CarbonImmutable $now = null): int
    {
        return max(0, $this->scheduleLimitFor($accountId) - $this->pendingOnTikTok($accountId, $now));
    }

    public function openJobFor(SocialAccount $a): ?ChromeJob
    {
        return ChromeJob::query()
            ->where('social_account_id', $a->id)
            ->whereIn('state', ChromeJob::OPEN)
            ->first();
    }

    /** @return array<string, mixed> */
    /**
     * Kênh không có Duet/Stitch? Có kênh TikTok đã thay bằng "Reuse of content": Studio gửi allow_duet/allow_stitch = null,
     * gửi 0 bị từ chối "Invalid parameters" (status_code 5). Học từ bài gần nhất của kênh: đăng được thì giữ kiểu đó,
     * bị từ chối mã 5 thì đổi sang kiểu kia.
     */
    public static function noDuetStitch(string $socialAccountId, string $mode = 'scheduled'): bool
    {
        // Học riêng theo kiểu đăng: kênh công chúa đăng ngay với 0 vẫn được, chỉ hẹn giờ mới bị mã 5.
        $last = ChromeJob::query()
            ->where('social_account_id', $socialAccountId)
            ->where('mode', $mode)
            ->whereIn('state', ['posted', 'rejected'])
            ->orderByRaw('result_at desc nulls last')->latest('updated_at')
            ->first(['options', 'state', 'result']);

        if ($last === null) {
            return false;
        }

        $wasNull = is_array($last->options) && array_key_exists('allow_duet', $last->options) && $last->options['allow_duet'] === null;
        $flip = $last->state === 'rejected' && (int) data_get($last->result, 'status_code', -1) === 5;

        return $flip ? ! $wasNull : $wasNull;
    }

    public function jobPayload(ChromeJob $j, ChromeClient $c): array
    {
        $opts = $j->options ?? [];
        $when = $opts['schedule_time'] ?? null;

        return [
            'id' => $j->id,
            'nonce' => $j->nonce,
            'claim_token' => $j->claim_token,
            'mode' => 'post',
            'attempt' => $j->attempt,
            'caption' => (string) $j->caption,
            'visibility' => ($opts['visibility_type'] ?? 0) === 1 ? 'private' : 'public',
            'visibility_type' => $opts['visibility_type'] ?? 0,
            'schedule_time' => $when,
            'schedule_unix' => $when ? CarbonImmutable::parse($when)->getTimestamp() : null,
            'options' => [
                'allow_comment' => $opts['allow_comment'] ?? 0,
                // null = kênh không có Duet/Stitch (Studio chỉ hiện "Reuse of content"): gửi null như Studio.
                'allow_duet' => array_key_exists('allow_duet', $opts) ? $opts['allow_duet'] : 0,
                'allow_stitch' => array_key_exists('allow_stitch', $opts) ? $opts['allow_stitch'] : 0,
                'ai_label' => $opts['ai_label'] ?? 0,
                // Ảnh bìa riêng của sản phẩm (tuỳ chọn). Tiện ích tải qua GET /api/ext/cover?id=<job>; lỗi bìa không làm hỏng bài.
                ...(is_array($opts['cover'] ?? null) ? ['cover' => [
                    'url' => '/api/ext/cover?id='.$j->id,
                    'name' => (string) ($opts['cover']['name'] ?? 'cover.jpg'),
                    'mime' => (string) ($opts['cover']['mime'] ?? 'image/jpeg'),
                    'size' => (int) ($opts['cover']['size'] ?? 0),
                    'sha256' => (string) ($opts['cover']['sha256'] ?? ''),
                    // Kích thước ảnh bìa đã chuẩn hoá, 3:4 hoặc 9:16 (đi vào cover_info.cover_width/cover_height của body đăng).
                    'width' => (int) ($opts['cover']['width'] ?? 0),
                    'height' => (int) ($opts['cover']['height'] ?? 0),
                ]] : []),
            ],
            'expect_account' => $c->tiktok_username,
            'expect_user_id' => $j->expect_user_id,
            'video' => ['name' => $j->video_name, 'size' => $j->video_size, 'type' => $j->video_mime ?: 'video/mp4'],
            // K4: sản phẩm giỏ hàng (tuỳ chọn, null nếu bài không gắn sản phẩm). Hợp đồng: AutoPost/KE-HOACH.md.
            'product' => app(ShopSync::class)->payloadFor($j),
            'limits' => [
                'claim_within_s' => 120,
                'heartbeat_every_s' => 60,
                'stale_after_s' => self::STALE_AFTER,
                'upload_within_s' => self::UPLOAD_WITHIN,
                'result_within_s' => self::RESULT_WITHIN,
                'schedule_min_ahead_s' => self::SCHEDULE_MIN_AHEAD,
                'schedule_max_shift_s' => self::SCHEDULE_MAX_SHIFT,
            ],
        ];
    }

    public function outcome(ChromeJob $j): ChromeOutcome
    {
        $r = is_array($j->result) ? $j->result : [];
        $reason = mb_substr((string) ($r['reason'] ?? ''), 0, 200);
        $detail = mb_substr((string) ($r['detail'] ?? ''), 0, 300);

        switch ($j->state) {
            case 'posted':
                $scheduledOpt = $j->options['schedule_time'] ?? null;
                $when = $scheduledOpt ? ($this->parseWhen($r['schedule_time'] ?? null) ?? $this->parseWhen($scheduledOpt)) : null;
                $item = $r['item_id'] ?? null;

                return new ChromeOutcome(
                    ok: true,
                    uncertain: false,
                    message: $when ? 'Đã hẹn giờ đăng trên TikTok' : 'Đã đăng lên TikTok',
                    videoId: ($item !== null && $item !== '') ? (string) $item : null,
                    scheduledFor: $when,
                );
            case 'rejected':
                $code = $r['status_code'] ?? null;
                $msg = mb_substr((string) ($r['status_msg'] ?? ''), 0, 200);

                if (self::isQuotaRejection($j)) {
                    return new ChromeOutcome(false, false, self::QUOTA_HELD_TEXT);
                }

                return new ChromeOutcome(false, false, $code !== null
                    ? 'TikTok từ chối bài đăng (status_code '.$code.($msg !== '' ? ': '.$msg : '').')'
                    : 'TikTok từ chối bài đăng ('.($reason !== '' ? $reason : 'http '.($r['http'] ?? '?')).')');
            case 'uncertain':
                return new ChromeOutcome(false, true, $j->result === null
                    ? self::NO_RESULT_TEXT
                    : 'Không rõ đã đăng hay chưa (Chrome: '.($reason !== '' ? $reason : 'uncertain').') — kiểm tra TikTok trước khi thử lại');
            case 'revoked':
                return new ChromeOutcome(false, false, $j->note ?: self::CANCEL_TEXT);
            case 'failed':
                return new ChromeOutcome(false, false, FailureReasons::forJob($j, Post::query()->whereKey($j->post_id)->first()?->meta['fork_shop_product_name'] ?? null)['title'].' — chưa đăng gì');
            default:
                return new ChromeOutcome(false, false, 'Đang chờ Chrome đăng bài…');
        }
    }

    // ---------------------------------------------------------------- Job: chuyển trạng thái

    public function claimNext(ChromeClient $c): ?ChromeJob
    {
        if ($c->revoked_at !== null || blank($c->tiktok_user_id) || $this->inConflict($c)) {
            return null;
        }

        $accountIds = ChromeAccount::query()
            ->where('enabled', true)
            ->where('tiktok_user_id', $c->tiktok_user_id)
            ->pluck('social_account_id');

        if ($accountIds->isEmpty()) {
            return null;
        }

        $now = CarbonImmutable::now();

        $job = ChromeJob::query()
            ->whereIn('social_account_id', $accountIds)
            ->where('state', 'queued')
            ->where('expect_user_id', $c->tiktok_user_id)
            ->where(fn ($q) => $q->whereNull('deliver_by')->orWhere('deliver_by', '>', $now))
            ->orderBy('created_at')
            ->first();

        if ($job === null) {
            return null;
        }

        $won = ChromeJob::query()->where('id', $job->id)->where('state', 'queued')->update([
            'state' => 'claimed',
            'claim_client_id' => $c->id,
            'claim_token' => bin2hex(random_bytes(16)),
            'claimed_at' => $now,
            'heartbeat_at' => $now,
            'updated_at' => $now,
        ]);

        if ($won !== 1) {
            return null;
        }

        $this->logTransition($job->id, 'queued', 'claimed');

        return $job->refresh();
    }

    /** Hoàn tác một lần nhận mà phản hồi không giao được. */
    public function releaseClaim(ChromeJob $j): bool
    {
        $won = ChromeJob::query()
            ->where('id', $j->id)->where('state', 'claimed')->where('claim_token', $j->claim_token)
            ->update([
                'state' => 'queued',
                'claim_client_id' => null,
                'claim_token' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'updated_at' => CarbonImmutable::now(),
            ]);

        if ($won === 1) {
            $this->logTransition($j->id, 'claimed', 'queued');
        }

        return $won === 1;
    }

    public function heartbeat(ChromeJob $j, bool $ready = false): string
    {
        $now = CarbonImmutable::now();

        // Rào bằng claim_token và nonce: client cũ (token đã xoay) không đẩy được job của client mới.
        $owned = fn () => ChromeJob::query()->where('id', $j->id)
            ->where('claim_token', $j->claim_token)->where('nonce', $j->nonce);

        $owned()->whereIn('state', ChromeJob::RUNNING)
            ->update(['heartbeat_at' => $now, 'updated_at' => $now]);

        $new = $ready ? 'ready' : 'uploading';
        $moved = $owned()
            ->whereIn('state', $ready ? ['claimed', 'uploading'] : ['claimed'])
            ->update(['state' => $new]);

        if ($moved === 1) {
            $this->logTransition($j->id, (string) $j->state, $new);
        }

        return (string) ChromeJob::query()->where('id', $j->id)->value('state');
    }

    public function stateRefusal(ChromeJob $j): ?string
    {
        $j->refresh();

        if ($j->state === 'authorized') {
            return 'already-authorized';
        }

        if ($j->state === 'revoked') {
            return 'revoked';
        }

        if (in_array($j->state, ChromeJob::TERMINAL, true)) {
            return 'terminal';
        }

        if ((int) ChromeJob::query()->where('post_id', $j->post_id)->max('attempt') !== $j->attempt) {
            return 'superseded';
        }

        if ($j->state !== 'ready') {
            return 'not-ready';
        }

        return null;
    }

    /** @param array<string, mixed> $body */
    public function authorizeRefusal(ChromeJob $j, ChromeClient $c, array $body, int $protocol): ?string
    {
        if (! $this->protocolOk($protocol)) {
            return 'need-reload';
        }

        if (($refusal = $this->stateRefusal($j)) !== null) {
            return $refusal;
        }

        $sha = $body['body_sha256'] ?? null;
        $cid = $body['creation_id'] ?? null;

        if (! (is_string($sha) && preg_match('/^[0-9a-f]{64}$/', $sha) === 1) || ! (is_string($cid) && $cid !== '')) {
            return 'bad-binding';
        }

        $identity = is_array($body['identity'] ?? null) ? $body['identity'] : [];

        if ((string) ($identity['user_id'] ?? '') !== $j->expect_user_id || $c->tiktok_user_id !== $j->expect_user_id) {
            return 'identity-mismatch';
        }

        if ($this->inConflict($c)) {
            return 'identity-conflict';
        }

        $opts = $j->options ?? [];

        if (($body['visibility_type'] ?? null) !== ($opts['visibility_type'] ?? null)) {
            return 'visibility-mismatch';
        }

        $sent = $body['schedule_time'] ?? null;
        $wanted = $opts['schedule_time'] ?? null;

        if ($wanted === null) {
            if ($sent !== null) {
                return 'schedule-mismatch';
            }
        } else {
            $target = CarbonImmutable::parse($wanted)->getTimestamp();

            if (! is_int($sent)) {
                return 'schedule-mismatch';
            }

            $earliest = CarbonImmutable::now()->getTimestamp() + self::SCHEDULE_MIN_AHEAD - 60;

            if (! ($sent >= $target && $sent <= $target + self::SCHEDULE_MAX_SHIFT) || $sent < $earliest) {
                return 'schedule-mismatch';
            }
        }

        return null;
    }

    /** Một UPDATE có điều kiện duy nhất cấp quyền đăng. */
    public function authorize(ChromeJob $j, string $sha, string $creationId): bool
    {
        $now = CarbonImmutable::now();

        $won = ChromeJob::query()
            ->where('id', $j->id)
            ->where('state', 'ready')
            ->where('claim_token', $j->claim_token)
            ->where('nonce', $j->nonce)
            ->whereRaw('attempt = (select max(x.attempt) from fork_chrome_jobs x where x.post_id = fork_chrome_jobs.post_id)')
            ->update([
                'state' => 'authorized',
                'authorized_at' => $now,
                'auth_sha' => $sha,
                'auth_creation_id' => $creationId,
                'updated_at' => $now,
            ]);

        if ($won === 1) {
            $this->logTransition($j->id, 'ready', 'authorized');
        }

        return $won === 1;
    }

    /**
     * Lưu kết quả đầu tiên. Kết quả sau chỉ tăng bộ đếm. Báo "đã đăng" khi chưa được cấp quyền
     * thì KHÔNG BAO GIỜ thành posted mà thành uncertain.
     *
     * @param  array<string, mixed>  $body
     * @return array{duplicate: bool, state: string}
     */
    public function ingestResult(string $jobId, array $body): array
    {
        $outcome = (string) ($body['outcome'] ?? '');
        $notSent = ($body['not_sent'] ?? null) === true || ($body['notSent'] ?? null) === true;

        $keep = [];
        foreach (['outcome', 'definite', 'reason', 'detail', 'http', 'status_code', 'status_msg', 'item_id', 'creation_id', 'video_id', 'schedule_time', 'elapsed_ms', 'authorized', 'cover_status', 'cover_warning'] as $key) {
            if (array_key_exists($key, $body) && (is_scalar($body[$key]) || $body[$key] === null)) {
                $keep[$key] = $body[$key];
            }
        }
        $keep['not_sent'] = $notSent;

        for ($try = 0; $try < 3; $try++) {
            $job = ChromeJob::query()->find($jobId) ?? throw (new ModelNotFoundException)->setModel(ChromeJob::class, [$jobId]);

            if ($job->result !== null) {
                ChromeJob::query()->where('id', $jobId)->increment('duplicate_results');
                Log::info('chrome: kết quả trùng bị bỏ qua', ['job' => $jobId, 'outcome' => $outcome]);

                return ['duplicate' => true, 'state' => (string) $job->state];
            }

            $old = (string) $job->state;

            if (in_array($old, ['authorized', 'uncertain'], true)) {
                $new = match ($outcome) {
                    'posted' => 'posted',
                    'rejected' => 'rejected',
                    'uncertain' => 'uncertain',
                    'failed' => $notSent ? 'failed' : 'uncertain',
                    default => 'uncertain',
                };
            } elseif (in_array($old, ChromeJob::PRE_AUTH, true)) {
                if (in_array($outcome, ['posted', 'uncertain'], true)) {
                    // Cổng bị vượt: có thể đã đăng thật. Không bao giờ coi là posted, cũng không đăng lại.
                    $new = 'uncertain';
                    Log::error('chrome: job báo kết quả khi chưa được cấp quyền', ['job' => $jobId, 'outcome' => $outcome, 'state' => $old]);
                } else {
                    $new = 'failed';
                }
            } else {
                $new = $old;

                if ($old === 'revoked' && in_array($outcome, ['posted', 'uncertain'], true)) {
                    $new = 'uncertain';
                    Log::error('chrome: job đã thu hồi nhưng Chrome báo đã đăng', ['job' => $jobId, 'outcome' => $outcome]);
                }
            }

            $set = ['state' => $new, 'result' => json_encode($keep, JSON_UNESCAPED_UNICODE), 'result_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()];

            if ($new === 'uncertain' && ! in_array($old, ['authorized', 'uncertain'], true)) {
                $set['note'] = self::ANOMALY_TEXT;
            }

            $won = ChromeJob::query()->where('id', $jobId)->where('state', $old)->whereNull('result')->update($set);

            if ($won !== 1) {
                continue;
            }

            if ($new !== $old) {
                $this->logTransition($jobId, $old, $new);
            }

            if ($new === 'posted') {
                $this->refreshShopAfterPost((string) $job->social_account_id);
            }

            if ($new === 'posted' && $job->mode === 'scheduled') {
                $this->archiveSent($job->post_id);
                $this->dispatchNext((string) $job->social_account_id);
            }

            if ($new === 'rejected' && (int) ($keep['status_code'] ?? 0) === self::SCHEDULE_QUOTA_CODE) {
                // TikTok đầy lịch hẹn: nhớ mức hiện có để không gửi thêm (tránh tải lên rồi bị từ chối lặp lại) cho tới khi bớt bài.
                $pending = $this->pendingOnTikTok((string) $job->social_account_id);
                Cache::put(self::QUOTA_FULL_KEY.$job->social_account_id, $pending, 86400);
                Log::warning('chrome: TikTok báo đã đủ số bài hẹn giờ — giữ bài trong app', ['job' => $jobId, 'account' => $job->social_account_id, 'pending' => $pending]);
            }

            return ['duplicate' => false, 'state' => $new];
        }

        throw new \RuntimeException("Không lưu được kết quả của job {$jobId} sau nhiều lần thử.");
    }

    /** Bài vừa đăng / hẹn xong, Chrome đang chạy: nếu sản phẩm shop đã cũ thì xếp một lần lấy lại (việc riêng, sau job). */
    private function refreshShopAfterPost(string $accountId): void
    {
        try {
            app(ShopSync::class)->requestIfStale($accountId, ShopSync::STALE_HOURS);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Job hẹn giờ vừa xong (TikTok đã nhận video): dời file video của bài vào thư mục "Đã đăng". Lỗi ở đây không được làm hỏng việc lưu kết quả. */
    private function archiveSent(mixed $postId): void
    {
        if ($postId === null) {
            return;
        }

        try {
            AutoVideo::query()->where('post_id', $postId)->get()->each(fn (AutoVideo $v) => app(SentArchive::class)->archive($v));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Job hẹn giờ vừa xong: giao ngay bài hẹn kế tiếp của tài khoản (không đợi cron mỗi phút). Lỗi ở đây không được làm hỏng việc lưu kết quả. */
    private function dispatchNext(string $accountId): void
    {
        try {
            $account = SocialAccount::query()->find($accountId);

            if ($account !== null) {
                app(ScheduledDispatcher::class)->dispatchForAccount($account);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Chỉ thắng khi job còn trước bước cấp quyền. */
    public function revoke(string $jobId, string $note): bool
    {
        $won = ChromeJob::query()->where('id', $jobId)->whereIn('state', ChromeJob::PRE_AUTH)
            ->update(['state' => 'revoked', 'note' => $note, 'updated_at' => CarbonImmutable::now()]);

        if ($won === 1) {
            Log::info('chrome-transition', ['job' => $jobId, 'to' => 'revoked', 'note' => $note]);
        }

        return $won === 1;
    }

    /** @return array{state: string, cancel_recorded: bool} */
    public function requestCancel(ChromeJob $j, ?string $reason): array
    {
        $reason = trim((string) $reason);
        $note = str_starts_with($reason, self::CANCEL_TEXT)
            ? $reason
            : self::CANCEL_TEXT.($reason !== '' ? ' ('.mb_substr($reason, 0, 120).')' : '');

        if ($this->revoke($j->id, $note)) {
            return ['state' => 'revoked', 'cancel_recorded' => false];
        }

        $j->refresh();

        if ($j->state === 'authorized' && ! $j->cancel_requested) {
            // Chỉ ghi lại: quyền đã cấp thì không thu hồi được.
            ChromeJob::query()->where('id', $j->id)->where('state', 'authorized')->update(['cancel_requested' => true]);
            $j->refresh();
        }

        return ['state' => (string) $j->state, 'cancel_recorded' => $j->state === 'authorized'];
    }

    /** Xử lý các hạn chót. Idempotent, an toàn khi chạy đồng thời. */
    public function reconcile(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();

        // Job nhận không kịp.
        foreach (['scheduled' => self::MISSED_SCHEDULED_TEXT, 'now' => self::MISSED_NOW_TEXT] as $mode => $text) {
            ChromeJob::query()->where('state', 'queued')->where('mode', $mode)->where('deliver_by', '<', $now)
                ->update(['state' => 'revoked', 'note' => $text, 'updated_at' => $now]);
        }

        // Claim mồ côi: đã nhận mà 60 giây chưa có progress. Chưa tới authorize nên an toàn;
        // xoay claim_token và nonce để client cũ gọi lại sẽ bị 403.
        ChromeJob::query()->where('state', 'claimed')
            ->where('claimed_at', '<', $now->subSeconds(self::ORPHAN_CLAIM_AFTER))
            ->where('deliver_by', '>', $now)
            ->get(['id', 'claim_token'])
            ->each(function (ChromeJob $o) use ($now): void {
                $won = ChromeJob::query()->where('id', $o->id)->where('state', 'claimed')->where('claim_token', $o->claim_token)
                    ->update([
                        'state' => 'queued',
                        'claim_client_id' => null,
                        'claim_token' => null,
                        'nonce' => bin2hex(random_bytes(16)),
                        'claimed_at' => null,
                        'heartbeat_at' => null,
                        'updated_at' => $now,
                    ]);

                if ($won === 1) {
                    $this->logTransition($o->id, 'claimed', 'queued');
                }
            });

        // Đang chạy mà quá lâu hoặc mất tín hiệu.
        ChromeJob::query()->whereIn('state', ChromeJob::RUNNING)
            ->where('claimed_at', '<', $now->subSeconds(self::UPLOAD_WITHIN))
            ->update(['state' => 'revoked', 'note' => self::TOO_LONG_TEXT, 'updated_at' => $now]);

        ChromeJob::query()->whereIn('state', ChromeJob::RUNNING)
            ->whereRaw('coalesce(heartbeat_at, claimed_at, created_at) < ?', [$now->subSeconds(self::STALE_AFTER)->toDateTimeString()])
            ->update(['state' => 'revoked', 'note' => self::STALLED_TEXT, 'updated_at' => $now]);

        // Đã cấp quyền mà không có kết quả: có thể đã đăng, không bao giờ đăng lại.
        $uncertain = ChromeJob::query()->where('state', 'authorized')->whereNull('result')
            ->where('authorized_at', '<', $now->subSeconds(self::RESULT_WITHIN))
            ->update(['state' => 'uncertain', 'note' => self::NO_RESULT_TEXT, 'updated_at' => $now]);

        if ($uncertain > 0) {
            Log::warning('chrome: job đã cấp quyền nhưng không có kết quả, chuyển uncertain', ['count' => $uncertain]);
        }
    }

    // ---------------------------------------------------------------- Mở Chrome (trợ lý Windows)

    /** @return list<array{client_id: int, profile_dir: string, browser: string, job_id: string}> */
    public function launchRequests(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $requests = [];
        $usedClients = [];

        $jobs = ChromeJob::query()
            ->where('state', 'queued')
            ->where(fn ($q) => $q->whereNull('deliver_by')->orWhere('deliver_by', '>', $now))
            ->where(fn ($q) => $q->whereNull('launched_at')->orWhere('launched_at', '<', $now->subSeconds(self::LAUNCH_EVERY)))
            ->orderBy('created_at')
            ->get();

        foreach ($jobs as $job) {
            if ((int) Cache::get($this->launchCountKey($job->id), 0) >= self::LAUNCH_MAX_PER_JOB) {
                continue;
            }

            $clients = ChromeClient::query()
                ->where('tiktok_user_id', $job->expect_user_id)
                ->whereNull('revoked_at')
                ->get();

            if ($clients->contains(fn (ChromeClient $c): bool => $this->isOnline($c))) {
                continue;
            }

            $known = $clients->filter(fn (ChromeClient $c): bool => filled($c->chrome_profile_dir))
                ->sortByDesc(fn (ChromeClient $c) => $c->last_seen_at?->getTimestamp() ?? 0)
                ->first();

            if ($known === null || isset($usedClients[$known->id])) {
                continue;
            }

            if ($known->last_launch_at !== null && $known->last_launch_at->greaterThan($now->subSeconds(self::LAUNCH_EVERY))) {
                continue;
            }

            $usedClients[$known->id] = true;
            $requests[] = ['client_id' => (int) $known->id, 'profile_dir' => (string) $known->chrome_profile_dir, 'browser' => $known->chrome_browser ?: 'chrome', 'job_id' => $job->id];
        }

        return $requests;
    }

    public function markLaunched(int $clientId, string $jobId): void
    {
        $now = CarbonImmutable::now();

        ChromeClient::query()->where('id', $clientId)->update(['last_launch_at' => $now]);
        ChromeJob::query()->where('id', $jobId)->where('state', 'queued')->update(['launched_at' => $now]);

        $key = $this->launchCountKey($jobId);
        Cache::put($key, (int) Cache::get($key, 0) + 1, 86400);
    }

    // ---------------------------------------------------------------- Nội bộ

    /** @return Collection<int, ChromeClient> */
    private function onlineClientsFor(?string $userId): Collection
    {
        if (blank($userId)) {
            return collect();
        }

        return ChromeClient::query()
            ->where('tiktok_user_id', $userId)
            ->whereNull('revoked_at')
            ->get()
            ->filter(fn (ChromeClient $c): bool => $this->isOnline($c))
            ->values();
    }

    private function launchCountKey(string $jobId): string
    {
        return 'fork:chrome:launches:'.$jobId;
    }

    private function logTransition(string $jobId, string $old, string $new): void
    {
        Log::info('chrome-transition', ['job' => $jobId, 'from' => $old, 'to' => $new]);
    }

    private function parseWhen(mixed $raw): ?CarbonImmutable
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            return is_int($raw) || (is_string($raw) && ctype_digit($raw))
                ? CarbonImmutable::createFromTimestampUTC((int) $raw)
                : CarbonImmutable::parse((string) $raw)->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
