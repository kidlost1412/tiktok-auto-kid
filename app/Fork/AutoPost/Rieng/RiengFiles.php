<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng;

use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Paths;
use App\Fork\AutoPost\SentArchive;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Việc dời/xoá file của video Kho riêng theo ý anh (không phải do app đăng):
 *  - "Đánh dấu đã đăng": file vào <gốc>/Đã đăng/<đường dẫn con cũ> (như SentArchive), bỏ dấu thì dời lại;
 *  - Xoá video: file vào <gốc>/_thung-rac/<đường dẫn con> (quét bỏ qua thư mục `_`), khôi phục thì dời lại, xoá hẳn thì xoá file.
 * Mọi lần dời giữ khoá `fork-rieng:scan` để không giẫm lên lượt quét. Tên trùng thì thêm "-<id video>" vào tên file.
 */
final class RiengFiles
{
    public const TRASH_DIR = '_thung-rac';

    /** @return string|null null = đã đánh dấu; ngược lại là lý do bỏ qua */
    public function markPosted(AutoVideo $v): ?string
    {
        if (! $v->isRieng() || $v->trashed_at !== null) {
            return 'Không phải video trong Kho riêng';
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

        try {
            $this->locked(function () use ($v): void {
                $rel = $this->rel($v);

                if (! SentArchive::isArchivedRel($rel)) {
                    $this->relocate($v, SentArchive::DIR.'/'.$rel);
                }
            });
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $meta = (array) $v->meta;
        $meta['marked_posted'] = true;
        $meta['marked_posted_at'] = now()->toIso8601String();
        $meta['sent_done'] = now()->toIso8601String();
        $v->forceFill(['status' => AutoVideo::POSTED, 'posted_at' => now(), 'skip_reason' => null, 'meta' => $meta])->save();
        RiengQueueItem::forget((int) $v->id);

        if (($root = $this->root($v)) !== null) {
            app(SentArchive::class)->writeFingerprint($v, $root);
        }

        return null;
    }

    /** @return string|null null = đã bỏ dấu; ngược lại là lý do bỏ qua */
    public function unmarkPosted(AutoVideo $v): ?string
    {
        if (! $v->isRieng() || $v->status !== AutoVideo::POSTED || ! data_get($v->meta, 'marked_posted')) {
            return 'Video này không phải video anh đánh dấu đã đăng';
        }

        try {
            $this->locked(function () use ($v): void {
                $rel = $this->rel($v);
                $back = SentArchive::isArchivedRel($rel) ? substr($rel, strlen(SentArchive::DIR) + 1) : $rel;
                $this->relocate($v, $back);
            });
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $root = $this->root($v);
        $hash = (string) ($v->content_hash ?: $v->hash);
        $print = $root === null ? null : $root.'/'.SentArchive::DIR.'/'.SentArchive::PRINT_DIR.'/'.$hash.'.json';

        if ($print !== null && is_file($print) && (int) data_get(json_decode((string) @file_get_contents($print), true), 'video_id') === (int) $v->id) {
            @unlink($print);
        }

        $meta = (array) $v->meta;
        unset($meta['marked_posted'], $meta['marked_posted_at'], $meta['sent_done']);
        $v->forceFill(['status' => AutoVideo::NEW, 'posted_at' => null, 'meta' => $meta])->save();

        return null;
    }

    /** Video bị xoá (PostEdits::discard): dời file vào thùng rác. Không dời được thì file ở yên chỗ cũ (video vẫn vào thùng rác). Chưa lưu model. */
    public function toTrash(AutoVideo $v): void
    {
        RiengQueueItem::forget((int) $v->id);

        try {
            $this->locked(function () use ($v): void {
                $rel = $this->rel($v);

                if ($this->relocate($v, self::TRASH_DIR.'/'.$rel)) {
                    $meta = (array) $v->meta;
                    $meta['trash_from'] = $rel;
                    $v->meta = $meta;
                }
            });
        } catch (RuntimeException $e) {
            Log::warning('Kho riêng: chưa dời được file vào thùng rác, file ở yên chỗ cũ.', ['video_id' => $v->id, 'error' => $e->getMessage()]);
        }
    }

    /** Khôi phục từ thùng rác: dời file về chỗ cũ. Ném RuntimeException nếu không dời được. Chưa lưu model. */
    public function fromTrash(AutoVideo $v): void
    {
        $from = data_get($v->meta, 'trash_from');

        if (! is_string($from) || $from === '') {
            return;
        }

        $this->locked(function () use ($v, $from): void {
            $this->relocate($v, $from);
            $meta = (array) $v->meta;
            unset($meta['trash_from']);
            $v->meta = $meta;
        });
    }

    /** Xoá hẳn file đang nằm trong thùng rác (chỉ file trong `_thung-rac`, không bao giờ đụng file chỗ khác). `$holdsLock` = nơi gọi đã giữ khoá quét. */
    public function deleteTrashed(AutoVideo $v, bool $holdsLock = false): void
    {
        $root = $this->root($v);
        $path = Paths::slash((string) $v->path);

        if ($root === null || ! is_file($path) || ! Paths::isUnder($path, $root.'/'.self::TRASH_DIR)) {
            return;
        }

        $run = function () use ($path, $root): void {
            @unlink($path);
            $trash = $root.'/'.self::TRASH_DIR;

            // Dọn thư mục con đã rỗng trong thùng rác (rmdir không xoá được thư mục còn file).
            for ($dir = dirname($path); Paths::isUnder($dir, $trash) && @rmdir($dir); $dir = dirname($dir)) {
            }
        };

        try {
            $holdsLock ? $run() : $this->locked($run);
        } catch (RuntimeException $e) {
            Log::warning('Kho riêng: chưa xoá được file trong thùng rác.', ['video_id' => $v->id, 'error' => $e->getMessage()]);
        }
    }

    /** Xoá hẳn ngay, không qua thùng rác: xoá file rồi để dòng video làm dấu "đã xoá hẳn" (quét lại không nạp lại). null = xong, ngược lại là lý do. */
    public function deleteNow(AutoVideo $v): ?string
    {
        if (SentArchive::hasOpenJob($v)) {
            return 'Video đang được gửi lên TikTok';
        }

        $path = Paths::slash((string) $v->path);

        try {
            $this->locked(function () use ($v, $path): void {
                $root = $this->root($v);

                if (is_file($path)) {
                    if ($root === null || ! Paths::isUnder($path, $root)) {
                        throw new RuntimeException('File video nằm ngoài thư mục theo dõi, không xoá');
                    }

                    if (! @unlink($path)) {
                        throw new RuntimeException('Chưa xoá được file video (file đang mở ở chương trình khác?)');
                    }
                }
            });
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        RiengQueueItem::forget((int) $v->id);
        app(RiengThumbs::class)->forget($v);
        app(RiengCovers::class)->forget((int) $v->id);
        $meta = (array) $v->meta;
        $meta['removed_by_owner'] = now()->toIso8601String();
        $v->forceFill([
            'status' => AutoVideo::SKIPPED, 'skip_reason' => 'Anh đã xoá hẳn video này', 'trashed_at' => now(), 'purged_at' => now(),
            'social_account_id' => null, 'post_id' => null, 'scheduled_for' => null, 'meta' => $meta,
        ])->save();

        return null;
    }

    /** Dung lượng file (byte): meta.kich_thuoc, không có thì đo file, không có nữa thì 0. */
    public static function size(AutoVideo $v): int
    {
        $n = data_get($v->meta, 'kich_thuoc');

        if (is_numeric($n)) {
            return (int) $n;
        }

        $size = is_file((string) $v->path) ? @filesize((string) $v->path) : false;

        return $size === false ? 0 : (int) $size;
    }

    private function rel(AutoVideo $v): string
    {
        return ltrim((string) data_get($v->meta, 'rel_path', basename((string) $v->path)), '/');
    }

    private function root(AutoVideo $v): ?string
    {
        $folder = RiengFolder::query()->find((int) data_get($v->meta, 'folder_id'));

        return $folder === null ? null : rtrim(Paths::slash((string) $folder->path), '/');
    }

    /**
     * Dời file của video tới `<gốc>/<$toRel>` rồi cập nhật path/file_name/meta.rel_path (chưa lưu). true = đã dời, false = file không còn nên không có gì để dời.
     * Chỉ dời file nằm trong thư mục gốc của video.
     */
    private function relocate(AutoVideo $v, string $toRel): bool
    {
        $root = $this->root($v);

        if ($root === null || ! is_dir($root)) {
            throw new RuntimeException('Thư mục của video không mở được (ổ rời hoặc ổ mạng chưa cắm?)');
        }

        $path = Paths::slash((string) $v->path);

        if (! is_file($path)) {
            return false;
        }

        if (! Paths::isUnder($path, $root)) {
            throw new RuntimeException('File video nằm ngoài thư mục theo dõi');
        }

        $target = $root.'/'.$toRel;
        $dir = dirname($target);

        if (is_file($target)) {
            $target = $dir.'/'.pathinfo($target, PATHINFO_FILENAME).'-'.$v->id.'.'.pathinfo($target, PATHINFO_EXTENSION);

            for ($i = 2; is_file($target); $i++) {
                $target = $dir.'/'.pathinfo($toRel, PATHINFO_FILENAME).'-'.$v->id.'-'.$i.'.'.pathinfo($toRel, PATHINFO_EXTENSION);
            }
        }

        if ((! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) || ! @rename($path, $target)) {
            throw new RuntimeException('Chưa dời được file video (file đang mở ở chương trình khác?)');
        }

        $meta = (array) $v->meta;
        $meta['rel_path'] = ltrim(substr($target, strlen($root)), '/');
        $v->forceFill(['path' => $target, 'file_name' => basename($target), 'meta' => $meta]);

        return true;
    }

    /** @param  callable(): void  $fn */
    private function locked(callable $fn): void
    {
        try {
            Cache::lock('fork-rieng:scan', 120)->block(15, $fn);
        } catch (LockTimeoutException) {
            throw new RuntimeException('Đang quét thư mục, thử lại sau ít giây');
        }
    }
}
