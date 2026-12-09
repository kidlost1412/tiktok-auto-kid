<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Channels;

use App\Fork\AutoPost\Hub\HubReporter;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Scheduling\PostEdits;
use App\Fork\AutoPost\Scheduling\Reschedules;
use App\Fork\AutoPost\VideoLibrary;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Fork\Chrome\Models\ChromeJob;
use App\Models\Post;
use App\Models\SocialAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * "Xoá kênh khỏi app": kênh chỉ bị ẩn (social_accounts.archived_at) chứ không xoá hàng, nên các khoá ngoại cascade
 * (giỏ hàng, Chrome, AutoAccount...) và lịch sử video đã đăng đều còn nguyên cho trang "Kênh đã xoá".
 * Video đang giữ chỗ / mới xếp trong app (chưa lên TikTok) về kho; bài đã hẹn trên TikTok app không gỡ được từ đây.
 */
final class ChannelArchive
{
    public function __construct(
        private readonly Reschedules $reschedules,
        private readonly PostEdits $edits,
        private readonly VideoLibrary $library,
    ) {}

    /**
     * Video đang nằm trong tay kênh, chia: về kho được ngay (`release`) và còn lại trên TikTok / đang bận (`on_tiktok`).
     *
     * @return array{release: list<AutoVideo>, on_tiktok: list<AutoVideo>}
     */
    public function split(SocialAccount $account): array
    {
        $out = ['release' => [], 'on_tiktok' => []];

        $videos = AutoVideo::query()->where('social_account_id', $account->id)
            ->where(fn ($q) => $q->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED])->orWhere(fn ($h) => $h->heldOnTikTok()))
            ->get();

        foreach ($videos as $v) {
            if ($v->status === AutoVideo::POSTED) {
                $out['on_tiktok'][] = $v;
            } elseif ($v->post_id === null ? $v->status === AutoVideo::RESERVED : $this->reschedules->inspect($v)['kind'] === 'local') {
                $out['release'][] = $v;
            } else {
                $out['on_tiktok'][] = $v;
            }
        }

        return $out;
    }

    /** @return array{release: int, on_tiktok: int, posted: int} */
    public function summary(SocialAccount $account): array
    {
        $split = $this->split($account);

        return [
            'release' => count($split['release']),
            'on_tiktok' => count($split['on_tiktok']),
            'posted' => AutoVideo::query()->where('social_account_id', $account->id)->livePosted()->count(),
        ];
    }

    /** @return array{released: int, on_tiktok: int} */
    public function archive(SocialAccount $account): array
    {
        $id = (string) $account->id;

        // Bài đang đăng dở mà kênh biến mất thì lượt đăng hỏng giữa chừng (bài không còn thấy kênh): chờ xong rồi mới xoá.
        $busy = ChromeJob::query()->where('social_account_id', $id)->whereIn('state', ChromeJob::OPEN)->count();

        if ($busy > 0) {
            throw new RuntimeException("Chrome đang đăng dở {$busy} bài của kênh này, chờ vài phút cho xong rồi xoá lại.");
        }

        // Tắt trước để bộ xếp lịch và Chrome không lấy thêm việc cho kênh này giữa chừng.
        AutoAccount::query()->where('social_account_id', $id)->update(['enabled' => false, 'paused_reason' => 'Đã xoá kênh']);
        ChromeAccount::query()->where('social_account_id', $id)->update(['enabled' => false]);

        $split = $this->split($account);
        $released = 0;

        foreach ($split['release'] as $video) {
            try {
                $this->releaseOne($video);
                $released++;
            } catch (Throwable $e) {
                report($e);
                $split['on_tiktok'][] = $video;
            }
        }

        $account->forceFill(['archived_at' => now()])->save();
        Log::info('Xoá kênh khỏi app.', ['social_account_id' => $id, 'released' => $released, 'on_tiktok' => count($split['on_tiktok'])]);

        return ['released' => $released, 'on_tiktok' => count($split['on_tiktok'])];
    }

    private function releaseOne(AutoVideo $video): void
    {
        if ($video->post_id === null) {
            $this->library->release($video, 'Kênh đã xoá khỏi app');

            return;
        }

        DB::transaction(function () use ($video): void {
            $post = Post::query()->whereKey($video->post_id)->lockForUpdate()->first();
            $fresh = AutoVideo::query()->whereKey($video->id)->lockForUpdate()->first();

            if ($post === null || $fresh === null || ! in_array($fresh->status, [AutoVideo::RESERVED, AutoVideo::SCHEDULED], true)) {
                throw new RuntimeException('Bài đã đổi trạng thái.');
            }

            $this->edits->unscheduleNow($fresh, $post);
        });

        $video->refresh();
        // unscheduleNow giữ video lại cho anh sửa; kênh bị xoá thì video đi thẳng về kho để kênh khác nhận.
        $this->edits->release($video);

        if (! $video->isRieng()) {
            app(HubReporter::class)->released($video);
        }
    }

    /**
     * Xoá ảnh đại diện đã lưu và đánh dấu kênh cần ảnh (meta.avatar_wanted_at): tiện ích Chrome thấy ở /api/ext/tasks
     * (avatars_wanted), tự lấy ảnh công khai của đúng tên kênh rồi gửi /api/ext/avatar, dù Chrome đang đăng nhập tài khoản khác.
     */
    public function forgetAvatar(SocialAccount $account): void
    {
        $old = $account->getRawOriginal('avatar_url');
        $meta = (array) $account->meta;
        unset($meta['avatar_synced_at']);
        $meta['avatar_wanted_at'] = now()->toIso8601String();

        $account->forceFill(['avatar_url' => null, 'meta' => $meta])->save();

        if (is_string($old) && str_starts_with($old, 'avatars/tiktok-')) {
            try {
                Storage::disk('public')->delete($old);
            } catch (Throwable) {
            }
        }
    }
}
