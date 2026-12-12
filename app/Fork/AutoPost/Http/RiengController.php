<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Http;

use App\Fork\AutoPost\KhoStore;
use App\Fork\AutoPost\Media\ProductImages;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Paths;
use App\Fork\AutoPost\Persona\CoverStore;
use App\Fork\AutoPost\Persona\HashtagSuggestions;
use App\Fork\AutoPost\Rieng\Ai\RiengAutoSettings;
use App\Fork\AutoPost\Rieng\RiengBatch;
use App\Fork\AutoPost\Rieng\RiengCoverMemory;
use App\Fork\AutoPost\Rieng\RiengCovers;
use App\Fork\AutoPost\Rieng\RiengFiles;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Rieng\RiengInfo;
use App\Fork\AutoPost\Rieng\RiengMusic;
use App\Fork\AutoPost\Rieng\RiengQueueItem;
use App\Fork\AutoPost\Rieng\RiengReady;
use App\Fork\AutoPost\Rieng\RiengScanner;
use App\Fork\AutoPost\Rieng\RiengSchedule;
use App\Fork\AutoPost\Rieng\RiengThumbs;
use App\Fork\AutoPost\Scheduling\Planner;
use App\Fork\AutoPost\Scheduling\PostEdits;
use App\Fork\AutoPost\Scheduling\RetryFailed;
use App\Fork\AutoPost\Scheduling\ScheduleState;
use App\Fork\Update\LauncherClient;
use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\Process\Process;

/**
 * "Kho riêng": video chủ app tự làm. Quản lý thư mục, quét, danh sách và đăng hàng loạt (chọn nhiều video, gắn giỏ, hẹn giờ).
 * App chỉ đọc các thư mục này; bỏ thư mục khỏi danh sách không bao giờ xoá file.
 */
final class RiengController extends Controller
{
    /** Đuôi video Kho riêng nhận (giống RiengScanner). */
    private const array VIDEO_EXT = ['mp4', 'mov', 'm4v', 'webm'];

    use ScopesToOwner;

    private const int PER_PAGE = 24;

    /** Đường dẫn con của video bỏ tiền tố `Đã đăng/` (video đã gửi TikTok được dời vào đó), dùng cho chip thư mục con và bộ lọc. */
    private const string REL = "regexp_replace(meta->>'rel_path', '^Đã đăng/', '', 'i')";

    /** Quét nhanh: tối đa một lượt quét thật mỗi ngần này giây. */
    private const int QUICK_SECONDS = 8;

    /** Bộ lọc trạng thái trong danh sách. */
    /** `chua` = chưa đăng (không tính video trùng đang chờ anh), `trung` = trùng video đã lên TikTok, chờ anh bấm "Vẫn đăng". */
    private const array STATUS = ['chua', 'trung', 'hen', 'dang', 'loi'];

    /** Cách sắp xếp danh sách: mới nhất (mặc định), cũ nhất, tên A→Z, sắp đăng (giờ hẹn gần nhất trước). */
    private const array SORTS = ['moi', 'cu', 'ten', 'sap-dang'];

    /** "Chọn tất cả" chọn tối đa ngần này video một lần. */
    private const int SELECT_ALL_MAX = 1000;

    private const string PICK_FAIL = 'Không mở được hộp chọn thư mục, hãy dán đường dẫn.';

    public function index(Request $request): Response
    {
        $accountId = $this->authorizeOwner($request);

        $folderId = $request->query('folder');
        $folderId = is_string($folderId) && ctype_digit($folderId) ? (int) $folderId : 0;
        $sub = $this->subTerm($request, $folderId);
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, self::STATUS, true) ? $status : '';
        $day = $request->query('day');
        $day = is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? $day : '';

        $search = $this->searchTerm($request);
        $sort = $request->query('sort');
        $sort = is_string($sort) && in_array($sort, self::SORTS, true) ? $sort : 'moi';

        $folders = RiengFolder::query()->orderBy('id')->get();
        // Video anh đã xoá nằm ở Thùng rác, không hiện trong kho.
        $base = fn (): Builder => AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->whereNull('trashed_at');
        $filtered = fn (): Builder => $this->filteredQuery($folderId, $day, $status, $search, $sub);

        // Mỗi prop nặng nằm trong closure (Inertia chỉ chạy closure của prop được xin ở partial reload của bàn Thủ kho);
        // danh sách video, video trùng và danh sách chọn dùng chung nên tính một lần (memo).
        $memo = [];
        $once = function (string $key, callable $make) use (&$memo): mixed {
            if (! array_key_exists($key, $memo)) {
                $memo[$key] = $make();
            }

            return $memo[$key];
        };

        $names = $folders->mapWithKeys(fn (RiengFolder $f): array => [$f->id => $f->displayName()]);
        $info = new RiengInfo;
        $videos = fn () => $once('videos', fn () => $this->applySort($filtered()->with(['socialAccount:id,username,display_name,avatar_url', 'post:id,meta']), $sort)
            ->paginate(self::PER_PAGE)
            ->withQueryString());
        // Chỉ video của trang đang xem mới tính cờ "trùng"; danh sách "Chọn tất cả" tính riêng ở selectAll (khi anh bấm).
        $dups = fn (): array => $once('dups', fn (): array => $info->duplicates($videos()->getCollection()));

        return Inertia::render('fork/KhoRieng', [
            'folders' => function () use ($folders, $base): array {
                $folderCounts = $base()->selectRaw("meta->>'folder_id' as fid, count(*) as total")->groupByRaw("meta->>'folder_id'")->pluck('total', 'fid');

                return $folders->map(fn (RiengFolder $f): array => [
                    'id' => $f->id,
                    'name' => $f->displayName(),
                    'path' => str_replace('/', '\\', (string) $f->path),
                    'exists' => is_dir((string) $f->path),
                    'count' => (int) ($folderCounts[(string) $f->id] ?? 0),
                    'account_id' => $f->social_account_id,
                    'day_plan' => $this->currentPlan($f),
                ])->values()->all();
            },
            // Kênh TikTok của chủ app: chọn kênh đăng cho thư mục gốc.
            'tiktok_accounts' => fn (): array => $this->tiktokAccounts($accountId)
                ->map(fn (SocialAccount $a): array => ['id' => (string) $a->id, 'name' => '@'.($a->username ?: $a->display_name), 'avatar_url' => $a->avatar_url])
                ->values()->all(),
            // Kiểu đăng của thư mục đang chọn: sản phẩm bật có video chờ + số bài/ngày của kênh.
            'plan_info' => fn (): ?array => ($f = $folders->firstWhere('id', $folderId)) === null ? null : $this->planInfo($f),
            'filters' => ['folder' => $folderId, 'sub' => $sub, 'status' => $status, 'day' => $day, 'q' => $search, 'sort' => $sort],
            // Thư mục con của thư mục đang xem (kèm số video): '' = video nằm ngay thư mục gốc.
            'subfolders' => function () use ($folderId, $status): array {
                if ($folderId <= 0) {
                    return [];
                }

                // Kho nhạc riêng của từng thư mục con (nếu anh đặt), để chip hiện biểu tượng nhạc.
                $subMusic = array_map(fn ($m): array => RiengMusic::clean((array) $m), (array) RiengFolder::query()->whereKey($folderId)->value('sub_music'));

                // Video đã dời vào "Đã đăng/" vẫn tính theo thư mục con cũ: không có chip "Đã đăng".
                $rel = self::REL;
                $dir = "case when {$rel} like '%/%' then regexp_replace({$rel}, '/[^/]*$', '') else '' end";

                return $this->filteredQuery($folderId, '', $status, '')
                    ->selectRaw("{$dir} as dir, count(*) as total")->groupByRaw($dir)->orderByRaw($dir)->get()
                    ->map(fn ($r): array => ['dir' => (string) $r->dir, 'count' => (int) $r->total] + (isset($subMusic[(string) $r->dir]) ? ['music' => $subMusic[(string) $r->dir]] : []))->all();
            },
            // Số theo trạng thái tính trong đúng phạm vi đang xem (thư mục, thư mục con, ngày, tìm kiếm), chỉ bỏ lọc trạng thái.
            'counts' => function () use ($folderId, $day, $search, $sub): array {
                $scope = fn (): Builder => $this->filteredQuery($folderId, $day, '', $search, $sub);
                $statusCounts = [];

                foreach (self::STATUS as $key) {
                    $statusCounts[$key] = $scope()->tap(fn ($q) => $this->applyStatus($q, $key))->count();
                }

                return $statusCounts + ['all' => $scope()->count()];
            },
            'days' => fn (): array => $this->filteredQuery($folderId, '', '', '', $sub)->select('batch_date')->distinct()->orderByDesc('batch_date')->limit(120)->pluck('batch_date')
                ->map(fn ($d): string => $d->format('Y-m-d'))->values()->all(),
            'videos' => function () use ($videos, $dups, $names, $info): array {
                $page = $videos();
                $products = AutoProduct::query()->get()->keyBy('code');
                $images = ProductImages::lookup();
                $autoSettings = RiengAutoSettings::get();
                $where = ScheduleState::forVideos($page->getCollection());

                return [
                    'data' => $page->getCollection()->map(fn (AutoVideo $v): array => $this->row($v, $names, $dups()[$v->id] ?? null, $info->product($v, $products, $images))
                        + ['auto' => RiengAutoController::videoAuto($v, $autoSettings), 'schedule_state' => $where[$v->id] ?? null])->values()->all(),
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ];
            },
            // Số video chọn được (chưa đăng) theo bộ lọc hiện tại, mọi trang: chỉ một câu đếm, không tải danh sách.
            'selectable_count' => fn (): int => $this->onlySelectable($filtered())->count(),
            'queue' => fn (): array => $this->queueItems($accountId),
            'scan_sig' => fn (): string => $this->signature(),
            'accounts' => fn (): array => $this->accounts($accountId),
            // Gợi ý hashtag cho hộp thoại đăng hàng loạt (không tính lại khi chỉ tải lại danh sách video).
            'hashtag_suggestions' => fn (): array => HashtagSuggestions::top(),
            'limits' => ['min_lead_minutes' => intdiv(RiengSchedule::MIN_LEAD, 60), 'gap_minutes' => intdiv(app(Planner::class)->gapSeconds(), 60), 'caption_max' => 2200],
            'last_scan_at' => fn (): mixed => Cache::get('fork-rieng:last-scan'),
        ]);
    }

    /** Từ khoá tìm theo tên file (tối đa 100 ký tự). */
    /** Thư mục con đang lọc (chỉ khi đang xem một thư mục): '' = tất cả, ':' = ngay thư mục gốc (tên thư mục Windows không có ':'), còn lại = đường dẫn thư mục con. */
    private function subTerm(Request $request, int $folderId): string
    {
        $sub = $request->query('sub');

        if ($folderId <= 0 || ! is_string($sub) || mb_strlen($sub) > 500) {
            return '';
        }

        return $sub === ':' ? ':' : trim(str_replace(chr(92), '/', $sub), '/');
    }

    private function searchTerm(Request $request): string
    {
        $q = $request->query('q');

        return is_string($q) ? trim(mb_substr($q, 0, 100)) : '';
    }

    /**
     * Video riêng theo bộ lọc của trang (thư mục, ngày, trạng thái, từ khoá tên file).
     *
     * @return Builder<AutoVideo>
     */
    private function filteredQuery(int $folderId, string $day, string $status, string $search, string $sub = ''): Builder
    {
        return AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->whereNull('trashed_at')
            ->when($folderId > 0, fn ($q) => $q->where('meta->folder_id', (string) $folderId))
            // Thư mục con: ':' = chỉ video nằm ngay thư mục gốc; tên thư mục con = video trong nó (kể cả con của nó).
            ->when($sub === ':', fn ($q) => $q->whereRaw(self::REL." not like '%/%'"))
            ->when($sub !== '' && $sub !== ':', fn ($q) => $q->whereRaw(self::REL.' like ?', [addcslashes($sub, '%_'.chr(92)).'/%']))
            ->when($day !== '', fn ($q) => $q->whereDate('batch_date', $day))
            ->when($search !== '', fn ($q) => $q->where('file_name', 'ilike', '%'.addcslashes($search, '%_'.chr(92)).'%'))
            ->tap(fn ($q) => $this->applyStatus($q, $status));
    }

    /**
     * @param  Builder<AutoVideo>  $q
     * @return Builder<AutoVideo>
     */
    private function applySort(Builder $q, string $sort): Builder
    {
        match ($sort) {
            'cu' => $q->orderBy('batch_date')->orderBy('id'),
            'ten' => $q->orderByRaw('lower(file_name) asc')->orderBy('id'),
            // Giờ hẹn gần nhất trước (kể cả bài đã hẹn sẵn trên TikTok); video chưa có giờ hẹn xếp sau, theo thứ tự mới nhất.
            'sap-dang' => $q->orderByRaw('coalesce(scheduled_for, case when posted_at > now() then posted_at end) asc nulls last')
                ->orderByDesc('batch_date')->orderByDesc('id'),
            default => $q->orderByDesc('batch_date')->orderByDesc('id'),
        };

        return $q;
    }

    /**
     * "Chọn tất cả": video chọn được theo bộ lọc hiện tại (mọi trang), tối đa SELECT_ALL_MAX, kèm cờ trùng.
     * Chỉ tính khi anh bấm, không tính mỗi lần trang tự cập nhật.
     */
    public function selectAll(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        $folderId = $request->query('folder');
        $folderId = is_string($folderId) && ctype_digit($folderId) ? (int) $folderId : 0;
        $sub = $this->subTerm($request, $folderId);
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, self::STATUS, true) ? $status : '';
        $day = $request->query('day');
        $day = is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? $day : '';
        $search = $this->searchTerm($request);

        $query = fn (): Builder => $this->onlySelectable($this->filteredQuery($folderId, $day, $status, $search, $sub));
        $rows = $query()->orderByDesc('batch_date')->orderByDesc('id')->limit(self::SELECT_ALL_MAX)->get(['id', 'file_name', 'duration', 'source', 'meta']);
        $dups = (new RiengInfo)->duplicates($rows);
        $total = $query()->count();

        return response()->json([
            'ok' => true,
            'total' => $total,
            'max' => self::SELECT_ALL_MAX,
            'capped' => $total > self::SELECT_ALL_MAX,
            'items' => $rows->map(fn (AutoVideo $v): array => [
                'id' => $v->id, 'file_name' => $v->file_name, 'duration' => $v->duration, 'duplicate' => $dups[$v->id]['text'] ?? null,
            ])->values()->all(),
        ]);
    }

    /**
     * Video chọn được để đăng: còn mới và còn file, hoặc đang lỗi (thử lại được).
     * "Chọn tất cả" không lấy video trùng đang chờ anh (anh tự chọn từng cái nếu muốn đăng).
     */
    private function onlySelectable(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->where(fn ($n) => $n->where('status', AutoVideo::NEW)->whereNull('files_deleted_at')
            ->whereNot(fn ($h) => $h->duplicateHeld()))->orWhere('status', AutoVideo::FAILED));
    }

    /** Dấu hiệu danh sách video riêng đã đổi (số lượng, video mới nhất, lần cập nhật gần nhất): trang so để biết cần tải lại. */
    private function signature(): string
    {
        $q = fn (): Builder => AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->whereNull('trashed_at');

        return $q()->count().'|'.(int) $q()->max('id').'|'.$q()->max('updated_at');
    }

    /** @param  Builder<AutoVideo>  $q */
    private function applyStatus($q, string $status): void
    {
        match ($status) {
            'chua' => $q->newNotHeld(),
            'trung' => $q->duplicateHeld(),
            'hen' => $q->where(fn ($w) => $w->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED])->orWhere(fn ($h) => $h->heldOnTikTok())),
            'dang' => $q->livePosted(),
            'loi' => $q->whereIn('status', [AutoVideo::FAILED, AutoVideo::SKIPPED]),
            default => null,
        };
    }

    /**
     * @param  Collection<int, string>  $names
     * @param  array<string, mixed>|null  $duplicate
     * @param  array<string, mixed>|null  $product
     * @return array<string, mixed>
     */
    private function row(AutoVideo $v, $names, ?array $duplicate = null, ?array $product = null): array
    {
        $held = $v->status === AutoVideo::POSTED && $v->posted_at?->isFuture();
        $tz = RiengScanner::TZ;
        $link = data_get($v->stats, 'link');
        $gone = $v->files_deleted_at !== null;

        return [
            'id' => $v->id,
            'path' => $v->path,
            'file_name' => $v->file_name,
            'folder' => (string) ($names[(int) data_get($v->meta, 'folder_id')] ?? 'Thư mục đã bỏ'),
            'rel_path' => data_get($v->meta, 'rel_path'),
            'file_date' => $v->batch_date?->format('Y-m-d'),
            'file_time' => data_get($v->meta, 'file_mtime'),
            'duration' => $v->duration,
            'status' => $v->effectiveStatus(),
            'gone' => $gone,
            'moved_from' => self::movedFrom($v, $names),
            'channel' => $v->socialAccount ? '@'.($v->socialAccount->username ?: $v->socialAccount->display_name) : null,
            'scheduled_for' => ($held ? $v->posted_at : $v->scheduled_for)?->copy()->timezone($tz)->toIso8601String(),
            'posted_at' => $held ? null : $v->posted_at?->copy()->timezone($tz)->toIso8601String(),
            'tiktok_link' => is_string($link) && preg_match('#^https://#i', $link) === 1 ? $link : null,
            'reason' => $v->skip_reason,
            'caption' => $v->caption,
            'can_retry' => $v->status === AutoVideo::FAILED && app(RetryFailed::class)->refusal($v) === null,
            'selectable' => ($v->status === AutoVideo::NEW && ! $gone) || $v->status === AutoVideo::FAILED,
            'size' => is_numeric($sz = data_get($v->meta, 'kich_thuoc')) ? (int) $sz : null,
            // Anh tự đánh dấu "đã đăng" (không có kênh, không có link).
            'marked_posted' => $v->status === AutoVideo::POSTED && (bool) data_get($v->meta, 'marked_posted'),
            'can_preview' => ! $gone && is_file((string) $v->path),
            'duplicate' => $duplicate,
            // Trùng video đã lên TikTok mà anh chưa cho đăng (khớp bộ lọc "Trùng · chờ anh"); dup_ok = anh đã bấm "Vẫn đăng".
            'dup_held' => $v->status === AutoVideo::NEW && ($duplicate['sent'] ?? false) && ! data_get($v->meta, 'dup_ok'),
            'dup_ok' => (bool) data_get($v->meta, 'dup_ok', false),
            'product' => $product,
            // Bản nhạc đã ghép vào bài đăng (tên file nhạc), để nhìn thẻ là biết video nào có nhạc, nhạc gì.
            'music' => data_get($v->post?->meta, 'fork_music') ?: null,
            // Video này sẽ được ghép nhạc khi đăng (anh chọn riêng, hoặc nằm trong thư mục "ghép nhạc"); music_own = anh đã chọn riêng (true/false), null = theo thư mục.
            'wants_music' => RiengMusic::wants($v),
            'music_own' => is_bool($own = data_get($v->meta, 'music')) ? $own : null,
            // Chỉ số lần đọc gần nhất của video đã đăng.
            'stats' => ($s = (array) data_get($v->stats, 'latest', [])) === [] ? null : [
                'views' => data_get($s, 'views'), 'likes' => data_get($s, 'likes'), 'comments' => data_get($s, 'comments'),
                'shares' => data_get($s, 'shares'), 'saves' => data_get($s, 'saves'), 'collected_at' => data_get($s, 'at'),
            ],
        ];
    }

    /**
     * Kênh dùng được để đăng hàng loạt + sản phẩm có giỏ hàng hợp lệ trên từng kênh.
     *
     * @return list<array<string, mixed>>
     */
    private function accounts(string $accountId): array
    {
        $planner = app(Planner::class);
        $batch = app(RiengBatch::class);
        $autos = AutoAccount::query()->get()->keyBy('social_account_id');

        return $this->tiktokAccounts($accountId)
            ->filter(fn (SocialAccount $a): bool => $autos->has($a->id))
            ->map(function (SocialAccount $a) use ($autos, $planner, $batch): array {
                $auto = $autos[$a->id];
                $why = $planner->ineligible($auto);
                $options = $why === null ? $batch->productOptions((string) $a->id) : [];

                return [
                    'id' => $a->id,
                    'name' => '@'.($a->username ?: $a->display_name),
                    'avatar_url' => $a->avatar_url,
                    'auto_enabled' => (bool) $auto->enabled,
                    'usable' => $why === null && $options !== [],
                    'unusable_reason' => $why !== null ? $why : ($options === [] ? 'chưa có sản phẩm nào gắn giỏ hàng hợp lệ trên kênh này (vào mục Giỏ hàng để chọn)' : null),
                    'ahead_days' => $planner->aheadDays($auto),
                    'products' => $options,
                ];
            })->values()->all();
    }

    // ------------------------------------------------------------------ Thư mục

    public function addFolder(Request $request): RedirectResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['path' => ['required', 'string', 'max:500'], 'name' => ['nullable', 'string', 'max:80']]);

        $raw = trim((string) $data['path'], " \t\n\r\0\x0B\"'");
        $real = $raw !== '' && ! str_contains($raw, "\0") ? realpath($raw) : false;

        if ($real === false || ! is_dir($real)) {
            return back()->with('flash.error', 'Không tìm thấy thư mục này trên máy. Hãy dán đúng đường dẫn đầy đủ, ví dụ D:\Video\Video-cua-toi.');
        }

        $path = rtrim(Paths::slash($real), '/');
        $hub = realpath(app(KhoStore::class)->hub());

        if ($hub !== false && (Paths::isUnder($real, $hub) || Paths::isUnder($hub, $real) || strcasecmp(Paths::slash($real), Paths::slash($hub)) === 0)) {
            return back()->with('flash.error', 'Đây là thư mục của Xưởng Video (hoặc chứa nó). Hãy chọn một thư mục riêng cho video bạn tự làm.');
        }

        foreach (RiengFolder::query()->get() as $f) {
            if (strcasecmp((string) $f->path, $path) === 0) {
                return back()->with('flash.error', 'Thư mục này đã có trong danh sách rồi.');
            }

            if (Paths::isUnder($path, (string) $f->path) || Paths::isUnder((string) $f->path, $path)) {
                return back()->with('flash.error', 'Thư mục này nằm trong (hoặc chứa) một thư mục đã thêm, nên video sẽ bị đếm hai lần. Hãy chọn thư mục khác.');
            }
        }

        RiengFolder::query()->create(['path' => $path, 'name' => filled($data['name'] ?? null) ? trim((string) $data['name']) : null]);
        set_time_limit(300);
        $r = app(RiengScanner::class)->scan();

        return back()->with('flash.success', "Đã thêm thư mục. Tìm thấy {$r['new']} video".($r['waiting'] > 0 ? ", {$r['waiting']} video đang được ghi dở (sẽ tự nhận khi ghi xong)" : '').'.');
    }

    /**
     * Mở hộp chọn thư mục gốc của Windows qua launcher (trình duyệt không trả được đường dẫn thật).
     *
     * Launcher mới: mở hộp chạy nền và trả ngay {pending, id}; trang hỏi kết quả ở pickFolderResult — không giữ
     * tiến trình PHP (chỉ có 2) suốt lúc chủ app chọn. Launcher cũ (chưa có /mo) thì chờ như trước.
     */
    public function pickFolder(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        $last = RiengFolder::query()->orderByDesc('id')->value('path');
        $start = is_string($last) && $last !== '' ? dirname(str_replace('/', '\\', $last)) : '';
        $body = ['tieu_de' => 'Chọn thư mục chứa video của bạn'];

        if ($request->input('muc_dich') === 'nhac') {
            $body['tieu_de'] = 'Chọn thư mục chứa nhạc để ghép vào video';
            $start = '';
        }

        if ($start !== '' && is_dir($start)) {
            $body['bat_dau'] = $start;
        }

        $r = LauncherClient::post('/api/chon-thu-muc/mo', $body, 8);
        $id = is_array($r['data']) ? ($r['data']['id'] ?? null) : null;

        if ($r['ok'] && is_string($id) && $id !== '') {
            return response()->json(['ok' => true, 'pending' => true, 'id' => $id]);
        }

        if (($r['status'] ?? null) === 409) {
            return response()->json(['ok' => false, 'error' => 'Hộp chọn thư mục đang mở sẵn trên máy (xem thanh tác vụ Windows).'], 422);
        }

        if (($r['status'] ?? null) !== 404) {
            return response()->json(['ok' => false, 'error' => self::PICK_FAIL], 422);
        }

        // Launcher cũ: chờ người dùng chọn xong (tối đa ~10 phút).
        set_time_limit(660);

        return $this->pickAnswer(LauncherClient::post('/api/chon-thu-muc', $body, 640));
    }

    /** Hỏi kết quả hộp chọn đã mở bằng pickFolder: {pending:true} khi còn chờ, hoặc kết quả cuối. */
    public function pickFolderResult(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $id = $request->input('id');

        if (! is_string($id) || preg_match('/^[a-z0-9-]{1,64}$/i', $id) !== 1) {
            return response()->json(['ok' => false, 'error' => self::PICK_FAIL], 422);
        }

        $r = LauncherClient::post('/api/chon-thu-muc/ket-qua', ['id' => $id], 5);

        if ($r['ok'] && is_array($r['data']) && ($r['data']['xong'] ?? null) === false) {
            return response()->json(['pending' => true]);
        }

        return $this->pickAnswer($r);
    }

    /** @param  array{ok: bool, error: ?string, data: ?array, status?: int}  $r */
    private function pickAnswer(array $r): JsonResponse
    {
        $data = $r['data'];

        if (! $r['ok'] || ! is_array($data)) {
            return response()->json(['ok' => false, 'error' => self::PICK_FAIL], 422);
        }

        if (($data['huy'] ?? false) === true) {
            return response()->json(['ok' => false, 'cancelled' => true]);
        }

        $path = $data['duong_dan'] ?? null;

        if (($data['ok'] ?? false) !== true || ! is_string($path) || $path === '') {
            return response()->json(['ok' => false, 'error' => self::PICK_FAIL], 422);
        }

        return response()->json(['ok' => true, 'path' => $path, 'name' => basename(str_replace('\\', '/', rtrim($path, '\\/')))]);
    }

    /** Nút "Bỏ khỏi danh sách" trên thẻ "Mất file": bỏ video chưa đăng mà file không còn (không đụng tới file nào). */
    public function forgetVideo(Request $request, AutoVideo $video): RedirectResponse
    {
        $this->authorizeOwner($request);
        abort_unless($video->isRieng() && $video->status === AutoVideo::NEW && ! is_file((string) $video->path), 404);
        RiengScanner::forget($video);

        return back()->with('flash.success', 'Đã bỏ video mất file khỏi danh sách.');
    }

    /** "Đánh dấu đã đăng" hàng loạt: video anh đăng ở chỗ khác. File dời vào "Đã đăng"; mỗi video một kết quả. */
    public function markPosted(Request $request, RiengFiles $files): JsonResponse
    {
        return $this->bulk($request, fn (AutoVideo $v): array => ($why = $files->markPosted($v)) === null
            ? ['ok' => true, 'state' => 'done', 'message' => 'Đã đánh dấu đã đăng']
            : ['ok' => false, 'state' => 'skipped', 'message' => $why]);
    }

    /** Bỏ dấu "đã đăng" đã đánh: file về chỗ cũ, video lại là "Chưa đăng". */
    public function unmarkPosted(Request $request, RiengFiles $files): JsonResponse
    {
        return $this->bulk($request, fn (AutoVideo $v): array => ($why = $files->unmarkPosted($v)) === null
            ? ['ok' => true, 'state' => 'done', 'message' => 'Đã bỏ đánh dấu đã đăng']
            : ['ok' => false, 'state' => 'skipped', 'message' => $why]);
    }

    /**
     * Xoá video riêng: vào thùng rác (file sang _thung-rac), hoặc `permanent` = xoá file ngay (chỉ video chưa xếp lịch).
     * Video đã xếp lịch đi đường xoá sẵn có của PostEdits (có thể là "đang chờ xoá trên TikTok").
     */
    public function deleteVideos(Request $request, PostEdits $edits, RiengFiles $files): JsonResponse
    {
        $permanent = $request->boolean('permanent');

        return $this->bulk($request, function (AutoVideo $v) use ($edits, $files, $permanent): array {
            if ($permanent) {
                if ($v->post_id !== null || ! ($v->status === AutoVideo::NEW || $v->status === AutoVideo::FAILED || ($v->status === AutoVideo::POSTED && data_get($v->meta, 'marked_posted')))) {
                    return ['ok' => false, 'state' => 'skipped', 'message' => 'Video đã xếp lịch: xoá thường trước, không xoá hẳn luôn được'];
                }

                return ($why = $files->deleteNow($v)) === null
                    ? ['ok' => true, 'state' => 'done', 'message' => 'Đã xoá vĩnh viễn']
                    : ['ok' => false, 'state' => 'skipped', 'message' => $why];
            }

            try {
                $r = $edits->remove($v);

                return ['ok' => true, 'state' => (string) ($r['state'] ?? 'done'), 'message' => (string) ($r['message'] ?? '')];
            } catch (RuntimeException $e) {
                return ['ok' => false, 'state' => 'skipped', 'message' => $e->getMessage()];
            }
        });
    }

    /**
     * Chạy `$fn` cho từng video riêng trong `ids`, trả kết quả từng video.
     *
     * @param  callable(AutoVideo): array{ok: bool, state: string, message: string}  $fn
     */
    private function bulk(Request $request, callable $fn): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:1000'], 'ids.*' => ['integer'], 'permanent' => ['sometimes', 'boolean']]);
        $videos = AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->whereNull('trashed_at')->whereIn('id', $data['ids'])->get()->keyBy('id');
        $results = [];

        foreach (array_unique($data['ids']) as $id) {
            $v = $videos[$id] ?? null;
            $results[] = ['id' => (int) $id, ...($v === null ? ['ok' => false, 'state' => 'skipped', 'message' => 'Không tìm thấy video'] : $fn($v))];
        }

        return response()->json([
            'ok' => true,
            'done' => count(array_filter($results, fn (array $r): bool => $r['ok'] && $r['state'] === 'done')),
            'results' => $results,
        ]);
    }

    /** "Đã dời từ ..." trong 3 ngày sau khi app thấy anh dời file sang chỗ khác. */
    private static function movedFrom(AutoVideo $v, $names): ?string
    {
        $m = data_get($v->meta, 'moved_from');

        if (! is_array($m) || ! is_string($m['at'] ?? null) || now()->diffInDays($m['at'], true) > 3) {
            return null;
        }

        $folder = (string) ($names[(int) ($m['folder_id'] ?? 0)] ?? 'thư mục đã bỏ');

        return $folder.' / '.($m['rel_path'] ?? '');
    }

    /** Bỏ thư mục khỏi Kho riêng: chỉ xoá dòng trong app (video chưa đăng của thư mục này cũng bị bỏ khỏi danh sách); KHÔNG xoá file nào. */
    public function removeFolder(Request $request, RiengFolder $folder): RedirectResponse
    {
        $this->authorizeOwner($request);
        $thumbs = app(RiengThumbs::class);

        $folder->videosQuery()->where('status', AutoVideo::NEW)->each(function (AutoVideo $v) use ($thumbs): void {
            $thumbs->forget($v);
            app(RiengCovers::class)->forget((int) $v->id);
            $v->delete();
        });
        $folder->delete();

        return back()->with('flash.success', 'Đã bỏ thư mục khỏi Kho riêng. File video trong thư mục vẫn còn nguyên.');
    }

    /** Đổi tên hiển thị của thư mục (không đổi tên thư mục trên ổ đĩa). Tên trống = dùng tên thư mục thật. */
    public function renameFolder(Request $request, RiengFolder $folder): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:80']]);
        $name = trim((string) ($data['name'] ?? ''));
        $folder->forceFill(['name' => $name !== '' ? $name : null])->save();

        return response()->json(['ok' => true, 'name' => $folder->displayName()]);
    }

    /** Kế hoạch ngày của thư mục, chỉ từ hôm nay trở đi. @return array<string, string> */
    private function currentPlan(RiengFolder $f): array
    {
        $today = CarbonImmutable::now(Planner::zone())->format('Y-m-d');

        return array_filter((array) $f->day_plan, fn ($v, $d): bool => is_string($v) && is_string($d) && $d >= $today, ARRAY_FILTER_USE_BOTH);
    }

    /** @return array{products: list<array{code: string, name: string, waiting: int}>, per_day: ?int} */
    private function planInfo(RiengFolder $f): array
    {
        $waiting = $f->videosQuery()->where('status', AutoVideo::NEW)->whereNull('files_deleted_at')->whereNull('trashed_at')
            ->whereNotNull('product_code')->selectRaw('product_code, count(*) as n')->groupBy('product_code')->pluck('n', 'product_code');
        // Sản phẩm đã chọn cho một ngày vẫn hiện tên dù hết video chờ.
        $planned = array_values($this->currentPlan($f));
        $products = AutoProduct::query()->where('enabled', true)->orderBy('code')->get()
            ->filter(fn (AutoProduct $p): bool => ($waiting[$p->code] ?? 0) > 0 || in_array((string) $p->code, $planned, true))
            ->map(fn (AutoProduct $p): array => ['code' => (string) $p->code, 'name' => (string) ($p->short_name ?: $p->name), 'waiting' => (int) ($waiting[$p->code] ?? 0)])
            ->values()->all();
        $cap = filled($f->social_account_id) ? AutoAccount::query()->where('social_account_id', $f->social_account_id)->value('daily_cap') : null;

        return ['products' => $products, 'per_day' => $cap === null ? null : (int) $cap];
    }

    /** Chọn kênh TikTok đăng cho thư mục gốc (null = chưa chọn: video thư mục này không tự đăng). */
    public function saveChannel(Request $request, RiengFolder $folder): JsonResponse
    {
        $accountId = $this->authorizeOwner($request);
        $data = $request->validate(['social_account_id' => ['present', 'nullable', 'string', 'max:64']]);
        $id = $data['social_account_id'] ?? null;

        if ($id !== null && ! $this->tiktokAccounts($accountId)->contains(fn (SocialAccount $a): bool => (string) $a->id === $id)) {
            return response()->json(['ok' => false, 'error' => 'Kênh này không phải của anh.'], 422);
        }

        $folder->forceFill(['social_account_id' => $id])->save();

        return response()->json(['ok' => true, 'account_id' => $id]);
    }

    /** Lưu kiểu đăng từng ngày: days = {Y-m-d: "mix" | mã sản phẩm}. Ngày đã qua bị bỏ, "mix" = mặc định nên không lưu. */
    public function saveDayPlan(Request $request, RiengFolder $folder): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['days' => ['required', 'array', 'max:60'], 'days.*' => ['required', 'string', 'max:100']]);
        $plan = $this->currentPlan($folder);
        $today = CarbonImmutable::now(Planner::zone())->format('Y-m-d');
        $codes = AutoProduct::query()->where('enabled', true)->pluck('code')->map(fn ($c): string => (string) $c)->all();

        foreach ($data['days'] as $date => $value) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) !== 1 || ! checkdate((int) substr((string) $date, 5, 2), (int) substr((string) $date, 8, 2), (int) substr((string) $date, 0, 4))) {
                return response()->json(['ok' => false, 'error' => 'Ngày không hợp lệ.'], 422);
            }

            if ($value !== 'mix' && ! in_array($value, $codes, true)) {
                return response()->json(['ok' => false, 'error' => 'Sản phẩm này không bật hoặc không có.'], 422);
            }

            if ($date >= $today) {
                $plan[$date] = $value;
            }
        }

        $plan = array_filter($plan, fn (string $v): bool => $v !== 'mix');
        ksort($plan);
        $folder->forceFill(['day_plan' => $plan === [] ? null : $plan])->save();

        return response()->json(['ok' => true, 'day_plan' => $plan]);
    }

    /** Đếm số bài nhạc trong một thư mục (hộp Ghép nhạc hiện "có N bài"). */
    public function countMusic(Request $request, RiengMusic $music): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['dir' => ['required', 'string', 'max:500']]);

        return response()->json(['ok' => true, 'tracks' => count($music->tracks(trim($data['dir'])))]);
    }

    /** Mở thư mục trong File Explorer của máy. */
    public function openFolder(Request $request, RiengFolder $folder): JsonResponse
    {
        $this->authorizeOwner($request);
        $path = str_replace('/', DIRECTORY_SEPARATOR, (string) $folder->path);

        if (! is_dir($path)) {
            return response()->json(['ok' => false, 'error' => 'Không mở được thư mục này (ổ đĩa đang tắt hoặc đã đổi tên?).'], 422);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            // Phải chờ explorer.exe chạy xong (nó chỉ báo Explorer đang chạy mở cửa sổ rồi thoát ngay):
            // nếu chỉ start() thì hết request PHP giết nó trước khi kịp mở. Nó trả mã 1 cả khi mở được: không xét mã.
            (new Process(['explorer.exe', $path]))->setTimeout(15)->run();
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Thêm một video vào thư mục: chép file tải lên vào thư mục (không ghi đè, trùng tên thì thêm " (2)"), rồi quét.
     * Mỗi lần một file để tải được video lớn và hiện tiến độ.
     */
    public function uploadToFolder(Request $request, RiengFolder $folder): JsonResponse
    {
        $this->authorizeOwner($request);
        $request->validate(['file' => ['required', 'file', 'max:1048576']]);
        $file = $request->file('file');
        $dir = str_replace('/', DIRECTORY_SEPARATOR, (string) $folder->path);
        $ext = strtolower((string) $file->getClientOriginalExtension());

        if (! in_array($ext, self::VIDEO_EXT, true)) {
            return response()->json(['ok' => false, 'error' => 'Chỉ nhận video '.implode(', ', array_map(fn ($e) => '.'.$e, self::VIDEO_EXT)).'.'], 422);
        }

        if (! is_dir($dir)) {
            return response()->json(['ok' => false, 'error' => 'Không mở được thư mục này (ổ đĩa đang tắt hoặc đã đổi tên?).'], 422);
        }

        $base = trim((string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', ' ', pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME)), " .\t");
        $base = $base !== '' && ! str_starts_with($base, '_') ? mb_substr($base, 0, 150) : 'video-'.now()->format('Ymd-His');
        $name = $base.'.'.$ext;

        for ($i = 2; file_exists($dir.DIRECTORY_SEPARATOR.$name); $i++) {
            $name = "{$base} ({$i}).{$ext}";
        }

        set_time_limit(300);
        $file->move($dir, $name);
        app(RiengScanner::class)->scan();

        return response()->json(['ok' => true, 'name' => $name]);
    }

    public function scan(Request $request): RedirectResponse
    {
        $this->authorizeOwner($request);
        set_time_limit(300);
        $r = app(RiengScanner::class)->scan();

        if ($r['busy'] > 0) {
            return back()->with('flash.success', 'App đang quét Kho riêng rồi, vài giây nữa danh sách sẽ tự cập nhật.');
        }

        Cache::forever('fork-rieng:last-scan', now()->toIso8601String());

        $parts = ["{$r['new']} video mới"];
        $r['waiting'] > 0 && $parts[] = "{$r['waiting']} đang được ghi dở";
        $r['duplicate'] > 0 && $parts[] = "{$r['duplicate']} trùng video đã có (đã đánh dấu)";
        $r['gone'] > 0 && $parts[] = "{$r['gone']} không còn file";
        $r['folders_missing'] > 0 && $parts[] = "{$r['folders_missing']} thư mục không mở được";

        return back()->with('flash.success', 'Đã quét Kho riêng: '.implode(', ', $parts).'.');
    }

    /**
     * Quét nhanh cho trang đang mở (trang gọi mỗi ~10 giây): tối đa một lượt quét thật mỗi ~8 giây trên toàn app (khoá bộ nhớ đệm),
     * lần gọi dày hơn chỉ trả dấu hiệu danh sách hiện tại. Không bao giờ ngủ chờ.
     */
    public function quickScan(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $scanned = false;
        $new = 0;

        if (Cache::add('fork-rieng:quick', 1, self::QUICK_SECONDS)) {
            set_time_limit(120);
            $r = app(RiengScanner::class)->scan();
            $scanned = $r['busy'] === 0;
            $new = $r['new'];

            if ($scanned) {
                Cache::forever('fork-rieng:last-scan', now()->toIso8601String());
            }
        }

        return response()->json([
            'ok' => true,
            'scanned' => $scanned,
            'new' => $new,
            'total' => AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->count(),
            'sig' => $this->signature(),
        ]);
    }

    // ------------------------------------------------------------------ Giỏ chờ đăng

    /** @return list<array{id: int, file_name: string, duration: ?float, duplicate: ?string}> */
    private function queueItems(string $owner): array
    {
        $ids = RiengQueueItem::idsFor($owner);

        if ($ids === []) {
            return [];
        }

        $videos = AutoVideo::query()->whereIn('id', $ids)->get(['id', 'file_name', 'duration', 'source', 'meta'])->keyBy('id');
        $dups = (new RiengInfo)->duplicates($videos);

        return array_values(array_filter(array_map(
            fn (int $id): ?array => isset($videos[$id])
                ? ['id' => $id, 'file_name' => $videos[$id]->file_name, 'duration' => $videos[$id]->duration, 'duplicate' => $dups[$id]['text'] ?? null]
                : null,
            $ids,
        )));
    }

    public function queueAdd(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $in = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:1000'], 'ids.*' => ['integer']]);

        $ok = $this->onlySelectable(AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->whereIn('id', $in['ids']))->pluck('id');

        foreach ($ok as $id) {
            RiengQueueItem::query()->firstOrCreate(['owner' => $owner, 'auto_video_id' => (int) $id]);
        }

        return response()->json(['ok' => true, 'added' => $ok->count(), 'queue' => $this->queueItems($owner)]);
    }

    public function queueRemove(Request $request): JsonResponse
    {
        $owner = $this->authorizeOwner($request);
        $in = $request->validate(['ids' => ['sometimes', 'array', 'max:1000'], 'ids.*' => ['integer'], 'all' => ['sometimes', 'boolean']]);

        RiengQueueItem::query()->where('owner', $owner)
            ->when(! ($in['all'] ?? false), fn ($q) => $q->whereIn('auto_video_id', $in['ids'] ?? []))
            ->delete();

        return response()->json(['ok' => true, 'queue' => $this->queueItems($owner)]);
    }

    // ------------------------------------------------------------------ File

    public function thumb(Request $request, AutoVideo $video): BinaryFileResponse|SymfonyResponse
    {
        $this->authorizeOwner($request);
        abort_unless($video->isRieng(), SymfonyResponse::HTTP_NOT_FOUND);

        $file = app(RiengThumbs::class)->get($video);
        abort_if($file === null, SymfonyResponse::HTTP_NOT_FOUND);

        return response()->file($file, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    /** Đường dẫn thật của mp4 riêng nếu nó nằm dưới một thư mục Kho riêng đã đăng ký; không thì null. */
    public static function safeVideoPath(AutoVideo $video): ?string
    {
        $file = $video->files_deleted_at === null ? realpath((string) $video->path) : false;

        if ($file === false || ! RiengReady::isVideoName($file) || ! is_file($file)) {
            return null;
        }

        foreach (RiengFolder::query()->get() as $f) {
            $root = realpath((string) $f->path);

            if ($root !== false && Paths::isUnder($file, $root)) {
                return $file;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ Ảnh bìa (chọn trong hộp thoại đăng hàng loạt)

    /** Tải một ảnh bìa lên chỗ tạm. Cùng giới hạn với ảnh bìa sản phẩm (jpg/png/webp, tối đa 5 MB). */
    public function coverUpload(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $request->validate(['image' => ['required', 'file', 'max:'.(CoverStore::MAX_BYTES / 1024), 'mimes:jpg,jpeg,png,webp']], [
            'image.required' => 'Hãy chọn một ảnh.',
            'image.max' => 'Ảnh lớn hơn 5 MB.',
            'image.mimes' => 'Chỉ nhận ảnh jpg, png hoặc webp.',
            'image.file' => 'Không đọc được file ảnh.',
        ]);

        try {
            $token = app(RiengCovers::class)->stageUpload($request->file('image'));
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        // Ảnh chọn riêng cho một video: nhớ ngay để lần sau mở lại vẫn còn.
        $videoId = (int) $request->input('video_id', 0);

        if ($videoId > 0 && AutoVideo::query()->whereKey($videoId)->where('source', AutoVideo::SOURCE_RIENG)->exists()) {
            app(RiengCoverMemory::class)->rememberVideo($videoId, $token);
        }

        return response()->json(['ok' => true, 'token' => $token, 'url' => '/auto/kho/rieng/anh-bia/tam/'.$token]);
    }

    /** Lấy một khung hình của video (giây `t`) làm ảnh bìa, nguyên độ phân giải. */
    public function coverFrame(Request $request, AutoVideo $video): JsonResponse
    {
        $this->authorizeOwner($request);
        // Video riêng, hoặc video AI đang xếp lịch (sửa ảnh bìa trong khung xem video): cần file trên máy.
        abort_unless($video->isRieng() || ($video->post_id !== null && $video->files_deleted_at === null), SymfonyResponse::HTTP_NOT_FOUND);
        $data = $request->validate(['t' => ['required', 'numeric', 'min:0', 'max:86400']]);

        try {
            $token = app(RiengCovers::class)->stageFrame($video, (float) $data['t']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        if ($video->isRieng()) {
            app(RiengCoverMemory::class)->rememberVideo((int) $video->id, $token);
        }

        return response()->json(['ok' => true, 'token' => $token, 'url' => '/auto/kho/rieng/anh-bia/tam/'.$token]);
    }

    /** Ảnh bìa đã nhớ cho lượt đăng sắp mở: cách chọn bìa theo kênh + sản phẩm (hoặc kênh) và ảnh riêng của từng video. */
    public function coverRecall(Request $request): JsonResponse
    {
        $accountId = $this->authorizeOwner($request);
        $data = $request->validate([
            'social_account_id' => ['required', 'string'],
            'product_code' => ['nullable', 'string', 'max:100'],
            'quy_cach' => ['nullable', 'string', 'max:100'],
            'ids' => ['nullable', 'array', 'max:200'],
            'ids.*' => ['integer'],
        ]);
        $this->findAccount($accountId, (string) $data['social_account_id']);

        return response()->json(app(RiengCoverMemory::class)->recall(
            (string) $data['social_account_id'],
            (string) ($data['product_code'] ?? ''),
            filled($data['quy_cach'] ?? null) ? (string) $data['quy_cach'] : null,
            array_map('intval', (array) ($data['ids'] ?? [])),
        ));
    }

    /** Bỏ ảnh bìa đã nhớ của một video (chủ app chọn lại bìa mặc định). */
    public function coverForget(Request $request, AutoVideo $video): JsonResponse
    {
        $this->authorizeOwner($request);
        abort_unless($video->isRieng(), SymfonyResponse::HTTP_NOT_FOUND);
        app(RiengCoverMemory::class)->forgetVideo((int) $video->id);

        return response()->json(['ok' => true]);
    }

    public function coverTemp(Request $request, string $token): BinaryFileResponse|SymfonyResponse
    {
        $this->authorizeOwner($request);
        $path = app(RiengCovers::class)->tmpPath($token);
        abort_if($path === null, SymfonyResponse::HTTP_NOT_FOUND);

        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    // ------------------------------------------------------------------ Đăng hàng loạt

    public function batchPreview(Request $request): JsonResponse
    {
        return $this->batch($request, false);
    }

    public function batchCommit(Request $request): JsonResponse
    {
        return $this->batch($request, true);
    }

    /** Đề xuất giờ đăng cho từng video (giờ đã sửa tay thì giữ và kiểm). Không ghi gì. */
    public function batchPropose(Request $request): JsonResponse
    {
        $accountId = $this->authorizeOwner($request);
        $in = $request->validate([
            'social_account_id' => ['required', 'string'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['required', 'integer'],
            'items.*.at' => ['nullable', 'string', 'max:40'],
            // Để giờ xen kẽ sản phẩm ở bước đề xuất khớp lúc đăng: sản phẩm chung / riêng từng video và lựa chọn trộn.
            'product_code' => ['nullable', 'string', 'max:100'],
            'items.*.product' => ['nullable', 'string', 'max:220'],
            'mix' => ['nullable', 'boolean'],
        ]);
        $this->findAccount($accountId, (string) $in['social_account_id']);

        return response()->json(app(RiengBatch::class)->propose($in));
    }

    private function batch(Request $request, bool $commit): JsonResponse
    {
        $accountId = $this->authorizeOwner($request);
        set_time_limit(300);

        $in = $request->validate([
            'social_account_id' => ['required', 'string'],
            'product_code' => ['required', 'string', 'max:100'],
            'quy_cach' => ['nullable', 'string', 'max:100'],
            'caption' => ['nullable', 'string', 'max:5000'],
            'hashtags' => ['nullable'],
            'mode' => ['sometimes', 'in:auto,manual'],
            'accept_warnings' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['required', 'integer'],
            'items.*.at' => ['nullable', 'string', 'max:40'],
            'items.*.caption' => ['nullable', 'string', 'max:5000'],
            'items.*.hashtags' => ['nullable'],
            'cover_mode' => ['sometimes', 'in:product,upload,frame'],
            'cover_token' => ['nullable', 'string', 'max:60'],
            'items.*.cover_token' => ['nullable', 'string', 'max:60'],
            // sản phẩm chọn riêng cho một video: "mã|quy cách"
            'items.*.product' => ['nullable', 'string', 'max:220'],
            // Trộn xen kẽ sản phẩm khi tự xếp giờ (null = theo cài đặt kênh).
            'mix' => ['nullable', 'boolean'],
            // Nhạc: không gửi = theo thư mục; none = không ghép; random = bốc từ thư mục nhạc (items.*.music = bài chọn riêng, đường dẫn tương đối).
            'music' => ['nullable', 'array'],
            'music.kind' => ['required_with:music', 'in:none,random,folder'],
            'music.dir' => ['nullable', 'string', 'max:500'],
            'music.mode' => ['nullable', 'in:replace,mix'],
            'music.gain_db' => ['nullable', 'integer', 'between:-40,0'],
            'music.seed' => ['nullable', 'integer'],
            'items.*.music' => ['nullable', 'string', 'max:500'],
        ]);

        $this->findAccount($accountId, (string) $in['social_account_id']);
        $batch = app(RiengBatch::class);

        $result = $commit
            ? $batch->commit($in, (bool) ($in['accept_warnings'] ?? false))
            : $batch->preview($in);

        return response()->json($result);
    }
}
