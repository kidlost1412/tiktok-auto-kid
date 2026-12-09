<?php

declare(strict_types=1);

namespace App\Fork\AutoPost;

use App\Fork\AutoPost\Hub\HubApi;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\Chrome\Models\ChromeJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Video đã gửi lên TikTok (hẹn giờ xong hoặc đã đăng) thì dời vào thư mục "Đã đăng" để chủ app dễ xoá:
 *  - Kho riêng: <thư mục theo dõi>/Đã đăng/<đường dẫn con cũ>, kèm dấu vân tay nhỏ <thư mục theo dõi>/Đã đăng/_dau-van-tay/<content_hash>.json
 *    (xoá file video đi vẫn nhận ra khi anh thả lại đúng video đó; DB mới là nguồn chính, json chỉ là bản sao mang theo được);
 *  - Kho Xưởng (nguồn `kho`): KhoStore::archive() vào da-dang/<ngày hẹn hoặc ngày đăng>/.
 * Không bao giờ xoá file riêng của chủ app, chỉ dời. Dời lỗi (file đang mở...) thì lượt quét sau thử lại.
 */
final class SentArchive
{
    public const DIR = 'Đã đăng';

    public const PRINT_DIR = '_dau-van-tay';

    public function __construct(private readonly KhoStore $kho = new KhoStore) {}

    /** Tên thư mục `$name` có phải thư mục "Đã đăng" không (không phân biệt hoa thường). */
    public static function isDirName(string $name): bool
    {
        return mb_strtolower($name) === mb_strtolower(self::DIR);
    }

    /** `rel_path` (đường dẫn con trong thư mục theo dõi) có nằm dưới "Đã đăng/" không. */
    public static function isArchivedRel(string $rel): bool
    {
        return str_starts_with(mb_strtolower($rel), mb_strtolower(self::DIR.'/'));
    }

    /** Video đã nằm trên TikTok: đã đăng, hoặc hẹn giờ xong (job Chrome hẹn giờ của bài ở trạng thái posted). */
    public static function onTikTok(AutoVideo $v): bool
    {
        if ($v->status === AutoVideo::POSTED) {
            return true;
        }

        if ($v->status !== AutoVideo::SCHEDULED || $v->post_id === null) {
            return false;
        }

        $job = ChromeJob::query()->where('post_id', $v->post_id)->orderByDesc('attempt')->first(['state', 'mode']);

        return $job !== null && $job->state === 'posted' && $job->mode === 'scheduled';
    }

    /** Còn job Chrome mở nào cần file này (của bài, hoặc đang trỏ đúng đường dẫn này). */
    public static function hasOpenJob(AutoVideo $v): bool
    {
        return ChromeJob::query()->whereIn('state', ChromeJob::OPEN)
            ->where(function ($q) use ($v): void {
                $q->where('media_path', (string) $v->path);

                if ($v->post_id !== null) {
                    $q->orWhere('post_id', $v->post_id);
                }
            })->exists();
    }

    /**
     * Dời file của một video đã gửi TikTok. true = xong (hoặc không còn gì để dời), false = chưa (còn job mở, chưa lên TikTok, dời lỗi).
     * Không bao giờ ném lỗi ra ngoài: việc dời file không được làm hỏng luồng đăng.
     */
    public function archive(AutoVideo $v): bool
    {
        try {
            $v->refresh();

            if (! self::onTikTok($v) || self::hasOpenJob($v)) {
                return false;
            }

            if ($v->isRieng()) {
                return $this->archiveRieng($v);
            }

            if ($v->source === 'kho' && ! HubApi::enabled()) {
                return $this->archiveKho($v);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }

    /**
     * Lượt quét định kỳ: dời lại các video đã gửi TikTok mà lần trước chưa dời được (và cập nhật dấu vân tay mới đăng).
     *
     * @param  list<string>|null  $sources  null = mọi nguồn
     * @return int số video vừa dời/ghi xong
     */
    public function sweep(?array $sources = null): int
    {
        $n = 0;

        AutoVideo::query()->whereIn('status', [AutoVideo::SCHEDULED, AutoVideo::POSTED])
            ->whereIn('source', $sources ?? [AutoVideo::SOURCE_RIENG, 'kho'])
            // Video hub đã nằm trong da-dang thì không xét lại.
            ->where(fn ($q) => $q->where('source', '!=', 'kho')->orWhere('path', 'not like', addcslashes($this->kho->donePath(), '%_\\').'/%'))
            ->where(fn ($q) => $q->whereRaw("(meta->>'sent_done') is null")->orWhere('updated_at', '>=', now()->subDays(2)))
            ->orderBy('id')
            ->each(function (AutoVideo $v) use (&$n): void {
                if (! $v->isRieng() && (str_starts_with((string) $v->path, $this->kho->donePath().'/') || ! is_file((string) $v->path))) {
                    return;
                }

                if ($this->archive($v)) {
                    $n++;
                }
            });

        return $n;
    }

    private function archiveKho(AutoVideo $v): bool
    {
        if (str_starts_with((string) $v->path, $this->kho->donePath().'/') || ! is_file((string) $v->path)) {
            return false;
        }

        $this->kho->archive($v);
        $v->save();

        return true;
    }

    private function archiveRieng(AutoVideo $v): bool
    {
        $meta = (array) $v->meta;
        $folder = RiengFolder::query()->find((int) ($meta['folder_id'] ?? 0));
        $root = $folder === null ? null : rtrim(Paths::slash((string) $folder->path), '/');

        // Thư mục không mở được (ổ rời, ổ mạng chưa cắm): thử lại lượt sau, không báo lỗi.
        if ($root === null || ! is_dir($root)) {
            return false;
        }

        $path = Paths::slash((string) $v->path);
        $rel = ltrim((string) ($meta['rel_path'] ?? basename($path)), '/');

        if (! self::isArchivedRel($rel) && is_file($path) && Paths::isUnder($path, $root)) {
            $target = $root.'/'.self::DIR.'/'.$rel;
            $dir = dirname($target);

            if (is_file($target)) {
                $target = $dir.'/'.pathinfo($target, PATHINFO_FILENAME).'-'.$v->id.'.'.pathinfo($target, PATHINFO_EXTENSION);
            }

            if ((! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) || ! @rename($path, $target)) {
                // Chỉ ghi log lần đầu: lượt quét 5 phút một lần không được tràn log.
                if (empty($meta['sent_move_error'])) {
                    Log::warning('Kho riêng: chưa dời được video đã gửi TikTok vào "Đã đăng", sẽ thử lại.', ['video_id' => $v->id, 'from' => $path]);
                    $v->forceFill(['meta' => [...$meta, 'sent_move_error' => now()->toIso8601String()]])->save();
                }

                return false;
            }

            $meta['sent_from'] = ['rel_path' => $rel, 'at' => now()->toIso8601String()];
            $meta['rel_path'] = ltrim(substr($target, strlen($root)), '/');
            $v->forceFill(['path' => $target, 'file_name' => basename($target)]);
        }

        // Chỉ ghi DB khi có gì đổi (lượt quét lặp lại không làm video "mới cập nhật" mãi).
        if (empty($meta['sent_done']) || isset($meta['sent_move_error']) || $v->isDirty()) {
            unset($meta['sent_move_error']);
            $meta['sent_done'] ??= now()->toIso8601String();
            $v->forceFill(['meta' => $meta])->save();
        }

        $this->writeFingerprint($v, $root);

        return true;
    }

    /** Ghi (hoặc cập nhật) dấu vân tay của video: <gốc>/Đã đăng/_dau-van-tay/<content_hash>.json. Lỗi ghi chỉ là mất bản sao, không chặn gì. */
    public function writeFingerprint(AutoVideo $v, string $root): void
    {
        $hash = (string) ($v->content_hash ?: $v->hash);

        if (strlen($hash) !== 64) {
            return;
        }

        $dir = $root.'/'.self::DIR.'/'.self::PRINT_DIR;
        $file = $dir.'/'.$hash.'.json';
        $existing = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        // Hai video trùng nội dung cùng đã gửi: giữ dấu vân tay của video gửi trước.
        if (is_array($existing) && isset($existing['video_id']) && (int) $existing['video_id'] !== (int) $v->id) {
            return;
        }

        $v->loadMissing('socialAccount');
        $tz = 'Asia/Ho_Chi_Minh';
        $at = ($v->status === AutoVideo::POSTED ? $v->posted_at : null) ?? $v->scheduled_for ?? $v->posted_at;
        $link = data_get($v->stats, 'link');
        $print = [
            'video_id' => (int) $v->id,
            'file' => (string) $v->file_name,
            'content_hash' => $hash,
            'kenh' => $v->socialAccount?->username,
            'tiktok_video_id' => $v->tiktok_video_id,
            'tiktok_link' => is_string($link) && preg_match('#^https://#i', $link) === 1 ? $link : null,
            'ma' => $v->product_code,
            'trang_thai' => $v->status === AutoVideo::POSTED && ! $v->posted_at?->isFuture() ? 'da_dang' : 'da_hen',
            'luc' => $at === null ? null : CarbonImmutable::instance($at)->setTimezone($tz)->toIso8601String(),
        ];
        $json = json_encode($print, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        try {
            if ((! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) || (is_file($file) && @file_get_contents($file) === $json)) {
                return;
            }

            @file_put_contents($file, $json);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Dấu vân tay đọc từ file json (khi video gốc không còn trong DB): tìm trong mọi thư mục Kho riêng đang theo dõi.
     *
     * @return array{file: ?string, kenh: ?string, tiktok_link: ?string, ma: ?string, trang_thai: ?string, luc: ?string}|null
     */
    public static function lookup(string $hash): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            return null;
        }

        foreach (RiengFolder::query()->orderBy('id')->get(['path']) as $folder) {
            $file = rtrim(Paths::slash((string) $folder->path), '/').'/'.self::DIR.'/'.self::PRINT_DIR.'/'.$hash.'.json';
            $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

            if (is_array($data)) {
                $str = fn (string $k): ?string => isset($data[$k]) && is_string($data[$k]) && $data[$k] !== '' ? $data[$k] : null;

                return ['file' => $str('file'), 'kenh' => $str('kenh'), 'tiktok_link' => $str('tiktok_link'), 'ma' => $str('ma'), 'trang_thai' => $str('trang_thai'), 'luc' => $str('luc')];
            }
        }

        return null;
    }
}
