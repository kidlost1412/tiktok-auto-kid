<?php

declare(strict_types=1);

namespace App\Fork\Chrome;

use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status as AccountStatus;
use App\Fork\AutoPost\Scheduling\FailedPosts;
use App\Fork\Chrome\Listeners\ChromePostWatcher;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Fork\Chrome\Models\ChromeJob;
use App\Fork\Chrome\Support\ChromeRefusal;
use App\Models\Post;
use App\Models\SocialAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Giao bài TikTok hẹn giờ cho Chrome NGAY khi bài tồn tại (không đợi tới sát giờ đăng), để TikTok tự giữ lịch
 * và giờ đăng không còn phụ thuộc máy tính có bật hay không.
 *
 * Mỗi tài khoản chỉ có một job mở tại một thời điểm; job nào xong (posted) thì việc giao bài kế tiếp
 * được gọi ngay (ChromeJobs::ingestResult), cron mỗi phút chỉ là lưới an toàn.
 * Bài có giờ đăng gần hơn SCHEDULE_LEAD + 2 phút thì không giao nữa (giữ hành vi cũ: Chrome không kịp).
 */
class ScheduledDispatcher
{
    /** Số bài xét tối đa mỗi tài khoản mỗi lượt (đã loại bài từng có job). */
    private const int CANDIDATES_PER_ACCOUNT = 50;

    public function __construct(private readonly ChromeJobs $chrome) {}

    /** Mọi tài khoản TikTok đã bật đăng qua Chrome. */
    public function dispatchAll(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $queued = 0;

        $accounts = SocialAccount::query()
            ->where('platform', Platform::TikTok)
            ->where('status', AccountStatus::Connected)
            ->whereIn('id', ChromeAccount::query()->where('enabled', true)->select('social_account_id'))
            ->get();

        foreach ($accounts as $account) {
            $queued += $this->dispatchForAccount($account, $now);
        }

        return $queued;
    }

    /** Mã TikTok "Invalid parameters" và cách dừng: đủ ngần này lần từ chối liền nhau thì nghỉ ngần này giây. */
    public const int PARAM_REJECT_CODE = 5;

    public const int PARAM_REJECT_STREAK = 3;

    public const int PARAM_REJECT_PAUSE = 6 * 3600;

    /** Các job mới nhất của kênh đều bị TikTok từ chối vì tham số (chưa có bài nào lên) và lần mới nhất chưa quá PARAM_REJECT_PAUSE. */
    public function rejectedRepeatedly(SocialAccount $account, CarbonImmutable $now): bool
    {
        $last = ChromeJob::query()->where('social_account_id', $account->id)->where('state', '!=', 'revoked')
            ->latest('updated_at')->limit(self::PARAM_REJECT_STREAK)->get();

        if ($last->count() < self::PARAM_REJECT_STREAK) {
            return false;
        }

        $shapes = [];

        foreach ($last as $job) {
            if ($job->state !== 'rejected' || (int) data_get(is_array($job->result) ? $job->result : [], 'status_code') !== self::PARAM_REJECT_CODE) {
                return false;
            }

            $shapes[(is_array($job->options) && array_key_exists('allow_duet', $job->options) && $job->options['allow_duet'] === null) ? 'null' : 'int'] = true;
        }

        // Chưa thử cả hai kiểu Duet/Stitch (xem ChromeJobs::noDuetStitch) thì chưa dừng: bài sau tự đổi kiểu.
        return count($shapes) === 2 && $last->first()->updated_at->gt($now->subSeconds(self::PARAM_REJECT_PAUSE));
    }

    /** @return int số job đã tạo (0 hoặc 1) */
    public function dispatchForAccount(SocialAccount $account, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        if ($this->chrome->openJobFor($account) !== null) {
            return 0;
        }

        // TikTok chỉ cho mỗi kênh để chờ một số bài hẹn giờ (50). Đủ rồi thì giữ bài trong app; bài sớm nhất lên trước khi có chỗ trống.
        if ($this->chrome->scheduleRoom((string) $account->id, $now) <= 0) {
            if (Cache::add("fork:chrome:schedule-full:{$account->id}", 1, 3600)) {
                Log::info('Kênh đã đủ số bài hẹn giờ trên TikTok — giữ bài trong app, chờ chỗ trống.', [
                    'account' => $account->id, 'limit' => $this->chrome->scheduleLimitFor((string) $account->id),
                ]);
            }

            return 0;
        }

        // Khung giờ đăng thẳng: bài đăng thẳng sắp tới giờ thì nhường kênh cho nó, chưa gửi bài hẹn nào lên TikTok.
        if (app(DirectWindow::class)->dueSoon((string) $account->id, $now)) {
            return 0;
        }

        // Bài chủ app đã bấm "Đăng lại" lúc kênh bận: giao trước, ngay khi kênh rảnh.
        if (app(FailedPosts::class)->dispatchWanted((string) $account->id)) {
            return 1;
        }

        // TikTok vừa từ chối liền mấy bài của kênh này vì "Invalid parameters": gửi tiếp chỉ tải video lên vô ích và dồn lỗi vào kênh.
        if ($this->rejectedRepeatedly($account, $now)) {
            if (Cache::add("fork:chrome:param-reject:{$account->id}", 1, 3600)) {
                Log::warning('TikTok từ chối liên tiếp (Invalid parameters) — tạm ngừng gửi bài mới cho kênh này.', ['account' => $account->id]);
            }

            return 0;
        }

        $from = $now->addSeconds(ChromeJobs::SCHEDULE_LEAD + 120);
        $to = $now->addSeconds(ChromeJobs::SCHEDULE_MAX_AHEAD);
        $window = DirectWindow::get();

        $posts = Post::query()
            ->with('socialAccount')
            ->scheduled()
            ->where('social_account_id', $account->id)
            ->where('platform', Platform::TikTok)
            ->whereBetween('scheduled_at', [$from, $to])
            // Bài đã có job (đã tải lên, đang lỗi...) không chiếm chỗ trong danh sách xét; riêng job bị thu hồi vì sửa bài
            // và job bị TikTok từ chối vì đầy lịch hẹn hoặc lỗi tham số (mã 5, tối đa PARAM_RETRY_MAX lần) thì xét lại.
            ->whereNotIn('id', ChromeJob::query()->where('state', '!=', 'revoked')
                ->where(fn ($q) => $q->where('state', '!=', 'rejected')->orWhereNull('result')
                    ->orWhereRaw("coalesce(result->>'status_code', '') not in (?, ?)", [(string) ChromeJobs::SCHEDULE_QUOTA_CODE, (string) self::PARAM_REJECT_CODE]))
                ->select('post_id'))
            ->whereNotIn('id', ChromeJob::query()->where('state', 'rejected')
                ->whereRaw("coalesce(result->>'status_code', '') = ?", [(string) self::PARAM_REJECT_CODE])
                ->groupBy('post_id')->havingRaw('count(*) >= ?', [ChromeJobs::PARAM_RETRY_MAX])->select('post_id'))
            ->orderBy('scheduled_at')
            ->limit(self::CANDIDATES_PER_ACCOUNT * ($window['enabled'] ? 4 : 1))
            ->get();

        foreach ($posts as $post) {
            // Trong khung giờ đăng thẳng: giữ bài trong app, tới giờ Chrome đăng ngay (không hẹn trước lên TikTok).
            if (DirectWindow::covers((string) $account->id, $post->scheduled_at, $window)) {
                continue;
            }

            if ($this->needsScheduledJob($post) && $this->queueScheduled($post)) {
                return 1;
            }
        }

        return 0;
    }

    private function needsScheduledJob(Post $post): bool
    {
        $latest = $this->chrome->latestForPost($post);

        return $latest === null
            || ChromeJobs::isRetryableRejection($latest)
            || ($latest->state === 'revoked' && ! $latest->cancel_requested && ChromePostWatcher::isEditNote($latest->note));
    }

    private function queueScheduled(Post $post): bool
    {
        try {
            $this->chrome->queueForPost($post, 'scheduled');

            return true;
        } catch (ChromeRefusal $refusal) {
            if ($refusal->busy) {
                return false;
            }

            if (Cache::add("fork:chrome:dispatch-refusal:{$post->id}", 1, 3600)) {
                Log::info('Bài hẹn giờ không giao được cho Chrome: '.$refusal->getMessage(), ['post_id' => $post->id]);
            }

            return false;
        }
    }
}
