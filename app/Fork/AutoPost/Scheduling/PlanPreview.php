<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Scheduling;

use App\Fork\AutoPost\Hub\HubGu;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Rieng\Ai\RiengAutoPoster;
use App\Fork\AutoPost\Rieng\Ai\RiengAutoSettings;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Shop\CartRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Chạy thử (chỉ đọc) việc xếp lịch cho các ngày tới: lấy các giờ trống từ Planner::slotsFor và ghép với video
 * mà VideoLibrary::reserveNext nhiều khả năng sẽ chọn. KHÔNG giữ chỗ, không đổi trạng thái video, không tạo bài.
 * Kết quả chỉ là ước lượng để hiển thị; việc xếp thật vẫn do Planner làm.
 */
final class PlanPreview
{
    public function __construct(
        private readonly Planner $planner,
        private readonly CartRules $cart,
        private readonly HubGu $gu,
    ) {}

    /**
     * @param  iterable<AutoAccount>  $accounts
     * @return array<string, array{slots: list<array<string, mixed>>, note: ?string, blocked: list<array<string, mixed>>, warnings: list<string>, allowed_count: int, gu_shortage?: list<string>}> khoá là social_account_id
     */
    public function forAccounts(iterable $accounts, ?CarbonImmutable $now = null, ?int $days = null): array
    {
        $now ??= CarbonImmutable::now();
        $taken = []; // video đã "ghép" cho kênh trước đó, kênh sau không dùng lại
        $result = [];

        foreach ($accounts as $auto) {
            $result[(string) $auto->social_account_id] = $this->forAccount($auto, $now, $days, $taken);
        }

        return $result;
    }

    /**
     * @param  array<int, true>  $taken
     * @return array{slots: list<array<string, mixed>>, note: ?string, blocked: list<array<string, mixed>>, warnings: list<string>, allowed_count: int, gu_shortage?: list<string>}
     */
    public function forAccount(AutoAccount $auto, CarbonImmutable $now, ?int $days = null, array &$taken = []): array
    {
        $id = (string) $auto->social_account_id;
        $cart = $this->cart->evaluate($id);
        $out = ['slots' => [], 'note' => null, 'blocked' => $this->blocked($cart['allowed'], $auto), 'warnings' => $cart['warnings'], 'allowed_count' => count($cart['allowed'])];

        if (! $auto->enabled) {
            $out['note'] = 'Kênh đang tắt tự động đăng nên chưa có lịch dự kiến.';

            return $out;
        }

        if (filled($auto->paused_reason)) {
            $out['note'] = 'Kênh đang tạm dừng: '.$auto->paused_reason;

            return $out;
        }

        $tz = $auto->timezone();
        $local = $now->setTimezone($tz);
        $from = $now->addSeconds(Planner::MIN_LEAD)->startOfMinute()->addMinute();
        // Cùng khoảng với Planner (schedule_ahead_days); $days chỉ để thu hẹp thêm khi giao diện chỉ hiện vài ngày.
        $to = $this->planner->horizonFor($auto, $now);

        if ($days !== null) {
            $limit = $local->startOfDay()->addDays(max(1, $days))->subSecond()->utc();
            $to = $limit->lessThan($to) ? $limit : $to;
        }

        $slots = array_slice($this->planner->slotsFor($auto, $from, $to), 0, max(0, $this->planner->futureRoom($auto, $now)));

        if ($cart['allowed'] === []) {
            $out['note'] = 'Chưa có sản phẩm nào được chọn giỏ hàng hợp lệ nên chưa xếp được video.';
        }

        $default = $this->gu->default();
        $guSet = $auto->guSet($default);
        // Kênh "Chỉ Kho riêng" không bao giờ lấy video Xưởng (giống Planner): giờ trống dành cho video riêng tự đăng theo khung.
        $hubOk = $auto->usesHub() && $cart['allowed'] !== [];
        $pool = $hubOk ? $this->candidates($cart['allowed'], $taken, $guSet, $default) : collect();

        // Mọi video đủ điều kiện kể cả gu khác: còn video chưa ghép mà kênh không lấy được = thiếu đúng gu (không mượn gu khác).
        $anyGu = $hubOk ? $this->candidates($cart['allowed'], $taken) : collect();
        $recent = $this->recentOf($id);
        $today = $this->doneToday($id, $tz);
        $links = $this->linksOf($id);
        $hub = AutoProduct::query()->get()->keyBy('code');

        $riengWhy = null;

        foreach ($slots as $slot) {
            $video = $this->pick($pool, $recent, $today);

            if ($video === null) {
                $short = $anyGu->contains(fn (AutoVideo $v): bool => ! isset($taken[$v->id]));
                $short && $out['gu_shortage'] = $guSet;
                $reason = match (true) {
                    ! $auto->usesHub() => 'dành cho video Kho riêng',
                    $cart['allowed'] === [] => 'chưa chọn giỏ hàng',
                    $short => 'thiếu video gu '.implode(', ', $guSet),
                    default => 'hết video có giỏ',
                };
                $extra = [];

                // Kênh nhận video Kho riêng: nói rõ vì sao các video đó chưa lấp được giờ trống.
                if ($auto->usesRieng() && $reason !== 'chưa chọn giỏ hàng') {
                    $riengWhy ??= $this->riengWhy($id, $cart['allowed']);
                    $extra = $this->riengSlotWhy($riengWhy, $slot->setTimezone($tz)->format('Y-m-d'));
                }

                $out['slots'][] = ['at' => $slot->toIso8601String(), 'video' => null, 'reason' => $reason] + $extra;

                continue;
            }

            $pool = $pool->reject(fn (AutoVideo $c): bool => $c->id === $video->id)->values();
            $taken[$video->id] = true;
            array_unshift($recent, ['product_code' => $video->product_code, 'goc' => $video->goc]);
            $today[$video->product_code] = ($today[$video->product_code] ?? 0) + 1;

            $link = $links[$video->product_code.'|'.($video->quy_cach ?? '')] ?? null;

            $out['slots'][] = [
                'at' => $slot->toIso8601String(),
                'video' => [
                    'id' => $video->id,
                    'product_code' => $video->product_code,
                    'product_label' => CartRules::label($hub[$video->product_code] ?? null, (string) $video->product_code, $video->quy_cach),
                    'cart_name' => filled($video->product_name) ? (string) $video->product_name : ($link?->display_name),
                    'quy_cach' => $video->quy_cach,
                    'caption' => $video->caption,
                ],
                'reason' => null,
            ];
        }

        return $out;
    }

    /**
     * Video Kho riêng chưa đăng của kênh: số lượng theo lý do bị chặn (RiengAutoPoster::blocker) và danh sách video đăng được.
     *
     * @param  array<string, list<string|null>>  $allowed
     * @return array{blocked: array<string, int>, ready: list<AutoVideo>, folders: Collection<int, RiengFolder>}
     */
    private function riengWhy(string $channelId, array $allowed): array
    {
        $settings = RiengAutoSettings::get();
        $out = ['blocked' => [], 'ready' => [], 'folders' => collect()];

        if (! $settings['enabled']) {
            return $out;
        }

        $poster = app(RiengAutoPoster::class);
        $out['folders'] = RiengFolder::query()->get()->keyBy('id');

        // Cùng truy vấn với RiengAutoPoster::candidates (tối đa 300), thêm video chưa gắn sản phẩm.
        $videos = AutoVideo::query()->where('source', AutoVideo::SOURCE_RIENG)->where('status', AutoVideo::NEW)
            ->whereNull('files_deleted_at')->notHeld()
            ->where(fn ($q) => $q->whereNull('product_code')->orWhereIn('product_code', array_keys($allowed)))
            ->orderBy('id')->limit(300)->get();

        foreach ($videos as $v) {
            $b = $poster->blocker($v, $channelId, $allowed, $settings);

            if ($b === 'Không thuộc kênh này') {
                continue;
            }

            if ($b === null) {
                $out['ready'][] = $v;
            } else {
                $out['blocked'][$b] = ($out['blocked'][$b] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * @param  array{blocked: array<string, int>, ready: list<AutoVideo>, folders: Collection<int, RiengFolder>}  $why
     * @return array{why?: string, why_detail?: list<string>}
     */
    private function riengSlotWhy(array $why, string $date): array
    {
        if ($why['ready'] !== []) {
            // Có video đăng được nhưng kế hoạch ngày chỉ cho một sản phẩm khác.
            $plans = array_map(fn (AutoVideo $v): string => ($why['folders'][(int) data_get($v->meta, 'folder_id')] ?? null)?->planFor($date) ?? 'mix', $why['ready']);
            $off = array_filter($why['ready'], fn (AutoVideo $v, int $i): bool => $plans[$i] !== 'mix' && $plans[$i] !== (string) $v->product_code, ARRAY_FILTER_USE_BOTH);

            return count($off) === count($why['ready']) ? ['why' => 'ngày này chỉ đăng '.strtoupper($plans[0]).', hết video'] : [];
        }

        if ($why['blocked'] === []) {
            return [];
        }

        arsort($why['blocked']);
        $lines = array_map(fn (string $b, int $n): string => "{$n} video Kho riêng — {$b}", array_keys($why['blocked']), $why['blocked']);

        return ['why' => $lines[0], 'why_detail' => $lines];
    }

    /**
     * Video `new` đủ điều kiện (cùng bộ lọc với reserveNext), theo thứ tự lô cũ trước.
     *
     * @param  array<string, list<?string>>  $allowed
     * @param  array<int, true>  $taken
     * @param  ?list<string>  $guSet  null = không lọc gu
     * @return Collection<int, AutoVideo>
     */
    private function candidates(array $allowed, array $taken, ?array $guSet = null, string $default = ''): Collection
    {
        $enabled = AutoProduct::query()->where('enabled', true)->pluck('code')->all();

        return AutoVideo::query()
            ->eligibleNew()
            ->when($guSet !== null, fn ($q) => $q->ofGus($guSet, $default))
            ->whereIn('product_code', $enabled)
            ->whereIn('product_code', array_keys($allowed))
            ->orderBy('batch_date')
            ->orderBy('id')
            ->limit(500)
            ->get(['id', 'batch_date', 'product_code', 'quy_cach', 'goc', 'product_name', 'caption'])
            ->filter(fn (AutoVideo $v): bool => ! isset($taken[$v->id]) && in_array(filled($v->quy_cach) ? (string) $v->quy_cach : null, $allowed[$v->product_code], true))
            ->values();
    }

    /**
     * Cùng luật nới dần của reserveNext: tránh sản phẩm 2 bài gần nhất và góc 3 bài gần nhất, rồi nới dần.
     *
     * @param  Collection<int, AutoVideo>  $pool
     * @param  list<array{product_code: ?string, goc: ?string}>  $recent  mới nhất ở đầu
     * @param  array<string, int>  $today
     */
    private function pick(Collection $pool, array $recent, array $today): ?AutoVideo
    {
        if ($pool->isEmpty()) {
            return null;
        }

        $recent = array_slice($recent, 0, 3);
        $products = array_column($recent, 'product_code');
        $gocs = array_values(array_filter(array_column($recent, 'goc')));

        $levels = [
            [array_slice($products, 0, 2), $gocs],
            [array_slice($products, 0, 2), []],
            [array_slice($products, 0, 1), []],
            [[], []],
        ];

        foreach ($levels as [$avoidProducts, $avoidGoc]) {
            $ordered = $pool
                ->reject(fn (AutoVideo $c): bool => in_array($c->product_code, $avoidProducts, true) || ($c->goc !== null && in_array($c->goc, $avoidGoc, true)))
                ->sortBy([
                    fn (AutoVideo $x, AutoVideo $y): int => $x->batch_date <=> $y->batch_date,
                    fn (AutoVideo $x, AutoVideo $y): int => ($today[$x->product_code] ?? 0) <=> ($today[$y->product_code] ?? 0),
                    fn (AutoVideo $x, AutoVideo $y): int => $x->id <=> $y->id,
                ]);

            if ($ordered->isNotEmpty()) {
                return $ordered->first();
            }
        }

        return null;
    }

    /**
     * @return list<array{product_code: ?string, goc: ?string}>
     */
    private function recentOf(string $accountId): array
    {
        return AutoVideo::query()
            ->where('social_account_id', $accountId)
            ->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED, AutoVideo::POSTED])
            ->orderByRaw('COALESCE(scheduled_for, posted_at, updated_at) DESC')
            ->orderByDesc('id')
            ->limit(3)
            ->get(['product_code', 'goc'])
            ->map(fn (AutoVideo $v): array => ['product_code' => $v->product_code, 'goc' => $v->goc])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function doneToday(string $accountId, string $tz): array
    {
        $start = CarbonImmutable::now($tz)->startOfDay()->utc();

        return AutoVideo::query()
            ->where('social_account_id', $accountId)
            ->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED, AutoVideo::POSTED])
            ->whereRaw('COALESCE(scheduled_for, posted_at, updated_at) >= ?', [$start])
            ->selectRaw('product_code, count(*) as total')
            ->groupBy('product_code')
            ->pluck('total', 'product_code')
            ->map(fn ($n): int => (int) $n)
            ->all();
    }

    /**
     * @return array<string, ProductLink>
     */
    private function linksOf(string $accountId): array
    {
        return ProductLink::query()->where('social_account_id', $accountId)->get()
            ->keyBy(fn (ProductLink $l): string => $l->auto_product_id.'|'.($l->quy_cach ?? ''))
            ->all();
    }

    /**
     * Video đang chờ trong kho mà KÊNH NÀY định đăng nhưng giỏ đã chọn chưa dùng được, gom theo sản phẩm/quy cách.
     * Chỉ tính sản phẩm nằm trong danh sách sản phẩm của kênh và kênh đã chọn giỏ cho đúng sản phẩm/quy cách đó:
     * sản phẩm kênh không bán (chưa chọn giỏ) không phải việc của kênh này nên không báo. Kênh chưa chọn giỏ nào cả
     * (kênh mới) thì vẫn báo mọi sản phẩm của kênh để anh biết cần vào Giỏ hàng.
     *
     * @param  array<string, list<?string>>  $allowed
     * @return list<array<string, mixed>>
     */
    private function blocked(array $allowed, AutoAccount $auto): array
    {
        $hub = AutoProduct::query()->where('enabled', true)->get()->keyBy('code');
        $links = $this->linksOf((string) $auto->social_account_id);
        $codes = is_array($auto->product_codes) && $auto->product_codes !== [] ? array_map('strval', $auto->product_codes) : null;

        return AutoVideo::query()
            ->notRieng()->notHeld()->where('status', AutoVideo::NEW)
            ->ofGus($auto->guSet($this->gu->default()), $this->gu->default())
            ->whereIn('product_code', $hub->keys())
            ->selectRaw('product_code, quy_cach, count(*) as total')
            ->groupBy('product_code', 'quy_cach')
            ->get()
            ->reject(fn ($r): bool => in_array(filled($r->quy_cach) ? (string) $r->quy_cach : null, $allowed[$r->product_code] ?? [], true))
            ->reject(fn ($r): bool => ($codes !== null && ! in_array((string) $r->product_code, $codes, true))
                || ($links !== [] && ! isset($links[$r->product_code.'|'.($r->quy_cach ?? '')])))
            ->map(fn ($r): array => [
                'code' => (string) $r->product_code,
                'quy_cach' => filled($r->quy_cach) ? (string) $r->quy_cach : null,
                'label' => CartRules::label($hub[$r->product_code], (string) $r->product_code, filled($r->quy_cach) ? (string) $r->quy_cach : null),
                'count' => (int) $r->total,
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }
}
