<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng;

use App\Fork\AutoPost\Hub\HubReporter;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Paths;
use App\Fork\AutoPost\Scheduling\PostEdits;
use App\Fork\AutoPost\Scheduling\Reschedules;
use App\Fork\AutoPost\SentArchive;
use App\Fork\AutoPost\VideoLibrary;
use App\Models\SocialAccount;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * "Chuyển sang Kho riêng": video do Xưởng làm (source hub) được DỜI (không sao chép) sang một thư mục Kho riêng.
 * Cùng một dòng AutoVideo được đổi tại chỗ (lịch sử, thống kê, bài đăng vẫn nối với nó; bộ quét Kho riêng thấy đường dẫn đã biết nên không tạo bản trùng).
 */
class HubToRieng
{
    public const string STATE_NEW = 'chua';

    public const string STATE_LOCAL = 'hen_app';

    public const string STATE_TIKTOK = 'hen_tiktok';

    public const string STATE_POSTED = 'da_dang';

    public const string STATE_BUSY = 'dang';

    public const string STATE_NO = 'khong';

    /** Khoá meta: video đang chờ Chrome xoá bài hẹn trên TikTok, xong sẽ tự dời. */
    public const string PENDING_KEY = 'move_to_rieng';

    private const int PENDING_TTL_HOURS = 24;

    /** Khoá meta: file cũ trong Xưởng còn bận lúc dời, app xoá sau. */
    public const string STALE_KEY = 'stale_source';

    private const int MAX_TRIES = 5;

    private const string TZ = 'Asia/Ho_Chi_Minh';

    /** Khoá meta của Xưởng, không còn nghĩa sau khi video thành video riêng. */
    private const array HUB_ONLY_META = ['giu_boi', 'hub_claimed_at', 'hub_hen', 'url_file', 'url_anh_bia', 'anh_bia', self::PENDING_KEY, PostEdits::HOLD_KEY];

    // ---------------------------------------------------------------- Đọc: thư mục và thư mục con

    /** @return list<array{id: int, name: string, path: string, account: ?string}> */
    public function folders(): array
    {
        return RiengFolder::query()->orderBy('id')->get()->map(function (RiengFolder $f): array {
            $accountId = $f->social_account_id ?? null;
            $account = $accountId !== null && $accountId !== '' ? SocialAccount::query()->find($accountId) : null;

            return [
                'id' => (int) $f->id,
                'name' => $f->displayName(),
                'path' => (string) $f->path,
                'account' => $account !== null ? (string) ($account->username ?: $account->display_name) : null,
            ];
        })->values()->all();
    }

    /**
     * Thư mục con có sẵn trên đĩa (tương đối so với gốc, dùng '/'), sâu tối đa 3 cấp; bỏ thư mục `_...` và `Đã đăng` ngay dưới gốc.
     *
     * @return list<string>
     */
    public function subfolders(RiengFolder $folder): array
    {
        $root = $this->root($folder);

        if (! is_dir($root)) {
            return [];
        }

        $out = [];
        $walk = function (string $dir, string $rel, int $depth) use (&$walk, &$out, $root): void {
            if ($depth > 3 || count($out) >= 300) {
                return;
            }

            foreach (@scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..' || ! is_dir($dir.'/'.$name) || str_starts_with($name, '_')
                    || ($dir === $root && SentArchive::isDirName($name))) {
                    continue;
                }

                $r = ltrim($rel.'/'.$name, '/');
                $out[] = $r;
                $walk($dir.'/'.$name, $r, $depth + 1);
            }
        };
        $walk($root, '', 1);
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    // ---------------------------------------------------------------- Tình trạng từng video

    /** @return array{state: string, reason: ?string} */
    public function classify(AutoVideo $v): array
    {
        $no = fn (string $reason, string $state = self::STATE_NO): array => ['state' => $state, 'reason' => $reason];

        if ($v->source !== 'hub' || $v->trashed_at !== null) {
            return $no('Chỉ chuyển được video do Xưởng làm.');
        }

        if ($v->files_deleted_at !== null || ! is_file((string) $v->path)) {
            return $no('Không thấy file video trong thư mục Xưởng trên máy này.');
        }

        $reschedules = app(Reschedules::class);

        switch ($v->status) {
            case AutoVideo::NEW:
                return ['state' => self::STATE_NEW, 'reason' => null];

            case AutoVideo::RESERVED:
            case AutoVideo::SCHEDULED:
                if ($reschedules->openFor($v) !== null) {
                    return $no('Đang chờ Chrome xoá bài hẹn trên TikTok, thử lại sau.', self::STATE_BUSY);
                }

                $info = $reschedules->inspect($v);

                return match ($info['kind']) {
                    'local' => ['state' => self::STATE_LOCAL, 'reason' => null],
                    'tiktok' => ['state' => self::STATE_TIKTOK, 'reason' => null],
                    default => $no('Đang đăng, thử lại sau.', self::STATE_BUSY),
                };

            case AutoVideo::POSTED:
                return $v->posted_at?->isFuture()
                    ? $no('Bài này hẹn giờ từ nơi khác — xoá lịch hẹn trong TikTok Studio rồi thử lại.')
                    : ['state' => self::STATE_POSTED, 'reason' => null];

            default:
                return $no('Video đang ở trạng thái không chuyển được.');
        }
    }

    // ---------------------------------------------------------------- Thư mục con đích

    /**
     * Thư mục con đích cho từng video. mode `auto` = theo sản phẩm; `chon` = $sub (có sẵn) hoặc $newName (tạo mới); '' = thư mục gốc.
     *
     * @param  Collection<int, AutoVideo>  $videos
     * @return array<int, array{sub: string, new: bool}>
     */
    public function destinations(RiengFolder $folder, Collection $videos, string $mode, string $sub = '', string $newName = ''): array
    {
        $existing = $this->subfolders($folder);
        $out = [];

        if ($mode === 'chon') {
            $dest = $this->pickedSub($existing, $sub, $newName);

            foreach ($videos as $v) {
                $out[(int) $v->id] = $dest;
            }

            return $out;
        }

        $products = AutoProduct::query()->get()->keyBy('code');
        $usage = $this->productUsage($folder);
        $planned = [];

        foreach ($videos as $v) {
            $code = (string) $v->product_code;

            if ($code === '') {
                $out[(int) $v->id] = ['sub' => '', 'new' => false];

                continue;
            }

            if (! isset($planned[$code])) {
                $planned[$code] = $this->autoSub($code, $products[$code] ?? null, $existing, $usage[$code] ?? []);
            }

            $out[(int) $v->id] = $planned[$code];
        }

        return $out;
    }

    /** @param  list<string>  $existing */
    private function pickedSub(array $existing, string $sub, string $newName): array
    {
        if (trim($newName) !== '') {
            $name = $this->safeName($newName);

            if ($name === null) {
                throw new RuntimeException('Tên thư mục mới không hợp lệ.');
            }

            return ['sub' => $name, 'new' => ! in_array($name, $existing, true)];
        }

        $sub = trim(str_replace('\\', '/', $sub), '/');

        if ($sub !== '' && ! in_array($sub, $existing, true)) {
            throw new RuntimeException('Thư mục con này không còn trong thư mục đã chọn.');
        }

        return ['sub' => $sub, 'new' => false];
    }

    /**
     * Chọn thư mục con theo sản phẩm: (1) nơi các video riêng cùng sản phẩm nằm nhiều nhất, (2) thư mục tên khớp sản phẩm, (3) tạo mới theo tên ngắn.
     *
     * @param  list<string>  $existing
     * @param  array<string, int>  $usage  thư mục con => số video riêng cùng sản phẩm
     * @return array{sub: string, new: bool}
     */
    private function autoSub(string $code, ?AutoProduct $product, array $existing, array $usage): array
    {
        arsort($usage);

        foreach (array_keys($usage) as $sub) {
            if ($sub !== '' && in_array($sub, $existing, true)) {
                return ['sub' => $sub, 'new' => false];
            }
        }

        $keys = array_values(array_filter(
            array_merge($product !== null ? VideoLibrary::nameKeys($product) : [], [$this->key($code)]),
            fn (string $k): bool => strlen($k) >= 4,
        ));

        foreach ($existing as $sub) {
            $k = $this->key(basename($sub));

            if (strlen($k) < 4) {
                continue;
            }

            foreach ($keys as $pk) {
                if (str_contains($k, $pk) || str_contains($pk, $k)) {
                    return ['sub' => $sub, 'new' => false];
                }
            }
        }

        $name = $this->safeName((string) ($product?->short_name ?: $product?->name ?: $code)) ?? $this->safeName($code) ?? 'san-pham';

        return ['sub' => $name, 'new' => ! in_array($name, $existing, true)];
    }

    /** @return array<string, array<string, int>> mã sản phẩm => [thư mục con => số video] của video riêng đang ở thư mục này */
    private function productUsage(RiengFolder $folder): array
    {
        $out = [];

        $folder->videosQuery()->whereNotNull('product_code')->get(['product_code', 'meta'])->each(function (AutoVideo $v) use (&$out): void {
            $rel = preg_replace('#^'.preg_quote(SentArchive::DIR, '#').'/#u', '', (string) data_get($v->meta, 'rel_path', '')) ?? '';
            $dir = dirname($rel);
            $dir = $dir === '.' ? '' : $dir;
            $out[(string) $v->product_code][$dir] = ($out[(string) $v->product_code][$dir] ?? 0) + 1;
        });

        return $out;
    }

    private function key(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($s)));
    }

    /** Tên thư mục an toàn trên Windows (một cấp), null nếu rỗng. */
    private function safeName(string $name): ?string
    {
        $n = (string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', ' ', $name);
        $n = trim((string) preg_replace('/\s+/u', ' ', $n), " .\t");
        $n = rtrim(mb_substr($n, 0, 60), " .");

        if ($n === '' || str_starts_with($n, '_') || SentArchive::isDirName($n)) {
            return null;
        }

        return $n;
    }

    // ---------------------------------------------------------------- Chạy

    /**
     * @param  list<int>  $ids
     * @param  array{cancel_local?: bool, cancel_tiktok?: bool, posted?: bool}  $opt
     * @return array{moved: int, queued: int, stale?: int, skipped: list<array{id: int, name: string, reason: string}>}
     */
    public function run(array $ids, RiengFolder $folder, string $mode, string $sub, string $newName, array $opt): array
    {
        $videos = AutoVideo::query()->whereIn('id', $ids)->orderBy('id')->get();
        $dest = $this->destinations($folder, $videos, $mode, $sub, $newName);
        $res = ['moved' => 0, 'queued' => 0, 'skipped' => []];
        $skip = function (AutoVideo $v, string $reason) use (&$res): void {
            $res['skipped'][] = ['id' => (int) $v->id, 'name' => (string) $v->file_name, 'reason' => $reason];
        };

        $lock = Cache::lock('fork-rieng:scan', 120);

        try {
            $got = $lock->block(20);
        } catch (LockTimeoutException) {
            $got = false;
        }

        if (! $got) {
            foreach ($videos as $v) {
                $skip($v, 'Kho riêng đang quét thư mục, thử lại sau ít phút.');
            }

            return $res;
        }

        try {
            foreach ($videos as $v) {
                try {
                    $c = $this->classify($v);
                    $d = $dest[(int) $v->id]['sub'];

                    switch ($c['state']) {
                        case self::STATE_NEW:
                            $this->moveNow($v, $folder, $d);
                            $res['moved']++;
                            break;

                        case self::STATE_POSTED:
                            if (empty($opt['posted'])) {
                                $skip($v, 'Đã đăng lên TikTok — chưa tick "Vẫn chuyển file sang Kho riêng".');
                                break;
                            }

                            $this->moveNow($v, $folder, $d);
                            $res['moved']++;
                            break;

                        case self::STATE_LOCAL:
                        case self::STATE_TIKTOK:
                            $tiktok = $c['state'] === self::STATE_TIKTOK;

                            if (empty($opt[$tiktok ? 'cancel_tiktok' : 'cancel_local'])) {
                                $skip($v, $tiktok ? 'Đã hẹn trên TikTok — chưa tick xoá lịch hẹn.' : 'Đã xếp lịch — chưa tick huỷ lịch.');
                                break;
                            }

                            $r = $this->cancelThenMove($v, $folder, $d);
                            $r === 'moved' ? $res['moved']++ : $res['queued']++;
                            break;

                        default:
                            $skip($v, (string) $c['reason']);
                    }
                } catch (Throwable $e) {
                    Log::warning('Chuyển sang Kho riêng lỗi.', ['video_id' => $v->id, 'error' => $e->getMessage()]);
                    $skip($v, $e instanceof RuntimeException ? $e->getMessage() : 'Lỗi không chuyển được video này.');
                }
            }
        } finally {
            $lock->release();
        }

        $res['stale'] = AutoVideo::query()->whereIn('id', $ids)->where('source', AutoVideo::SOURCE_RIENG)
            ->whereRaw("(meta->>'".self::STALE_KEY."') is not null")->count();

        return $res;
    }

    /** @return 'moved'|'queued' */
    private function cancelThenMove(AutoVideo $v, RiengFolder $folder, string $sub): string
    {
        // Đặt dấu hẹn trước: nếu Chrome xoá xong thì Reschedules gọi finishPending để dời.
        $this->setPending($v, ['folder_id' => (int) $folder->id, 'sub' => $sub, 'at' => now()->toIso8601String(), 'tries' => 0]);

        try {
            app(PostEdits::class)->unschedule($v);
        } catch (Throwable $e) {
            $this->setPending($v->refresh(), null);

            throw $e;
        }

        $v->refresh();

        if ($v->status === AutoVideo::NEW) {
            $this->moveNow($v, $folder, $sub);

            return 'moved';
        }

        return 'queued';
    }

    /**
     * Dời file + đổi dòng video thành video riêng. Ném RuntimeException (tiếng Việt) khi không làm được; khi lỗi, file và dòng giữ nguyên.
     * Gọi khi đang giữ khoá quét Kho riêng.
     */
    public function moveNow(AutoVideo $video, RiengFolder $folder, string $sub): AutoVideo
    {
        $v = AutoVideo::query()->whereKey($video->id)->first();
        $c = $v === null ? ['state' => self::STATE_NO, 'reason' => 'Không tìm thấy video.'] : $this->classify($v);

        if ($v === null || ! in_array($c['state'], [self::STATE_NEW, self::STATE_POSTED], true)) {
            throw new RuntimeException((string) ($c['reason'] ?? 'Video chưa chuyển được lúc này.'));
        }

        $root = $this->root($folder);

        if (! is_dir($root)) {
            throw new RuntimeException('Không mở được thư mục Kho riêng đã chọn (ổ rời chưa cắm?).');
        }

        $src = Paths::slash((string) $v->path);
        $dir = $sub === '' ? $root : $root.'/'.$sub;

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('Không tạo được thư mục con "'.$sub.'".');
        }

        $name = $this->freeName($dir, basename($src));
        $dst = $dir.'/'.$name;

        $stale = $this->moveFile($src, $dst);

        try {
            $this->convert($v, $folder, $dst, ltrim(($sub === '' ? '' : $sub.'/').$name, '/'), $stale ? $src : null);
        } catch (Throwable $e) {
            // Dòng chưa đổi được: trả file về chỗ cũ để không mất dấu.
            @rename($dst, $src);

            throw new RuntimeException('Không cập nhật được video sau khi dời, đã trả file về chỗ cũ.', 0, $e);
        }

        Log::info('Chuyển video Xưởng sang Kho riêng.', ['video_id' => $v->id, 'to' => $dst]);

        return $v;
    }

    private function convert(AutoVideo $v, RiengFolder $folder, string $dst, string $rel, ?string $stale = null): void
    {
        // Nhả chỗ trên hub trước khi mất liên kết hub (chỉ làm gì khi có hub API và video còn là video hub).
        if ($v->status === AutoVideo::NEW && filled($v->hub_id)) {
            app(HubReporter::class)->released($v);
            $v->refresh();
        }

        $meta = (array) $v->meta;
        $hubId = $v->hub_id;
        $hash = (string) $v->hash;

        foreach (self::HUB_ONLY_META as $k) {
            unset($meta[$k]);
        }

        clearstatcache(true, $dst);
        $mtime = (int) filemtime($dst);
        $original = AutoVideo::query()->where('id', '!=', $v->id)
            ->where(fn ($q) => $q->where('hash', $hash)->orWhere('content_hash', $hash))->orderBy('id')->value('id');

        $meta = array_merge($meta, [
            'folder_id' => (int) $folder->id,
            'rel_path' => $rel,
            'file_mtime' => CarbonImmutable::createFromTimestamp($mtime, self::TZ)->toIso8601String(),
            'kich_thuoc' => (int) filesize($dst),
            'from_hub_id' => $hubId,
            'moved_from_hub_at' => now()->toIso8601String(),
        ]);

        if (filled($v->product_code)) {
            $meta['product_by'] = 'kid';
        }

        if ($stale !== null) {
            $meta[self::STALE_KEY] = $stale;
        }

        if ($original !== null) {
            $meta['duplicate_of'] = (int) $original;
        }

        $v->forceFill([
            'source' => AutoVideo::SOURCE_RIENG,
            'path' => $dst,
            'file_name' => basename($dst),
            'hub_id' => null,
            'content_hash' => $hash,
            'files_deleted_at' => null,
            'skip_reason' => $v->status === AutoVideo::NEW ? null : $v->skip_reason,
            'meta' => $meta,
        ])->save();
    }

    /** @return bool true = bản cũ còn sót (đang bị giữ), app xoá sau */
    private function moveFile(string $src, string $dst): bool
    {
        if ($this->renameFile($src, $dst)) {
            return false;
        }

        // Khác ổ đĩa: chép, kiểm kích thước, rồi mới xoá bản cũ.
        $size = (int) filesize($src);

        if (! @copy($src, $dst) || (int) filesize($dst) !== $size) {
            @unlink($dst);

            throw new RuntimeException('Không chép được file sang thư mục Kho riêng (hết chỗ hoặc file đang mở?).');
        }

        // Windows hay giữ file vài giây (xem trước, ảnh bìa): thử lại; vẫn bận thì giữ bản chép, xoá bản cũ sau.
        return ! $this->deleteSource($src);
    }

    protected function renameFile(string $src, string $dst): bool
    {
        return @rename($src, $dst);
    }

    protected function deleteSource(string $path, bool $retry = true): bool
    {
        foreach ($retry ? [0, 250, 500, 750, 1500] : [0] as $wait) {
            $this->pauseMs($wait);

            if (! file_exists($path) || @unlink($path)) {
                return true;
            }
        }

        return false;
    }

    protected function pauseMs(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /** Xoá các file cũ trong Xưởng còn sót sau khi dời (lúc đó đang bị giữ). */
    public function deleteStale(): int
    {
        $n = 0;

        foreach (AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->whereRaw("(meta->>'".self::STALE_KEY."') is not null")->get() as $v) {
            $path = (string) data_get($v->meta, self::STALE_KEY);

            if ($path !== '' && ! $this->deleteSource($path, false)) {
                continue;
            }

            $meta = (array) $v->meta;
            unset($meta[self::STALE_KEY]);
            $v->forceFill(['meta' => $meta === [] ? null : $meta])->save();
            $n++;
        }

        return $n;
    }

    private function freeName(string $dir, string $name): string
    {
        if (! file_exists($dir.'/'.$name)) {
            return $name;
        }

        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $stem = pathinfo($name, PATHINFO_FILENAME);

        for ($i = 2; $i < 1000; $i++) {
            $try = $stem.' ('.$i.')'.($ext !== '' ? '.'.$ext : '');

            if (! file_exists($dir.'/'.$try)) {
                return $try;
            }
        }

        throw new RuntimeException('Thư mục đích đã có quá nhiều file trùng tên.');
    }

    private function root(RiengFolder $folder): string
    {
        return rtrim(Paths::slash((string) $folder->path), '/');
    }

    // ---------------------------------------------------------------- Dời trễ (sau khi TikTok xoá bài hẹn)

    /** @param  array<string, mixed>|null  $value */
    private function setPending(AutoVideo $v, ?array $value): void
    {
        $meta = (array) $v->meta;

        if ($value === null) {
            unset($meta[self::PENDING_KEY]);
        } else {
            $meta[self::PENDING_KEY] = $value;
        }

        $v->forceFill(['meta' => $meta === [] ? null : $meta])->save();
    }

    /**
     * Dời nốt các video đã xin xoá bài hẹn trên TikTok và nay đã về kho (status new). Gọi khi Chrome báo xoá xong
     * (Reschedules::ingestResult) và mỗi lượt nạp video của Xưởng (an toàn nếu lần trước dời lỗi). Dấu hẹn hết hạn sau 24 giờ.
     */
    public function finishPending(?int $videoId = null): int
    {
        if ($videoId === null) {
            $this->deleteStale();
        }

        $q = AutoVideo::query()->where('source', 'hub')->where('status', AutoVideo::NEW)
            ->whereRaw("(meta->>'".self::PENDING_KEY."') is not null")
            ->when($videoId !== null, fn ($w) => $w->whereKey($videoId));

        if (! $q->exists()) {
            return 0;
        }

        $lock = Cache::lock('fork-rieng:scan', 120);

        if (! $lock->get()) {
            return 0;
        }

        $n = 0;

        try {
            foreach ($q->get() as $v) {
                $p = (array) data_get($v->meta, self::PENDING_KEY);
                $folder = RiengFolder::query()->find((int) ($p['folder_id'] ?? 0));
                $old = ! isset($p['at']) || CarbonImmutable::parse((string) $p['at'])->addHours(self::PENDING_TTL_HOURS)->isPast();

                if ($folder === null || $old || (int) ($p['tries'] ?? 0) >= self::MAX_TRIES) {
                    $this->setPending($v, null);

                    continue;
                }

                try {
                    $this->moveNow($v, $folder, (string) ($p['sub'] ?? ''));
                    $n++;
                } catch (Throwable $e) {
                    $p['tries'] = (int) ($p['tries'] ?? 0) + 1;
                    $this->setPending($v->refresh(), $p);
                    Log::warning('Dời video sang Kho riêng (sau khi xoá lịch TikTok) chưa được.', ['video_id' => $v->id, 'error' => $e->getMessage()]);
                }
            }
        } finally {
            $lock->release();
        }

        return $n;
    }
}
