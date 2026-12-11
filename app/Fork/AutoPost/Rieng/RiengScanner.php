<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng;

use App\Fork\AutoPost\KhoStore;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Paths;
use App\Fork\AutoPost\Scheduling\Trash;
use App\Fork\AutoPost\SentArchive;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Quét các thư mục "Kho riêng": mỗi video (mp4, mov, m4v, webm; đệ quy, bỏ thư mục bắt đầu bằng `_`) thành một AutoVideo nguồn `rieng`,
 * trạng thái `new`, chưa có sản phẩm/caption. File mới được nhận NGAY khi ghi xong (RiengReady: kích thước đứng yên giữa hai lần đo
 * trong cùng lượt quét và đọc được thời lượng). Video trùng nội dung với video đã có vẫn được nhận, kèm cờ `meta.duplicate_of`.
 * Việc dời video đã gửi TikTok vào `Đã đăng/` do SentArchive làm (chỉ dời, không bao giờ xoá); quét bỏ qua hẳn thư mục đó.
 */
final class RiengScanner
{
    public const TZ = 'Asia/Ho_Chi_Minh';

    public const REASON_GONE = 'file đã bị xoá hoặc dời khỏi thư mục';

    public const REASON_FOLDER_GONE = 'thư mục không mở được (ổ rời hoặc ổ mạng chưa cắm?)';

    public function __construct(private readonly KhoStore $kho = new KhoStore, private readonly ?RiengReady $ready = null) {}

    private function ready(): RiengReady
    {
        return $this->ready ?? app(RiengReady::class);
    }

    /**
     * @return array{new: int, known: int, duplicate: int, waiting: int, gone: int, folders_missing: int, skipped: int, busy: int}
     */
    public function scan(): array
    {
        $out = ['new' => 0, 'known' => 0, 'duplicate' => 0, 'waiting' => 0, 'gone' => 0, 'folders_missing' => 0, 'skipped' => 0, 'busy' => 0];

        // Một lượt quét tại một thời điểm (lịch 5 phút, nút Quét lại và quét nhanh của trang không giẫm lên nhau).
        $lock = Cache::lock('fork-rieng:scan', 600);

        if (! $lock->get()) {
            $out['busy'] = 1;

            return $out;
        }

        try {
            foreach (RiengFolder::query()->orderBy('id')->get() as $folder) {
                $root = rtrim(Paths::slash((string) $folder->path), '/');

                if (! is_dir($root)) {
                    $out['folders_missing']++;

                    continue;
                }

                $this->scanFolder($folder, $root, $out);
            }

            $out['gone'] = $this->markGone();
            $this->adoptHubCopies();

            try {
                Trash::purgeExpired();
            } catch (Throwable $e) {
                report($e);
            }

            // Video đã gửi TikTok mà lần trước chưa dời được vào "Đã đăng" (file đang mở...): thử lại.
            try {
                app(SentArchive::class)->sweep([AutoVideo::SOURCE_RIENG]);
            } catch (Throwable $e) {
                report($e);
            }
        } finally {
            $lock->release();
        }

        return $out;
    }

    /** @param  array<string, int>  $out */
    private function scanFolder(RiengFolder $folder, string $root, array &$out): void
    {
        $files = $this->videoFiles($root, $out['skipped']);
        $fresh = [];

        foreach (array_chunk($files, 400) as $chunk) {
            $known = AutoVideo::query()->whereIn('path', $chunk)->get(['id', 'path', 'source', 'status', 'files_deleted_at'])->keyBy('path');

            foreach ($chunk as $path) {
                $existing = $known[$path] ?? null;

                if ($existing === null) {
                    $fresh[] = $path;

                    continue;
                }

                // File từng "biến mất" nay đã có lại (video còn `new`): mở lại.
                if ($existing->isRieng() && $existing->status === AutoVideo::NEW && $existing->files_deleted_at !== null) {
                    $existing->forceFill(['files_deleted_at' => null, 'skip_reason' => null])->save();
                }

                $out['known']++;
            }
        }

        if ($fresh === []) {
            return;
        }

        // Đo kích thước hai lần cách nhau ~1,5 giây cho cả loạt file mới (một lần chờ, không phải mỗi file một lần).
        $first = [];

        foreach ($fresh as $path) {
            $first[$path] = $this->stat($path);
        }

        // File cũ hơn nhận trước: khi hai file trùng nội dung, file cũ là "bản gốc", file mới là bản trùng.
        usort($fresh, fn (string $a, string $b): int => [$first[$a]['mtime'] ?? 0, $a] <=> [$first[$b]['mtime'] ?? 0, $b]);

        $this->ready()->pause();

        foreach ($fresh as $path) {
            try {
                $again = $this->stat($path);
                $a = $first[$path];

                if ($a === null || $again === null || $a['size'] <= 0 || $a !== $again) {
                    $out['waiting']++;

                    continue;
                }

                $r = $this->ingestFile($folder, $root, $path, $again['size'], $again['mtime']);

                if ($r === 'waiting') {
                    $out['waiting']++;
                } elseif ($r === 'known') {
                    $out['known']++;
                } else {
                    $out['new']++;

                    if ($r === 'duplicate') {
                        $out['duplicate']++;
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** @return array{size: int, mtime: int}|null */
    private function stat(string $path): ?array
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        $mtime = @filemtime($path);

        return $size === false || $mtime === false ? null : ['size' => (int) $size, 'mtime' => (int) $mtime];
    }

    /** @return 'new'|'duplicate'|'known'|'waiting' */
    private function ingestFile(RiengFolder $folder, string $root, string $path, int $size, int $mtime): string
    {
        // Đọc được thời lượng dương = file đã ghi xong (mp4/mov đang chép dở chưa có moov).
        $duration = $this->ready()->duration($path);

        if ($duration === null) {
            return 'waiting';
        }

        // Băm tốn thời gian: nhớ theo (đường dẫn, kích thước, mtime) để file không đổi không bị băm lại.
        $hashKey = 'fork-rieng:hash:'.sha1($path.'|'.$size.'|'.$mtime);
        $hash = Cache::get($hashKey);

        if (! is_string($hash) || strlen($hash) !== 64) {
            $hash = hash_file('sha256', $path);

            if ($hash === false) {
                return 'waiting';
            }

            Cache::put($hashKey, $hash, 86400);
        }

        // Trùng nội dung với video đã có (video hub, video riêng khác): vẫn nhận, ghi lại nó trùng với video nào.
        $original = AutoVideo::query()
            ->where(fn ($q) => $q->where('hash', $hash)->orWhere('content_hash', $hash))
            ->orderBy('id')->first(['id']);

        $rel = ltrim(substr($path, strlen($root)), '/');
        $when = CarbonImmutable::createFromTimestamp($mtime, self::TZ);

        // Video chưa đăng mà file cũ không còn, nay thấy đúng nội dung đó ở chỗ khác: anh vừa dời file.
        // Nối video cũ sang chỗ mới (giữ kết quả AI, sản phẩm, caption), không tạo video "trùng" mới.
        $moved = AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->where('status', AutoVideo::NEW)
            ->where(fn ($q) => $q->where('hash', $hash)->orWhere('content_hash', $hash))
            ->where('path', '!=', $path)->orderBy('id')->get()
            ->first(fn (AutoVideo $v): bool => ! is_file((string) $v->path));

        if ($moved !== null) {
            $meta = (array) $moved->meta;
            $oldFolder = (int) ($meta['folder_id'] ?? 0);
            $meta['moved_from'] = ['folder_id' => $oldFolder, 'rel_path' => $meta['rel_path'] ?? basename((string) $moved->path), 'at' => now()->toIso8601String()];
            $meta['folder_id'] = $folder->id;
            $meta['rel_path'] = $rel;
            $moved->forceFill(['path' => $path, 'file_name' => basename($path), 'files_deleted_at' => null, 'skip_reason' => null, 'meta' => $meta])->save();
            app(RiengThumbs::class)->forget($moved);
            Log::info('Kho riêng: video được dời sang chỗ mới.', ['video_id' => $moved->id, 'path' => $path]);

            return 'known';
        }

        try {
            AutoVideo::query()->create([
                // `hash` là UNIQUE: bản đầu tiên giữ sha256 thật; bản trùng dùng mã dẫn xuất (nội dung + đường dẫn).
                'hash' => $original === null ? $hash : hash('sha256', $hash.'|rieng|'.$path),
                'content_hash' => $hash,
                'path' => $path,
                'source' => AutoVideo::SOURCE_RIENG,
                'batch_date' => $when->format('Y-m-d'),
                'file_name' => basename($path),
                'duration' => $duration,
                'status' => AutoVideo::NEW,
                'meta' => [
                    'folder_id' => $folder->id,
                    'rel_path' => $rel,
                    'file_mtime' => $when->toIso8601String(),
                    'kich_thuoc' => $size,
                    ...($original !== null ? ['duplicate_of' => (int) $original->id] : []),
                    // Video gốc không còn trong DB nhưng dấu vân tay (json) còn: vẫn nhận ra "đã đăng rồi".
                    ...($original === null && ($print = SentArchive::lookup($hash)) !== null ? ['sent_print' => $print] : []),
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            return 'known';
        }

        return $original === null ? 'new' : 'duplicate';
    }

    /**
     * Video riêng trùng một video Xưởng chưa từng lên TikTok (anh tự chép / dời tay từ Xưởng sang Kho riêng):
     * bản Kho riêng là bản dùng, bỏ cờ trùng; bản Xưởng thôi đăng ("Đã chuyển sang Kho riêng") để không lên hai lần.
     * Video gốc đã đăng / đang hẹn, hay trùng một video riêng khác, vẫn là trùng thật: giữ nguyên.
     */
    public function adoptHubCopies(): int
    {
        $n = 0;
        AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->where('status', AutoVideo::NEW)->whereNull('trashed_at')
            ->whereRaw("(meta->>'duplicate_of') ~ '^[0-9]+$'")
            ->each(function (AutoVideo $v) use (&$n): void {
                $meta = (array) $v->meta;
                $orig = AutoVideo::query()->find((int) $meta['duplicate_of']);

                if ($orig !== null && ($orig->isRieng() || $orig->post_id !== null
                    || ! in_array($orig->status, [AutoVideo::NEW, AutoVideo::FAILED, AutoVideo::SKIPPED], true))) {
                    return;
                }

                if ($orig !== null && $orig->status !== AutoVideo::SKIPPED) {
                    $orig->forceFill([
                        'status' => AutoVideo::SKIPPED,
                        'skip_reason' => 'Đã chuyển sang Kho riêng',
                        'meta' => [...(array) $orig->meta, 'moved_to_rieng' => (int) $v->id],
                    ])->save();
                }

                unset($meta['duplicate_of'], $meta['dup_ok']);

                if (filled($orig?->hub_id)) {
                    $meta['from_hub_id'] = (string) $orig->hub_id; // hub còn liệt kê file cũ cũng không nạp lại thành video mới
                }

                $v->forceFill(['meta' => $meta])->save();
                $n++;
            });

        return $n;
    }

    /**
     * Video riêng còn `new` mà file không còn trên đĩa (dời đi chỗ app không theo dõi, hoặc đã xoá):
     * - thư mục của video vẫn mở được = file thật sự đã đi: bỏ video khỏi danh sách (không cần anh dọn tay);
     * - thư mục không mở được (ổ rời / ổ mạng chưa cắm): chỉ đánh dấu "Mất file", cắm lại ổ thì video tự có lại.
     */
    private function markGone(): int
    {
        $n = 0;
        $roots = RiengFolder::query()->get(['id', 'path'])
            ->mapWithKeys(fn (RiengFolder $f): array => [(int) $f->id => rtrim(Paths::slash((string) $f->path), '/')]);

        AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->where('status', AutoVideo::NEW)
            ->orderBy('id')->each(function (AutoVideo $v) use (&$n, $roots): void {
                if (is_file((string) $v->path)) {
                    return;
                }

                $root = $roots[(int) data_get($v->meta, 'folder_id')] ?? null;

                if ($root !== null && is_dir($root)) {
                    self::forget($v);
                    Log::info('Kho riêng: file không còn, bỏ video khỏi danh sách.', ['video_id' => $v->id]);
                    $n++;

                    return;
                }

                if ($v->files_deleted_at === null) {
                    $v->forceFill(['files_deleted_at' => now(), 'skip_reason' => $root === null ? self::REASON_GONE : self::REASON_FOLDER_GONE])->save();
                    Log::info('Kho riêng: thư mục không mở được, tạm coi là mất file.', ['video_id' => $v->id]);
                    $n++;
                }
            });

        return $n;
    }

    /** Bỏ hẳn một video chưa đăng khỏi app (không đụng tới file): ảnh xem trước, ảnh bìa, giỏ chờ, cờ "trùng" trỏ tới nó. */
    public static function forget(AutoVideo $v): void
    {
        app(RiengThumbs::class)->forget($v);
        app(RiengCovers::class)->forget((int) $v->id);
        RiengQueueItem::forget((int) $v->id);

        AutoVideo::query()->whereRaw("(meta->>'duplicate_of') = ?", [(string) $v->id])->each(function (AutoVideo $d): void {
            $meta = (array) $d->meta;
            unset($meta['duplicate_of'], $meta['dup_ok']);
            $d->forceFill(['meta' => $meta])->save();
        });

        $v->delete();
    }

    /**
     * Video (mp4, mov, m4v, webm) dưới $root (đệ quy), bỏ thư mục bắt đầu bằng `_`, thư mục `Đã đăng` ngay dưới gốc và file tạm của trình tải; đường dẫn dùng '/'.
     *
     * @return list<string>
     */
    public function videoFiles(string $root, int &$skipped = 0): array
    {
        $files = [];
        $top = rtrim(Paths::slash($root), '/');

        try {
            $dirs = new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS);
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator($dirs, function (SplFileInfo $f) use ($top): bool {
                    if (! $f->isDir()) {
                        return true;
                    }

                    // `Đã đăng/` ngay dưới thư mục gốc là nơi app cất video đã gửi TikTok: không nhận, không đếm.
                    return ! str_starts_with($f->getFilename(), '_')
                        && ! (SentArchive::isDirName($f->getFilename()) && Paths::slash($f->getPath()) === $top);
                }),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );

            foreach ($it as $f) {
                if (! $f->isFile()) {
                    continue;
                }

                $name = $f->getFilename();

                if (RiengReady::isTempName($name)) {
                    $skipped++;
                } elseif (RiengReady::isVideoName($name)) {
                    $files[] = Paths::slash($f->getPathname());
                }
            }
        } catch (Throwable $e) {
            Log::warning('Kho riêng: không đọc được thư mục.', ['dir' => $root, 'error' => $e->getMessage()]);
        }

        sort($files);

        return $files;
    }
}
