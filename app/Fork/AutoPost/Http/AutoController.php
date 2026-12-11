<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Http;

use App\Enums\Post\Status as PostStatus;
use App\Fork\AutoPost\Hub\GuDemand;
use App\Fork\AutoPost\Hub\HubApi;
use App\Fork\AutoPost\Hub\HubGu;
use App\Fork\AutoPost\Media\ProductImageLookup;
use App\Fork\AutoPost\Media\ProductImages;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\AutoPost\Onboarding;
use App\Fork\AutoPost\Scheduling\FailedPosts;
use App\Fork\AutoPost\Scheduling\FutureUploads;
use App\Fork\AutoPost\Scheduling\Planner;
use App\Models\Post;
use App\Fork\AutoPost\Scheduling\PlanPreview;
use App\Fork\AutoPost\Scheduling\ProductMix;
use App\Fork\AutoPost\Scheduling\Reschedules;
use App\Fork\AutoPost\Scheduling\ResultWatcher;
use App\Fork\AutoPost\Scheduling\RetryFailed;
use App\Fork\AutoPost\Shop\CartRules;
use App\Fork\AutoPost\Shop\ChannelProductOptions;
use App\Fork\AutoPost\Shop\ShopSync;
use App\Fork\AutoPost\Stats\Insights;
use App\Fork\AutoPost\VideoLibrary;
use App\Fork\Chrome\ChromeJobs;
use App\Fork\Chrome\DirectWindow;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Fork\Chrome\Models\ChromeClient;
use App\Fork\Notify\Telegram;
use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Trang "Tự động đăng": kho video, tài khoản, hàng chờ, số liệu và đề xuất giờ đăng.
 */
final class AutoController extends Controller
{
    use ScopesToOwner;

    public function index(Request $request): Response
    {
        $accountId = $this->authorizeOwner($request);
        $accounts = $this->tiktokAccounts($accountId);
        $insights = app(Insights::class);

        $autoAccounts = AutoAccount::query()->whereIn('social_account_id', $accounts->pluck('id'))->get()->keyBy('social_account_id');
        $chromeRows = ChromeAccount::query()->whereIn('social_account_id', $accounts->pluck('id'))->get()->keyBy('social_account_id');
        $chrome = $chromeRows->map(fn (ChromeAccount $c): bool => (bool) $c->enabled);

        // Mỗi prop nặng nằm trong một closure: Inertia chỉ chạy closure của prop được xin (partial reload của các bàn
        // trong Khu Tự Trị); tải trang đầy đủ vẫn chạy hết. Phần dùng chung giữa các prop tính một lần (memo).
        $memo = [];
        $once = function (string $key, callable $make) use (&$memo): mixed {
            if (! array_key_exists($key, $memo)) {
                $memo[$key] = $make();
            }

            return $memo[$key];
        };

        $ids = fn (): array => $accounts->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $images = fn (): ProductImageLookup => $once('images', fn (): ProductImageLookup => ProductImages::lookup($ids()));

        $rows = fn (): array => $once('rows', function () use ($accounts, $autoAccounts, $chromeRows, $insights): array {
            $chrome = $chromeRows->map(fn (ChromeAccount $c): bool => (bool) $c->enabled);
            $shopCounts = ShopProduct::query()->whereIn('social_account_id', $accounts->pluck('id'))->where('missing', false)->where('hidden', false)
                ->select('social_account_id', DB::raw('count(*) as total'))->groupBy('social_account_id')->pluck('total', 'social_account_id');
            $linkCounts = ProductLink::query()->whereIn('social_account_id', $accounts->pluck('id'))
                ->select('social_account_id', DB::raw('count(*) as total'))->groupBy('social_account_id')->pluck('total', 'social_account_id');
            $sync = app(ShopSync::class);
            $guCatalog = app(HubGu::class)->catalog();
            $guOptions = array_values(array_map(fn (array $g): array => ['id' => (string) ($g['id'] ?? ''), 'name' => (string) ($g['ten'] ?? $g['id'] ?? '')], array_filter($guCatalog['goi'], fn (array $g): bool => filled($g['id'] ?? null))));

            $hubOptions = ChannelProductOptions::forAccounts($accounts->pluck('id')->map(fn ($id): string => (string) $id)->all());

            return $accounts->map(function (SocialAccount $a) use ($autoAccounts, $chrome, $insights, $shopCounts, $linkCounts, $sync, $hubOptions, $guOptions, $guCatalog): array {
                $auto = $autoAccounts[$a->id] ?? null;
                $rec = $auto ? $insights->recommendHours($auto) : null;
                $status = $sync->status($auto);

                return [
                    'cart' => [
                        'sync_state' => $status['state'],
                        'synced_at' => $status['synced_at'],
                        'products_count' => (int) ($shopCounts[$a->id] ?? 0),
                        'linked_count' => (int) ($linkCounts[$a->id] ?? 0),
                    ],
                    'id' => $a->id,
                    'username' => $a->username,
                    'display_name' => $a->display_name,
                    'timezone' => Planner::zone()->getName(),
                    'avatar_url' => $a->avatar_url,
                    'chrome_enabled' => (bool) ($chrome[$a->id] ?? false),
                    'enabled' => (bool) ($auto?->enabled ?? false),
                    'daily_cap' => (int) ($auto?->daily_cap ?? 8),
                    'schedule_ahead_days' => (int) ($auto?->schedule_ahead_days ?? config('fork.auto.default_schedule_ahead_days', 3)),
                    'window_start' => (int) ($auto?->window_start ?? 6),
                    'window_end' => (int) ($auto?->window_end ?? 23),
                    'mode' => (string) ($auto?->mode ?? AutoAccount::EXPLORE),
                    'video_source' => $auto?->videoSource() ?? AutoAccount::SOURCE_BOTH,
                    'mix_products' => (bool) ($auto?->mix_products ?? false),
                    'product_options' => $hubOptions[(string) $a->id] ?? [],
                    'product_codes' => is_array($auto?->product_codes) && $auto->product_codes !== [] ? array_values(array_map('strval', $auto->product_codes)) : null,
                    'gu_codes' => is_array($auto?->gu_codes) && $auto->gu_codes !== [] ? array_values(array_map('strval', $auto->gu_codes)) : null,
                    'gu_options' => $guOptions,
                    'gu_default' => $guCatalog['mac_dinh'],
                    'preferred_hours' => array_values((array) ($auto?->preferred_hours ?? [])),
                    'explore_ratio' => (float) ($auto?->explore_ratio ?? 0.2),
                    'paused_reason' => $auto?->paused_reason,
                    'recommendation' => $rec,
                ];
            })->values()->all();
        });

        $stock = fn (): array => $once('stock', function () use ($rows): array {
            $dailyCap = collect($rows())->where('enabled', true)->sum('daily_cap');
            // Chỉ đếm video thật sự giữ chỗ được (cùng bộ lọc với reserveNext và cảnh báo sắp hết kho).
            $newTotal = AutoVideo::query()
                ->eligibleNew()
                ->whereIn('product_code', AutoProduct::query()->where('enabled', true)->select('code'))
                ->count();
            // Video hub đã xếp lịch/giữ chỗ nhưng chưa đăng: vẫn là "hàng trong kho" chờ đến giờ.
            $scheduledTotal = AutoVideo::query()
                ->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED])
                ->whereNotNull('hub_id')
                ->whereIn('product_code', AutoProduct::query()->where('enabled', true)->select('code'))
                ->count();
            $pool = $newTotal + $scheduledTotal;

            // Cùng cách đếm với tab "Chờ đăng" của Kho: video chờ nhiều hơn video đăng được thì phần chênh đang bị chặn (xem lý do ở Kho).
            $waitingTotal = AutoVideo::query()->notRieng()->whereNull('trashed_at')->where('source', '!=', 'ra')->where('status', AutoVideo::NEW)->count();

            // Kho và số ngày còn đủ theo từng gu: tồn (new + giữ chỗ/hẹn giờ chưa đăng) chia cho nhu cầu/ngày của các kênh.
            $catalog = app(HubGu::class)->catalog();
            $names = collect($catalog['goi'])->pluck('ten', 'id');
            $guNew = app(GuDemand::class)->newByGu($catalog['mac_dinh']);
            $byGu = collect(GuDemand::byGu(app(GuDemand::class)->compute()))->map(function (array $g, string $id) use ($names, $guNew): array {
                return [
                    'gu' => $id,
                    'name' => (string) ($names[$id] ?? $id),
                    'new' => (int) ($guNew[$id] ?? 0),
                    'stock' => $g['ton'],
                    'daily' => round($g['daily'], 1),
                    'days_left' => $g['daily'] > 0 ? round($g['ton'] / $g['daily'], 1) : null,
                ];
            })->sortBy('gu')->values()->all();

            // Video còn chờ nhưng gu không còn trong danh sách gói của hub (chỉ báo khi hub trả được danh sách).
            $guIds = $names->keys()->map(fn ($k): string => (string) $k)->all();
            $guOrphans = $guIds === [] ? 0 : collect($guNew)->reject(fn ($n, $id): bool => in_array((string) $id, $guIds, true))->sum();

            return [
                'new_total' => $newTotal,
                'scheduled_total' => $scheduledTotal,
                'waiting_total' => $waitingTotal,
                'blocked_total' => max(0, $waitingTotal - $newTotal),
                'by_gu' => $byGu,
                'gu_orphans' => (int) $guOrphans,
                'daily_cap' => (int) $dailyCap,
                'days_left' => $dailyCap > 0 ? round($pool / $dailyCap, 1) : null,
                'low' => $dailyCap > 0 ? $pool < $dailyCap : $pool === 0,
                // Số liệu đọc trực tiếp từ DB lúc này; trang tự làm mới mỗi 30 giây.
                'updated_at' => now()->toIso8601String(),
                'last_ingest_at' => Cache::get(VideoLibrary::LAST_INGEST_CACHE_KEY),
            ];
        });

        // Bài hẹn giờ mà Chrome báo lỗi (hết hàng, sai tài khoản...) hoặc đã chốt lỗi, trong 3 ngày gần đây.
        $failedPosts = fn (): array => $once('failed_posts', fn (): array => app(FailedPosts::class)->forAccounts($accounts, $images()));

        return Inertia::render('fork/Auto', [
            'products' => fn (): array => $this->productRows($images()->byCode()),
            'stock' => $stock,
            'accounts' => $rows,
            'health' => fn (): array => $this->health($accounts, $chromeRows),
            'hub' => Inertia::defer(fn (): array => $this->hubStatus()),
            'lich' => fn (): array => $this->lich($accounts, $autoAccounts, $images(), $failedPosts()),
            'direct_window' => DirectWindow::get(),
            'upcoming' => fn (): array => $this->upcoming($accounts),
            'recent' => fn (): array => $this->recent($accounts, $images()),
            'failed_recent' => fn (): array => $this->failedRecent($accounts, $images()),
            'failed_posts' => $failedPosts,
            'trend' => fn (): array => $this->trend($accounts),
            // Thẻ "Bắt đầu" hỏi hub (có thể chậm vài giây) nên tải sau, cùng nhóm với hub.
            'onboarding' => Inertia::defer(fn (): ?array => app(Onboarding::class)->forAccounts($ids())),
            'insights' => fn (): array => $insights->breakdowns(),
            'hasWorkspace' => (bool) $request->user()?->current_workspace_id,
        ]);
    }

    public function updateAccount(Request $request, string $socialAccount): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'daily_cap' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'schedule_ahead_days' => ['sometimes', 'integer', 'min:1', 'max:9'],
            'window_start' => ['sometimes', 'integer', 'min:0', 'max:23'],
            'window_end' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'mode' => ['sometimes', 'in:explore,optimized'],
            'explore_ratio' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'video_source' => ['sometimes', 'in:'.implode(',', AutoAccount::SOURCES)],
            'mix_products' => ['sometimes', 'boolean'],
            'product_codes' => ['sometimes', 'nullable', 'array', 'max:200'],
            'product_codes.*' => ['string', 'max:64'],
            'gu_codes' => ['sometimes', 'nullable', 'array', 'max:50'],
            'gu_codes.*' => ['string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
        ]);

        if (array_key_exists('product_codes', $data)) {
            // Rỗng = đăng mọi sản phẩm. Chỉ nhận mã sản phẩm hub có thật.
            $codes = array_values(array_unique(array_intersect((array) $data['product_codes'], AutoProduct::query()->pluck('code')->map(fn ($c): string => (string) $c)->all())));
            $data['product_codes'] = $codes === [] ? null : $codes;
        }

        $auto = AutoAccount::query()->find($account->id);

        if (array_key_exists('gu_codes', $data)) {
            // Rỗng = gu mặc định của hub. Không đối chiếu với danh sách hub (hub có thể đang tắt). Đổi gu thì ghi lại lúc đổi;
            // bài đã giữ chỗ/hẹn giờ không bị đụng tới.
            $guCodes = array_values(array_unique((array) $data['gu_codes']));
            $data['gu_codes'] = $guCodes === [] ? null : $guCodes;

            if ($data['gu_codes'] !== ($auto?->gu_codes ?: null)) {
                $data['gu_changed_at'] = now();
            }
        }

        $start = (int) ($data['window_start'] ?? $auto?->window_start ?? 6);
        $end = (int) ($data['window_end'] ?? $auto?->window_end ?? 23);

        if ($end <= $start) {
            return back()->with('flash.error', 'Giờ kết thúc phải lớn hơn giờ bắt đầu.');
        }

        if (($data['enabled'] ?? false) === true) {
            $data['paused_reason'] = null;
        }

        $wasEnabled = (bool) $auto?->enabled;
        AutoAccount::query()->updateOrCreate(['social_account_id' => $account->id], $data);

        if ($wasEnabled && ($data['enabled'] ?? true) === false) {
            FutureUploads::warn((string) $account->id, 'kênh đã tắt tự động đăng');
        }

        // Vừa bật "Tự trộn xen kẽ sản phẩm": trộn ngay các bài đang chờ gửi lên TikTok.
        if (($data['mix_products'] ?? null) === true && ! (bool) $auto?->mix_products) {
            try {
                $moved = app(ProductMix::class)->apply(AutoAccount::query()->findOrFail($account->id))['moved'];

                if ($moved > 0) {
                    return back()->with('flash.success', 'Đã lưu. Đã trộn xen kẽ sản phẩm cho '.$moved.' bài chưa gửi lên TikTok.');
                }
            } catch (Throwable $e) {
                return back()->with('flash.success', 'Đã lưu. Chưa trộn được lúc này ('.$e->getMessage().') — app sẽ tự trộn ở lượt xếp lịch sau.');
            }
        }

        return back()->with('flash.success', 'Đã lưu cài đặt tự động đăng.');
    }

    /**
     * "Xếp lịch ngay": chạy đúng như `php artisan fork:auto-plan` nhưng chỉ cho các kênh của chủ tài khoản này.
     * Planner vẫn tuân theo mọi luật thường (khung giờ, hạn mức, giỏ hàng, chỉ tạo bài trong vài tiếng tới).
     */
    public function planNow(Request $request): RedirectResponse
    {
        $accounts = $this->tiktokAccounts($this->authorizeOwner($request));
        $ids = $accounts->pluck('id')->map(fn ($id): string => (string) $id)->all();

        app(ResultWatcher::class)->sync();
        $report = app(Planner::class)->planAll(null, $ids);

        if ($report === []) {
            return back()->with('flash.error', 'Chưa có kênh nào bật tự động đăng để xếp lịch.');
        }

        $created = (int) collect($report)->sum('created');
        $lines = collect($report)->map(function (array $row, string $id) use ($accounts): string {
            $name = '@'.($accounts->firstWhere('id', $id)?->username ?? $id);

            return $name.': tạo '.$row['created'].' bài'.($row['failed'] > 0 ? ', lỗi '.$row['failed'] : '').($row['skipped'] ? ' ('.$row['skipped'].')' : '');
        })->implode('; ');

        return back()->with($created > 0 ? 'flash.success' : 'flash.error', ($created > 0 ? 'Đã xếp lịch xong. ' : 'Chưa tạo thêm bài nào. ').$lines.'.');
    }

    /** "Ẩn hướng dẫn": không hiện thẻ "Bắt đầu" nữa. */
    /** "Khung giờ đăng thẳng": trong khung tới giờ Chrome đăng ngay, ngoài khung hẹn trước lên TikTok như cũ. */
    public function saveDirectWindow(Request $request): RedirectResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i', 'after:start'],
            'days' => ['present', 'array'],
            'days.*' => ['integer', 'between:1,7'],
            'off_channels' => ['present', 'array'],
            'off_channels.*' => ['string', 'max:64'],
        ], [
            'end.after' => 'Giờ kết thúc phải sau giờ bắt đầu.',
        ]);

        if ($data['enabled'] && $data['days'] === []) {
            return back()->with('flash.error', 'Chọn ít nhất một ngày trong tuần cho khung đăng thẳng.');
        }

        $s = DirectWindow::save($data);

        return back()->with('flash.success', $s['enabled']
            ? "Đã bật đăng thẳng {$s['start']}–{$s['end']}: bài trong khung giữ trong app tới giờ rồi Chrome đăng ngay."
            : 'Đã tắt đăng thẳng: mọi bài lại được hẹn trước lên TikTok như cũ.');
    }

    public function hideOnboarding(Request $request): RedirectResponse
    {
        $this->authorizeOwner($request);
        Onboarding::hide();

        return back()->with('flash.success', 'Đã ẩn hướng dẫn bắt đầu.');
    }

    /**
     * "Thử lại" bài lỗi: video về kho để lần xếp lịch sau đăng lại. Chỉ khi chắc chắn chưa có gì lên TikTok
     * (xem RetryFailed), còn nghi ngờ thì từ chối kèm lý do.
     */
    public function retryVideo(Request $request, AutoVideo $video): RedirectResponse
    {
        $accounts = $this->tiktokAccounts($this->authorizeOwner($request));

        abort_if($video->social_account_id !== null && ! $accounts->contains('id', $video->social_account_id), 404);

        // "da_kiem_tra": chủ app đã mở TikTok Studio và xác nhận bài "chưa rõ" thật sự CHƯA lên.
        $refusal = app(RetryFailed::class)->retry($video, $request->boolean('da_kiem_tra'));

        if ($refusal !== null) {
            return back()->with('flash.error', $refusal);
        }

        return back()->with('flash.success', 'Đã đưa video về kho. App sẽ xếp lịch đăng lại ở lượt kế tiếp (hoặc bấm "Xếp lịch ngay").');
    }

    /**
     * "Đăng lại" bài hẹn giờ mà Chrome báo lỗi: giao lượt mới cho Chrome. Chỉ khi lượt cũ chắc chắn chưa gửi gì lên TikTok
     * (xem FailedPosts::retryJob), còn nghi ngờ thì từ chối kèm lý do.
     */
    public function retryPost(Request $request, AutoVideo $video): RedirectResponse
    {
        $accounts = $this->tiktokAccounts($this->authorizeOwner($request));

        abort_if($video->social_account_id === null || ! $accounts->contains('id', $video->social_account_id), 404);

        $before = $video->post_id !== null ? Post::query()->find($video->post_id)?->scheduled_at : null;
        $r = app(FailedPosts::class)->retryOrQueue($video);

        if ($r['error'] !== null) {
            return back()->with('flash.error', $r['error']);
        }

        // Giờ cũ đã qua/quá gần: app tự dời sang giờ gần nhất còn trống, nói rõ giờ mới.
        if ($before !== null && $r['at'] !== null && ! $before->equalTo($r['at'])) {
            return back()->with('flash.success', 'Đã hẹn lại lúc '.CarbonImmutable::instance($r['at'])->setTimezone(Planner::zone())->format('H:i d/m').'. '.($r['queued']
                ? 'Kênh đang bận bài khác, app tự giao cho Chrome ngay khi kênh rảnh.'
                : 'Đã giao cho Chrome.'));
        }

        return back()->with('flash.success', $r['queued']
            ? 'Đã xếp hàng đăng lại. Kênh đang bận bài khác, app tự giao bài này cho Chrome ngay khi kênh rảnh.'
            : 'Đã giao lại cho Chrome. Nếu vẫn lỗi, app sẽ báo lại lý do.');
    }

    /** "Đã giải quyết": ẩn bài lỗi khỏi khối "Bài không đăng được" (anh đã tự xử lý). */
    public function resolveFailure(Request $request, AutoVideo $video): RedirectResponse
    {
        $accounts = $this->tiktokAccounts($this->authorizeOwner($request));

        abort_if($video->social_account_id === null || ! $accounts->contains('id', $video->social_account_id), 404);

        app(FailedPosts::class)->resolve($video);

        return back()->with('flash.success', 'Đã ẩn bài lỗi này khỏi danh sách.');
    }

    public function pause(Request $request, string $socialAccount): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);

        AutoAccount::query()->updateOrCreate(
            ['social_account_id' => $account->id],
            ['enabled' => false, 'paused_reason' => 'Tạm dừng thủ công'],
        );
        FutureUploads::warn((string) $account->id, 'kênh bị tạm dừng thủ công');

        return back()->with('flash.success', 'Đã tạm dừng tự động đăng cho @'.$account->username.'.');
    }

    public function applyHours(Request $request, string $socialAccount): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);
        $auto = AutoAccount::query()->find($account->id);

        if (! $auto) {
            return back()->with('flash.error', 'Chưa có dữ liệu để đề xuất giờ đăng.');
        }

        $rec = app(Insights::class)->recommendHours($auto);

        if ($rec['hours'] === null) {
            return back()->with('flash.error', (string) $rec['reason']);
        }

        $hours = collect($rec['hours'])->pluck('hour')->map(fn ($h): int => (int) $h)->sort()->values()->all();

        $auto->update(['mode' => AutoAccount::OPTIMIZED, 'preferred_hours' => $hours]);

        return back()->with('flash.success', 'Đã áp dụng khung giờ đề xuất: '.implode(', ', array_map(fn (int $h): string => $h.'h', $hours)).'.');
    }

    public function updateProduct(Request $request, string $code): RedirectResponse
    {
        $this->authorizeOwner($request);

        $product = AutoProduct::query()->findOrFail($code);

        // Sản phẩm giỏ hàng không còn nhập tay ở đây: chọn theo từng kênh (xem saveLink).
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('enabled', $data)) {
            // Chủ app tắt = "user"; bật lại thì xoá lý do (đồng bộ hub sẽ không tự bật/tắt sản phẩm này nữa).
            $data['disabled_reason'] = $data['enabled'] ? null : AutoProduct::OFF_USER;
        }

        $product->update($data);

        return back()->with('flash.success', 'Đã lưu sản phẩm '.$product->short_name.'.');
    }

    /**
     * Sức khoẻ hệ thống: Chrome từng kênh và Telegram. Hub được tải sau (xem hubStatus).
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @param  Collection<string, ChromeAccount>  $chromeRows
     * @return array<string, mixed>
     */
    private function health($accounts, $chromeRows): array
    {
        $jobs = app(ChromeJobs::class);

        return [
            'telegram' => Telegram::configured(),
            'hub_api' => HubApi::enabled(),
            'channels' => $accounts->map(function (SocialAccount $a) use ($chromeRows, $jobs): array {
                $chrome = $chromeRows[$a->id] ?? null;
                $clients = $chrome === null || blank($chrome->tiktok_user_id)
                    ? collect()
                    : ChromeClient::query()->where('tiktok_user_id', $chrome->tiktok_user_id)->whereNull('revoked_at')->get();
                $lastSeen = $clients->pluck('last_seen_at')->filter()->max();

                return [
                    'id' => $a->id,
                    'chrome_enabled' => (bool) ($chrome?->enabled ?? false),
                    'chrome_online' => $clients->contains(fn (ChromeClient $c): bool => $jobs->isOnline($c)),
                    'chrome_last_seen' => $lastSeen?->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }

    /** @return array{state: string, label: string} */
    private function hubStatus(): array
    {
        if (! HubApi::enabled()) {
            return ['state' => 'off', 'label' => 'Đọc video từ thư mục (chưa dùng API hub)'];
        }

        $state = Cache::remember('fork-hub:ping', 60, fn (): string => (new HubApi)->ping());

        return ['state' => $state, 'label' => match ($state) {
            HubApi::OK => 'Hub đang hoạt động',
            HubApi::OFFLINE => 'Hub đang tắt (mở Xưởng Video để lấy video mới)',
            HubApi::BAD_KEY => 'Sai khoá kết nối hub',
            default => 'Hub trả lời lỗi',
        }];
    }

    /**
     * Lịch 3 ngày tới của từng kênh: bài thật (đã xếp/đã đăng) cộng giờ dự kiến từ chạy thử Planner (chỉ đọc).
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @param  Collection<string, AutoAccount>  $autoAccounts
     * @return array{days: list<array<string, string>>, channels: array<string, array<string, mixed>>}
     */
    /** Số ngày dữ liệu sản phẩm shop của kênh được coi là cũ (tồn kho có thể đã đổi). */
    private const int CART_STALE_DAYS = 3;

    /**
     * Câu báo khi kênh có bài sắp đăng gắn giỏ mà dữ liệu sản phẩm shop đã cũ (hoặc chưa lấy lần nào): app không biết giỏ còn hàng.
     *
     * @param  Collection<int, AutoVideo>  $upcoming
     */
    private function cartStale(?AutoAccount $auto, Collection $upcoming): ?string
    {
        $withCart = $upcoming->contains(fn (AutoVideo $v): bool => filled(data_get($v->post?->meta, 'fork_shop_product_id')));
        $at = $auto?->products_synced_at;

        if (! $withCart || ($at !== null && $at->greaterThan(now()->subDays(self::CART_STALE_DAYS)))) {
            return null;
        }

        return $at === null
            ? 'Kênh chưa lấy sản phẩm từ shop lần nào — app chưa kiểm được giỏ của các bài sắp đăng. Vào "Giỏ hàng" bấm lấy sản phẩm.'
            : 'Sản phẩm shop của kênh cập nhật lần cuối '.$at->diffForHumans().' — hết hàng gần đây app chưa biết. Vào "Giỏ hàng" bấm lấy lại.';
    }

    private function lich($accounts, $autoAccounts, ProductImageLookup $images, array $failedPosts = []): array
    {
        $failures = collect($failedPosts)->keyBy('id');
        $now = CarbonImmutable::now();
        $firstTz = Planner::zone()->getName();
        $labels = ['Hôm nay', 'Ngày mai', 'Ngày kia'];
        $days = [];

        foreach ($labels as $i => $label) {
            $d = $now->setTimezone($firstTz)->startOfDay()->addDays($i);
            $days[] = ['key' => $d->format('Y-m-d'), 'label' => $label, 'date' => $d->format('d/m')];
        }

        $preview = app(PlanPreview::class)->forAccounts($autoAccounts->values(), $now, count($labels));
        $guCatalog = app(HubGu::class)->catalog();
        $guNames = collect($guCatalog['goi'])->pluck('ten', 'id');
        $guNew = app(GuDemand::class)->newByGu($guCatalog['mac_dinh']);
        $hub = AutoProduct::query()->get()->keyBy('code');
        $window = DirectWindow::get();
        $channels = [];

        foreach ($accounts as $a) {
            $tz = Planner::zone()->getName();
            $start = $now->setTimezone($tz)->startOfDay();
            $end = $start->addDays(count($labels));
            $auto = $autoAccounts[$a->id] ?? null;

            $videos = AutoVideo::query()
                ->where('social_account_id', $a->id)
                ->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED, AutoVideo::POSTED, AutoVideo::FAILED])
                ->whereRaw('COALESCE(scheduled_for, posted_at, updated_at) >= ? AND COALESCE(scheduled_for, posted_at, updated_at) < ?', [$start->utc(), $end->utc()])
                ->with('post')
                ->get();

            // "Đổi giờ": bài nào đã nằm trên TikTok (job Chrome hẹn giờ đã xong), đổi giờ được không, yêu cầu gần nhất.
            $moves = app(Reschedules::class)->calendarInfo($videos);

            // Kiểm giỏ trước giờ đăng (theo dữ liệu shop đã có): giỏ của bài sắp đăng, kể cả bài đã hẹn trên TikTok,
            // đã hết hàng / không còn trong shop. Dữ liệu shop quá cũ thì báo ở đầu kênh.
            $upcoming = $videos->filter(fn (AutoVideo $v): bool => in_array($v->status, [AutoVideo::RESERVED, AutoVideo::SCHEDULED], true)
                || ($v->status === AutoVideo::POSTED && $v->posted_at?->isFuture()));
            $cartWarnings = app(FailedPosts::class)->cartWarnings($upcoming);
            $cartStale = $this->cartStale($auto, $upcoming);

            $items = $videos->map(function (AutoVideo $v) use ($hub, $tz, $images, $a, $moves, $failures, $cartWarnings, $window): array {
                $at = $v->scheduled_for ?? $v->posted_at ?? $v->updated_at;
                $postStatus = $v->post?->status;
                $move = $moves[$v->id] ?? ['on_tiktok' => false, 'held' => false, 'uploading' => false, 'can_reschedule' => false, 'reschedule' => null];
                $failure = $failures[$v->id] ?? null;
                $state = match (true) {
                    // Chrome đã báo lỗi bài hẹn giờ này (hết hàng...): hiện đỏ ngay, không đợi tới giờ đăng.
                    $failure !== null => 'failed',
                    // Video đã hẹn giờ sẵn trên TikTok (posted_at là giờ hẹn, chưa tới): chưa đăng, chỉ là đã hẹn.
                    $v->status === AutoVideo::POSTED && $v->posted_at?->isFuture() => 'tiktok_scheduled',
                    // Chrome đã tải bài lên TikTok dưới dạng hẹn giờ (job hẹn giờ posted), bài trong app vẫn chờ tới giờ.
                    $v->status === AutoVideo::SCHEDULED && $move['on_tiktok'] && $postStatus === PostStatus::Scheduled => 'tiktok_scheduled',
                    $v->status === AutoVideo::POSTED => 'posted',
                    $v->status === AutoVideo::FAILED, $postStatus === PostStatus::Failed => 'failed',
                    $v->status === AutoVideo::RESERVED => 'reserved',
                    $postStatus === PostStatus::Publishing => 'publishing',
                    // Chrome đang tải lên TikTok (hẹn giờ): khoá tạm vài phút.
                    $move['uploading'] => 'uploading',
                    // Khung giờ đăng thẳng: nằm trong app tới giờ, Chrome đăng ngay lúc đó.
                    DirectWindow::covers((string) $a->id, $v->scheduled_for, $window) => 'direct',
                    // Đã xếp video nhưng chưa gửi lên TikTok: sửa / xoá thoải mái.
                    default => 'scheduled',
                };

                return [
                    'id' => $v->id,
                    'path' => $v->path,
                    'state' => $state,
                    'at' => $at?->toIso8601String(),
                    'day' => $at?->setTimezone($tz)->format('Y-m-d'),
                    'product_code' => $v->product_code,
                    'product_label' => CartRules::label($hub[$v->product_code] ?? null, (string) $v->product_code, $v->quy_cach),
                    'cart_name' => data_get($v->post?->meta, 'fork_shop_product_name') ?: $v->product_name,
                    'product_image' => $images->forSlot((string) $a->id, $v->product_code, $v->quy_cach),
                    'caption' => $this->snippet($v->caption),
                    'link' => in_array($state, ['posted', 'tiktok_scheduled'], true) ? $this->safeLink(data_get($v->stats, 'link')) : null,
                    'error' => $failure !== null ? 'Lỗi: '.$failure['short'] : ($state === 'failed' ? $v->skip_reason : null),
                    'error_full' => $failure['text'] ?? null,
                    // Bài chưa hẹn được lên TikTok vì kênh đã đủ số bài hẹn giờ: vẫn trong app, sẽ tự hẹn khi có chỗ.
                    'note' => $state === 'scheduled' && ($move['held'] ?? false) ? ChromeJobs::QUOTA_HELD_TEXT : null,
                    'cart_warn' => in_array($state, ['scheduled', 'reserved', 'direct', 'uploading', 'tiktok_scheduled'], true) ? ($cartWarnings[$v->id] ?? null) : null,
                    'source' => $v->source,
                    'can_reschedule' => $move['can_reschedule'],
                    'reschedule' => $move['reschedule'],
                ];
            })->all();

            $p = $preview[$a->id] ?? ['slots' => [], 'note' => null, 'blocked' => [], 'warnings' => [], 'allowed_count' => 0];

            foreach ($p['slots'] as $slot) {
                $at = CarbonImmutable::parse($slot['at']);
                $items[] = [
                    'id' => null,
                    'state' => 'projected',
                    'at' => $slot['at'],
                    'day' => $at->setTimezone($tz)->format('Y-m-d'),
                    'product_code' => $slot['video']['product_code'] ?? null,
                    'product_label' => $slot['video']['product_label'] ?? null,
                    'cart_name' => $slot['video']['cart_name'] ?? null,
                    'product_image' => $images->forSlot((string) $a->id, $slot['video']['product_code'] ?? null, $slot['video']['quy_cach'] ?? null),
                    'caption' => $this->snippet($slot['video']['caption'] ?? null),
                    'video_id' => $slot['video']['id'] ?? null,
                    'empty_reason' => $slot['reason'],
                    'empty_why' => $slot['why'] ?? null,
                    'empty_detail' => $slot['why_detail'] ?? null,
                    // Giờ dự kiến rơi vào khung đăng thẳng: tới giờ Chrome đăng ngay, không hẹn trước.
                    'direct' => DirectWindow::covers((string) $a->id, $at, $window),
                    'link' => null,
                    'error' => null,
                    // Giờ dự kiến chỉ đến từ bộ xếp lịch tự động: luôn là video AI.
                    'source' => isset($slot['video']['id']) ? 'hub' : null,
                ];
            }

            usort($items, fn (array $x, array $y): int => strcmp((string) $x['at'], (string) $y['at']));

            // Cùng mốc thời gian với trần bài/ngày của VideoLibrary (COALESCE(scheduled_for, posted_at, updated_at)):
            // bài đăng "ngay" không có scheduled_for vẫn được tính vào hôm nay.
            $counted = AutoVideo::query()
                ->where('social_account_id', $a->id)
                ->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED, AutoVideo::POSTED])
                ->whereRaw('COALESCE(scheduled_for, posted_at, updated_at) >= ? AND COALESCE(scheduled_for, posted_at, updated_at) < ?', [$start->utc(), $start->addDay()->utc()])
                ->get(['id', 'status', 'posted_at']);

            // Thiếu hàng đúng gu của kênh: preview báo (gu khác còn hàng) hoặc kho không còn video nào của cả bộ gu.
            $guSet = $auto?->guSet($guCatalog['mac_dinh']) ?? [];
            $guShort = $p['gu_shortage']
                ?? ($auto?->enabled && $guSet !== [] && array_sum(array_map(fn (string $g): int => $guNew[$g] ?? 0, $guSet)) === 0 ? $guSet : null);

            $channels[$a->id] = [
                'items' => $items,
                'note' => $p['note'],
                'gu_shortage' => $guShort === null ? null : array_map(fn (string $g): string => (string) ($guNames[$g] ?? $g), $guShort),
                'cart_stale' => $cartStale,
                'blocked' => collect($p['blocked'])->map(fn (array $b): array => [...$b, 'image' => $images->forCode($b['code'] ?? null)])->all(),
                'warnings' => array_slice($p['warnings'], 0, 6),
                'today' => [
                    'planned' => $counted->count(),
                    'posted' => $counted->filter(fn (AutoVideo $v): bool => $v->status === AutoVideo::POSTED && ! $v->posted_at?->isFuture())->count(),
                    'cap' => (int) ($auto?->daily_cap ?? 8),
                ],
            ];
        }

        return ['days' => $days, 'channels' => $channels];
    }

    /**
     * @param  array<string, string>  $images  mã hub => URL ảnh sản phẩm
     * @return list<array<string, mixed>>
     */
    private function productRows(array $images): array
    {
        // Video posted có giờ đăng ở tương lai (đã hẹn sẵn trên TikTok) tính là "đã xếp", không phải "đã đăng".
        $counts = AutoVideo::query()
            ->selectRaw('product_code, '.AutoVideo::effectiveStatusSql().' as eff, count(*) as total')
            ->groupByRaw('product_code, eff')
            ->get()
            ->groupBy('product_code');

        return AutoProduct::query()->orderBy('short_name')->get()->map(function (AutoProduct $p) use ($counts, $images): array {
            $c = ($counts[$p->code] ?? collect())->pluck('total', 'eff');
            $scheduled = (int) ($c[AutoVideo::SCHEDULED] ?? 0) + (int) ($c[AutoVideo::RESERVED] ?? 0);

            return [
                'code' => $p->code,
                'name' => $p->name,
                'short_name' => $p->short_name,
                'enabled' => (bool) $p->enabled,
                'image' => $images[$p->code] ?? null,
                'counts' => [
                    'new' => (int) ($c[AutoVideo::NEW] ?? 0),
                    'scheduled' => $scheduled,
                    'posted' => (int) ($c[AutoVideo::POSTED] ?? 0),
                    'skipped' => (int) ($c[AutoVideo::SKIPPED] ?? 0),
                    'failed' => (int) ($c[AutoVideo::FAILED] ?? 0),
                ],
            ];
        })->all();
    }

    /**
     * @param  Collection<int, SocialAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    private function upcoming($accounts): array
    {
        return AutoVideo::query()
            ->where('status', AutoVideo::SCHEDULED)
            ->whereIn('social_account_id', $accounts->pluck('id'))
            ->orderBy('scheduled_for')
            ->limit(20)
            ->get()
            ->map(fn (AutoVideo $v): array => [
                'id' => $v->id,
                'path' => $v->path,
                'file_name' => $v->file_name,
                'source' => $v->source,
                'product_code' => $v->product_code,
                'username' => $accounts->firstWhere('id', $v->social_account_id)?->username,
                'scheduled_for' => $v->scheduled_for?->toIso8601String(),
                'caption' => $v->caption,
            ])->all();
    }

    /**
     * Chỉ bài đã thật sự lên TikTok (giờ đăng không ở tương lai). Bài hẹn sẵn trên TikTok nằm ở lịch, không ở đây.
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    private function recent($accounts, ProductImageLookup $images): array
    {
        return AutoVideo::query()
            ->livePosted()
            ->whereNotNull('posted_at')
            ->whereIn('social_account_id', $accounts->pluck('id'))
            ->orderByDesc('posted_at')
            ->limit(30)
            ->get()
            ->map(fn (AutoVideo $v): array => [
                'id' => $v->id,
                'path' => $v->path,
                'file_name' => $v->file_name,
                'source' => $v->source,
                'product_code' => $v->product_code,
                'product_image' => $images->forSlot((string) $v->social_account_id, $v->product_code, $v->quy_cach),
                'cart_name' => $v->product_name,
                'caption' => $this->snippet($v->caption),
                'username' => $accounts->firstWhere('id', $v->social_account_id)?->username,
                'posted_at' => $v->posted_at?->toIso8601String(),
                'views' => data_get($v->stats, 'latest.views'),
                'views_24h' => data_get($v->stats, 'h24.views'),
                'link' => $this->safeLink(data_get($v->stats, 'link')),
            ])->all();
    }

    /**
     * Bài lỗi trong 14 ngày gần đây (để bấm "Thử lại"). `can_retry` cho biết có chắc chắn chưa đăng hay không.
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    private function failedRecent($accounts, ProductImageLookup $images): array
    {
        $retry = app(RetryFailed::class);

        return AutoVideo::query()
            ->where('status', AutoVideo::FAILED)
            ->whereIn('social_account_id', $accounts->pluck('id'))
            ->where('updated_at', '>=', now()->subDays(14))
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get()
            ->map(function (AutoVideo $v) use ($accounts, $images, $retry): array {
                $refusal = $retry->refusal($v);

                return [
                    'id' => $v->id,
                    'path' => $v->path,
                    'source' => $v->source,
                    'product_code' => $v->product_code,
                    'product_image' => $images->forSlot((string) $v->social_account_id, $v->product_code, $v->quy_cach),
                    'username' => $accounts->firstWhere('id', $v->social_account_id)?->username,
                    'avatar_url' => $accounts->firstWhere('id', $v->social_account_id)?->avatar_url,
                    'at' => ($v->scheduled_for ?? $v->updated_at)?->toIso8601String(),
                    'error' => $this->snippet($v->skip_reason),
                    'can_retry' => $refusal === null,
                    'retry_note' => $refusal,
                    'can_confirm_retry' => $refusal !== null && $retry->refusal($v, true) === null,
                ];
            })->all();
    }

    /**
     * 7 ngày gần nhất (tính cả hôm nay, theo giờ của kênh đầu tiên): số bài đã lên TikTok và tổng lượt xem mới nhất
     * của các bài đó — cho biểu đồ nhỏ ở dải "Hôm nay".
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @return list<array{date: string, label: string, posts: int, views: int}>
     */
    private function trend($accounts): array
    {
        $tz = Planner::zone()->getName();
        $start = CarbonImmutable::now($tz)->startOfDay()->subDays(6);

        $byDay = AutoVideo::query()
            ->livePosted()
            ->whereNotNull('posted_at')
            ->whereIn('social_account_id', $accounts->pluck('id'))
            ->where('posted_at', '>=', $start->utc())
            ->get(['id', 'posted_at', 'stats'])
            ->groupBy(fn (AutoVideo $v): string => $v->posted_at->setTimezone($tz)->format('Y-m-d'));

        $out = [];

        for ($i = 0; $i < 7; $i++) {
            $d = $start->addDays($i);
            $rows = $byDay[$d->format('Y-m-d')] ?? collect();
            $out[] = [
                'date' => $d->format('Y-m-d'),
                'label' => $d->format('d/m'),
                'posts' => $rows->count(),
                'views' => (int) $rows->sum(fn (AutoVideo $v): int => (int) data_get($v->stats, 'latest.views', 0)),
            ];
        }

        return $out;
    }

    private function snippet(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? null : mb_strimwidth($text, 0, 140, '…');
    }

    private function safeLink(mixed $link): ?string
    {
        return is_string($link) && preg_match('#^https://#i', $link) === 1 ? $link : null;
    }
}
