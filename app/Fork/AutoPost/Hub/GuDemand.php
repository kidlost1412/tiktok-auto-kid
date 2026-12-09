<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Hub;

use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Shop\CartRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Nhu cầu video theo (sản phẩm, gu) của các kênh đang bật, gửi sang hub để hub dựng đúng gu cần.
 * Mỗi kênh chia `daily_cap` đều cho |sản phẩm| x |gu| cặp (thiết kế tách gu, mục 7.3).
 */
final class GuDemand
{
    /** Kênh vừa đổi gu trong chừng này giờ thì gu mới chọn (mà tồn bằng 0) được hub ưu tiên dựng ngay. */
    public const FRESH_HOURS = 24;

    public function __construct(private readonly HubGu $gu, private readonly CartRules $cart) {}

    /**
     * @return array{nhu_cau: array<string, array<string, float>>, ton: array<string, array<string, int>>, moi_chon: list<array{ma: string, gu: string}>}
     */
    public function compute(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $default = $this->gu->default();
        $enabled = AutoProduct::query()->where('enabled', true)->pluck('code')->map(fn ($c): string => (string) $c)->all();
        $ton = $this->ton($default);
        $demand = [];
        $fresh = [];

        foreach (AutoAccount::query()->where('enabled', true)->get() as $auto) {
            if (! $auto->usesHub()) {
                continue;
            }

            $allowed = $auto->limitProducts($this->cart->evaluate((string) $auto->social_account_id)['allowed']);
            $products = array_values(array_intersect(array_map('strval', array_keys($allowed)), $enabled));
            $gus = $auto->guSet($default);

            if ($products === []) {
                continue;
            }

            $each = (int) $auto->daily_cap / (count($products) * count($gus));
            $isFresh = $auto->gu_changed_at !== null && $auto->gu_changed_at->greaterThan($now->subHours(self::FRESH_HOURS));

            foreach ($products as $p) {
                foreach ($gus as $g) {
                    $demand[$p][$g] = ($demand[$p][$g] ?? 0) + $each;

                    if ($isFresh && ($ton[$p][$g] ?? 0) === 0) {
                        $fresh[$p.'|'.$g] = ['ma' => $p, 'gu' => $g];
                    }
                }
            }
        }

        return [
            'nhu_cau' => array_map(fn (array $row): array => array_map(fn ($n): float => round((float) $n, 4), $row), $demand),
            'ton' => $ton,
            'moi_chon' => array_values($fresh),
        ];
    }

    /** Gửi sang hub. Hub tắt/lỗi chỉ ghi log, không bao giờ làm hỏng việc xếp lịch. */
    public function send(): void
    {
        if (! HubApi::enabled()) {
            return;
        }

        try {
            $body = $this->compute() + ['luc' => CarbonImmutable::now()->toIso8601String()];
            $state = (new HubApi)->sendDemand($body);

            if ($state !== HubApi::OK) {
                Log::info('Hub API: chưa gửi được nhu cầu theo gu.', ['state' => $state]);
            }
        } catch (Throwable $e) {
            Log::warning('Hub API: tính/gửi nhu cầu theo gu lỗi.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Video `new` + giữ chỗ chưa đăng, theo [sản phẩm][gu] (gu NULL = gu mặc định).
     *
     * @return array<string, array<string, int>>
     */
    public function ton(string $default): array
    {
        $out = [];

        AutoVideo::query()
            ->whereIn('status', [AutoVideo::NEW, AutoVideo::RESERVED])
            ->notRieng()
            ->selectRaw('product_code, gu, count(*) as total')
            ->groupBy('product_code', 'gu')
            ->get()
            ->each(function ($row) use (&$out, $default): void {
                $p = (string) $row->product_code;
                $g = $row->gu ?? $default;
                $out[$p][$g] = ($out[$p][$g] ?? 0) + (int) $row->total;
            });

        return $out;
    }

    /**
     * Video `new` đủ điều kiện giữ chỗ (cùng bộ lọc reserveNext) theo gu; gu NULL = gu mặc định.
     *
     * @return array<string, int>
     */
    public function newByGu(string $default): array
    {
        $out = [];

        AutoVideo::query()
            ->eligibleNew()
            ->whereIn('product_code', AutoProduct::query()->where('enabled', true)->select('code'))
            ->selectRaw('gu, count(*) as total')
            ->groupBy('gu')
            ->get()
            ->each(function ($row) use (&$out, $default): void {
                $g = $row->gu ?? $default;
                $out[$g] = ($out[$g] ?? 0) + (int) $row->total;
            });

        return $out;
    }

    /**
     * Gộp theo gu cho trang Tự động đăng: nhu cầu/ngày và tồn.
     *
     * @param  array{nhu_cau: array<string, array<string, float>>, ton: array<string, array<string, int>>}  $c
     * @return array<string, array{daily: float, ton: int}>
     */
    public static function byGu(array $c): array
    {
        $out = [];

        foreach ($c['nhu_cau'] as $row) {
            foreach ($row as $g => $n) {
                $out[$g] = ['daily' => ($out[$g]['daily'] ?? 0) + $n, 'ton' => 0];
            }
        }

        foreach ($c['ton'] as $row) {
            foreach ($row as $g => $n) {
                $out[$g] = ['daily' => $out[$g]['daily'] ?? 0.0, 'ton' => ($out[$g]['ton'] ?? 0) + $n];
            }
        }

        return $out;
    }
}
