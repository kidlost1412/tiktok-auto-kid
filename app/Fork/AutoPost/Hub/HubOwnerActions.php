<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Hub;

use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Paths;
use App\Fork\AutoPost\SentArchive;

/**
 * Việc chủ app tự làm với video Xưởng (hub) ở trang Kho Xưởng: "Đánh dấu đã đăng" (anh đăng tay ở chỗ khác),
 * bỏ dấu đó, và "Xoá hẳn luôn". Khác Kho riêng: KHÔNG dời file (file của hub ở yên chỗ, hub tự dọn theo thời hạn lưu giữ).
 * Mỗi hàm trả null = xong, ngược lại là lý do bỏ qua.
 */
final class HubOwnerActions
{
    public function __construct(private readonly HubReporter $reporter, private readonly HubFiles $files) {}

    public function markPosted(AutoVideo $v): ?string
    {
        if ($v->isRieng() || $v->trashed_at !== null) {
            return 'Không phải video trong Kho Xưởng';
        }

        if (! in_array($v->status, [AutoVideo::NEW, AutoVideo::FAILED], true)) {
            return match ($v->status) {
                AutoVideo::RESERVED, AutoVideo::SCHEDULED => 'Video đang xếp lịch đăng, bỏ xếp lịch trước đã',
                AutoVideo::POSTED => 'Video đã đăng rồi',
                default => 'Video không ở trạng thái chờ đăng',
            };
        }

        if (SentArchive::hasOpenJob($v)) {
            return 'Video đang được gửi lên TikTok';
        }

        $meta = (array) $v->meta;
        $meta['marked_posted'] = true;
        $meta['marked_posted_at'] = now()->toIso8601String();
        $v->forceFill(['status' => AutoVideo::POSTED, 'posted_at' => now(), 'skip_reason' => null, 'meta' => $meta])->save();
        // Hub chỉ nhận lời báo khi chạy chế độ API và video có hub_id (HubReporter tự kiểm); chưa gửi được thì xếp hàng gửi lại.
        $this->reporter->posted($v);

        return null;
    }

    public function unmarkPosted(AutoVideo $v): ?string
    {
        if ($v->isRieng() || $v->status !== AutoVideo::POSTED || ! data_get($v->meta, 'marked_posted')) {
            return 'Video này không phải video anh đánh dấu đã đăng';
        }

        $meta = (array) $v->meta;
        unset($meta['marked_posted'], $meta['marked_posted_at']);
        $v->forceFill(['status' => AutoVideo::NEW, 'posted_at' => null, 'meta' => $meta === [] ? null : $meta])->save();

        return null;
    }

    /** Video chưa xếp lịch (mới / lỗi / anh đã đánh dấu đã đăng) thì mới xoá hẳn luôn được. */
    public static function canDeleteNow(AutoVideo $v): bool
    {
        return $v->post_id === null
            && ($v->status === AutoVideo::NEW || $v->status === AutoVideo::FAILED || ($v->status === AutoVideo::POSTED && data_get($v->meta, 'marked_posted')));
    }

    /**
     * Xoá hẳn luôn, không qua thùng rác: xoá đúng file mp4 của video trong thư mục hub (và bản chép trong hub-cache),
     * không đụng file .json / ảnh bìa, rồi nhả video về hub. Dòng video giữ làm dấu "đã xoá hẳn" để hub liệt kê lại cũng không nạp lại.
     */
    public function deleteNow(AutoVideo $v): ?string
    {
        if ($v->isRieng() || $v->trashed_at !== null) {
            return 'Không phải video trong Kho Xưởng';
        }

        if (! self::canDeleteNow($v)) {
            return 'Video đã xếp lịch: xoá thường trước, không xoá hẳn luôn được';
        }

        if (SentArchive::hasOpenJob($v)) {
            return 'Video đang được gửi lên TikTok';
        }

        $path = (string) $v->path;
        $hub = Paths::root((string) config('fork.auto.hub_path'));
        $mine = $path !== '' && is_file($path);

        // Chỉ xoá file .mp4 nằm trong thư mục hub; nằm ở chỗ khác thì không đụng tới.
        if ($mine && (! str_ends_with(strtolower($path), '.mp4') || $hub === '' || ! Paths::isUnder((string) realpath($path), (string) realpath($hub)))) {
            return 'File video nằm ngoài thư mục hub, không xoá';
        }

        if ($mine && ! @unlink($path)) {
            return 'Chưa xoá được file video (file đang mở ở chương trình khác?)';
        }

        $cache = filled($v->hub_id) ? $this->files->cacheDir().'/'.$v->hub_id.'.mp4' : null;

        if ($cache !== null && is_file($cache)) {
            @unlink($cache);
        }

        $this->reporter->released($v);
        $meta = (array) $v->meta;
        $meta['removed_by_owner'] = now()->toIso8601String();
        unset($meta['hub_claimed_at']);
        $v->forceFill([
            'status' => AutoVideo::SKIPPED, 'skip_reason' => 'Anh đã xoá hẳn video này', 'trashed_at' => now(), 'purged_at' => now(),
            'files_deleted_at' => now(), 'social_account_id' => null, 'post_id' => null, 'scheduled_for' => null, 'meta' => $meta,
        ])->save();

        return null;
    }
}
