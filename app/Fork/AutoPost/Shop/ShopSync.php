<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Shop;

use App\Fork\AutoPost\Jobs\PrefetchProductCovers;
use App\Fork\AutoPost\Models\AnchorTemplate;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\AutoPost\Scheduling\Planner;
use App\Fork\AutoPost\Scheduling\ResultWatcher;
use App\Fork\Chrome\ChromeJobs;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Fork\Chrome\Models\ChromeClient;
use App\Fork\Chrome\Models\ChromeJob;
use App\Models\Post;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Phần dữ liệu giỏ hàng mà tiện ích Chrome đọc và ghi: yêu cầu đồng bộ sản phẩm, danh sách sản phẩm shop,
 * mẫu anchor, và trường `product` của payload job. Giao thức: app/Fork/AutoPost/KE-HOACH.md (K4 CHỐT).
 */
final class ShopSync
{
    public const string ID_PATTERN = '/^[0-9]{6,25}$/';

    public const array SOURCES = ['my_shop', 'showcase'];

    public const int MAX_PRODUCTS = 5000;

    // ---------------------------------------------------------------- Yêu cầu đồng bộ

    /** Yêu cầu lấy sản phẩm chỉ có hiệu lực ngần này giây, sau đó hết hạn và chủ app phải bấm lại. */
    public const int REQUEST_TTL = 600;

    /** Chủ app bấm "Lấy sản phẩm từ shop": luôn cấp request_id MỚI (bấm lại thì thay yêu cầu cũ), tiện ích thấy ở lần hỏi /api/ext/tasks kế tiếp. */
    public function requestSync(string $socialAccountId, bool $opportunistic = false): string
    {
        $id = ($opportunistic ? self::AUTO_PREFIX : '').Str::uuid();
        Cache::forget(self::progressKey($socialAccountId));

        AutoAccount::query()->updateOrCreate(['social_account_id' => $socialAccountId], [
            'products_sync_request' => $id,
            'products_sync_requested_at' => CarbonImmutable::now(),
            'products_sync_error' => null,
        ]);

        return $id;
    }

    /** Tiền tố request_id của yêu cầu tự động (không do chủ app bấm): nhường chỗ cho job đăng bài. */
    public const string AUTO_PREFIX = 'auto-';

    /** Quá ngần này giờ kể từ lần lấy thành công thì lần đăng bài / Chrome mở lên kế tiếp sẽ kèm một lần lấy lại. */
    public const int STALE_HOURS = 6;

    /** Kênh để yên cả ngày: Chrome có mặt thì vẫn lấy lại, nhưng tối đa mỗi ngày một lần. */
    public const int IDLE_HOURS = 24;

    /** Lần yêu cầu tự động thất bại / chưa xong: đợi ngần này phút mới yêu cầu lại. */
    public const int RETRY_MINUTES = 60;

    /**
     * Lấy lại sản phẩm shop nhân lúc Chrome đang chạy cho kênh: chỉ khi kênh bật Chrome, lần lấy thành công gần nhất
     * cũ hơn $hours giờ, không có yêu cầu nào đang chờ và chưa yêu cầu trong $RETRY_MINUTES phút qua. Trả true nếu đã xếp yêu cầu.
     */
    public function requestIfStale(string $socialAccountId, int $hours = self::STALE_HOURS): bool
    {
        if (! ChromeAccount::query()->where('social_account_id', $socialAccountId)->where('enabled', true)->exists()) {
            return false;
        }

        $auto = AutoAccount::query()->find($socialAccountId);
        $now = CarbonImmutable::now();

        if ($auto !== null) {
            if ($auto->products_synced_at !== null && $auto->products_synced_at->gt($now->subHours($hours))) {
                return false;
            }

            if ($auto->products_sync_requested_at !== null && $auto->products_sync_requested_at->gt($now->subMinutes(self::RETRY_MINUTES))) {
                return false;
            }
        }

        $this->requestSync($socialAccountId, true);

        return true;
    }

    /** request_id đang chờ tiện ích xử lý; null nếu không có hoặc đã hết hạn (10 phút). */
    public function pendingRequest(string $socialAccountId): ?string
    {
        $auto = AutoAccount::query()->find($socialAccountId);

        if ($auto === null || blank($auto->products_sync_request) || $this->expired($auto)) {
            return null;
        }

        return (string) $auto->products_sync_request;
    }

    private function expired(AutoAccount $auto): bool
    {
        $at = $auto->products_sync_requested_at;

        return $at === null || $at->lt(CarbonImmutable::now()->subSeconds(self::REQUEST_TTL));
    }

    /**
     * Tiện ích báo không lấy được sản phẩm. Chỉ ghi nếu request_id còn là yêu cầu đang chờ.
     */
    public function reportFailure(string $socialAccountId, string $requestId, string $reason): bool
    {
        $auto = AutoAccount::query()->find($socialAccountId);

        if ($auto === null || $requestId === '' || $auto->products_sync_request !== $requestId) {
            return false;
        }

        $auto->forceFill(['products_sync_error' => mb_substr(trim($reason) !== '' ? trim($reason) : 'không rõ lý do', 0, 500)])->save();

        return true;
    }

    /** Tiến độ "Đã lấy 20/58" chỉ cần sống trong lúc đang lấy. */
    public const int PROGRESS_TTL = 900;

    private static function progressKey(string $socialAccountId): string
    {
        return 'fork-shop-sync-progress:'.$socialAccountId;
    }

    /**
     * Tiện ích báo đang lấy dở: đã có $got sản phẩm trên tổng $total (null nếu shop chưa cho biết tổng).
     * Chỉ ghi nếu request_id còn là yêu cầu đang chờ.
     */
    public function reportProgress(string $socialAccountId, string $requestId, int $got, ?int $total): bool
    {
        $auto = AutoAccount::query()->find($socialAccountId);

        if ($auto === null || $requestId === '' || $auto->products_sync_request !== $requestId) {
            return false;
        }

        $got = max(0, min($got, self::MAX_PRODUCTS));
        $total = $total === null ? null : max($got, min(max(0, $total), self::MAX_PRODUCTS));

        Cache::put(self::progressKey($socialAccountId), ['request_id' => $requestId, 'got' => $got, 'total' => $total], self::PROGRESS_TTL);

        return true;
    }

    /**
     * Trạng thái hiển thị cho chủ app: idle | waiting | error | expired | done.
     * Khi đang chờ, `progress` là {got, total} nếu tiện ích đã báo tiến độ.
     *
     * @return array{state: string, reason: ?string, requested_at: ?string, synced_at: ?string, progress: ?array{got: int, total: ?int}}
     */
    public function status(?AutoAccount $auto): array
    {
        $state = 'idle';
        $reason = null;

        if ($auto !== null && filled($auto->products_sync_request)) {
            if ($this->expired($auto)) {
                $state = 'expired';
            } elseif (filled($auto->products_sync_error)) {
                $state = 'error';
                $reason = self::humanReason((string) $auto->products_sync_error);
            } else {
                $state = 'waiting';
            }
        } elseif ($auto?->products_synced_at !== null) {
            $state = 'done';
        }

        $progress = null;

        if ($state === 'waiting') {
            $p = Cache::get(self::progressKey((string) $auto?->social_account_id));

            if (is_array($p) && ($p['request_id'] ?? null) === $auto?->products_sync_request) {
                $progress = ['got' => (int) $p['got'], 'total' => $p['total'] === null ? null : (int) $p['total']];
            }
        }

        return [
            'state' => $state,
            'reason' => $reason,
            'progress' => $progress,
            'requested_at' => $auto?->products_sync_requested_at?->toIso8601String(),
            'synced_at' => $auto?->products_synced_at?->toIso8601String(),
        ];
    }

    /**
     * Vì sao Chrome của kênh này chưa nhận được lệnh lấy giỏ (null = Chrome sẵn sàng). Lệnh lấy giỏ chỉ giao cho đúng
     * Chrome đang đăng nhập tài khoản TikTok của kênh, nên kênh nào Chrome tắt / chưa đăng nhập thì yêu cầu nằm chờ.
     */
    public function chromeProblem(string $socialAccountId): ?string
    {
        $jobs = app(ChromeJobs::class);
        $chrome = ChromeAccount::query()->where('social_account_id', $socialAccountId)->where('enabled', true)->first();

        if ($chrome === null) {
            return 'Kênh chưa bật đăng qua Chrome (Cài đặt → Kết nối Chrome).';
        }

        if (blank($chrome->tiktok_user_id)) {
            return 'App chưa biết Chrome nào đăng nhập tài khoản này: mở Chrome của kênh, vào TikTok Studio và đăng nhập đúng tài khoản.';
        }

        $clients = ChromeClient::query()->where('tiktok_user_id', $chrome->tiktok_user_id)->whereNull('revoked_at')->get();
        $online = $clients->filter(fn (ChromeClient $c): bool => $jobs->isOnline($c));

        if ($online->isEmpty()) {
            $last = $clients->max('last_seen_at');

            return 'Chrome đang đăng nhập tài khoản này không mở (hoặc mất kết nối)'
                .($last !== null ? ', lần cuối thấy lúc '.CarbonImmutable::parse($last)->setTimezone(Planner::zone())->format('H:i d/m') : '')
                .'. Mở Chrome (đúng hồ sơ có tài khoản này) rồi bấm lấy lại.';
        }

        if ($online->count() > 1) {
            return 'Có '.$online->count().' Chrome cùng đăng nhập tài khoản này: tắt bớt, chỉ để một Chrome.';
        }

        if (! $jobs->protocolOk((int) $online->first()->protocol)) {
            return 'Tiện ích Chrome của tài khoản này là bản cũ: vào chrome://extensions bấm tải lại tiện ích.';
        }

        return null;
    }

    /** Lý do lỗi tiện ích gửi lên (mã kỹ thuật) -> câu dễ hiểu, giữ mã gốc trong ngoặc để tra. */
    public static function humanReason(string $raw): string
    {
        $r = mb_strtolower($raw);
        $text = match (true) {
            str_contains($r, 'identity_mismatch') || str_contains($r, 'không khớp') || str_contains($r, '409') => 'Chrome đang đăng nhập một tài khoản TikTok khác với kênh này',
            str_contains($r, 'sync-timeout') => 'Chrome lấy quá lâu mà chưa xong',
            str_contains($r, 'tab-closed') => 'cửa sổ TikTok Studio bị đóng giữa chừng',
            str_contains($r, 'open-window-failed') => 'Chrome không mở được cửa sổ TikTok Studio',
            str_contains($r, 'gave-up') => 'Chrome đã thử nhiều lần không được',
            str_contains($r, 'http 401') || str_contains($r, 'http 403') || str_contains($r, 'code-') => 'TikTok Shop từ chối: phiên đăng nhập hết hạn, hoặc tài khoản này chưa có TikTok Shop / chưa được gắn giỏ hàng. Mở TikTok Studio của tài khoản này, đăng nhập lại và thử gắn giỏ tay một lần',
            str_contains($r, 'failed to fetch') || str_contains($r, 'network') || str_contains($r, 'non-json') => 'mạng tới TikTok Shop bị lỗi',
            default => null,
        };

        return $text === null ? $raw : $text.' ('.$raw.')';
    }

    // ---------------------------------------------------------------- Sản phẩm shop

    /**
     * Kiểm tra và chuẩn hoá danh sách sản phẩm tiện ích gửi lên. product_id BẮT BUỘC là chuỗi 6-25 chữ số
     * (số JSON sẽ mất chính xác nên bị từ chối).
     *
     * @return list<array{product_id: string, title: string, price: ?string, cover_url: ?string, stock_num: int, stock_status: ?string}>
     *
     * @throws InvalidArgumentException
     */
    public function normalizeProducts(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new InvalidArgumentException('products phải là một danh sách');
        }

        if (count($raw) > self::MAX_PRODUCTS) {
            throw new InvalidArgumentException('quá nhiều sản phẩm trong một lần gửi');
        }

        $out = [];

        foreach ($raw as $i => $item) {
            if (! is_array($item)) {
                throw new InvalidArgumentException("products[{$i}] phải là một object");
            }

            $id = $item['product_id'] ?? null;

            if (! is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
                throw new InvalidArgumentException("products[{$i}].product_id phải là chuỗi 6-25 chữ số");
            }

            $title = is_scalar($item['title'] ?? null) ? trim((string) $item['title']) : '';
            $price = $item['price'] ?? null;
            $cover = $item['cover_url'] ?? null;
            $stock = $item['stock_num'] ?? 0;
            $status = $item['stock_status'] ?? null;

            $out[$id] = [
                'product_id' => $id,
                'title' => mb_substr($title, 0, 500),
                'price' => is_scalar($price) && ! is_bool($price) ? mb_substr(trim((string) $price), 0, 100) : null,
                // Ảnh hiện thẳng trên trang: chỉ nhận https.
                'cover_url' => is_string($cover) && preg_match('#^https://#i', $cover) === 1 ? mb_substr($cover, 0, 1000) : null,
                'stock_num' => is_numeric($stock) ? max(0, (int) $stock) : 0,
                'stock_status' => is_scalar($status) && ! is_bool($status) ? mb_substr((string) $status, 0, 32) : null,
            ];
        }

        return array_values($out);
    }

    /**
     * Ghi sản phẩm của một nguồn. Khi `complete`, sản phẩm cùng nguồn không còn trong danh sách thì đánh
     * missing và, nếu requestId khớp cờ đang chờ, xoá cờ yêu cầu.
     *
     * @param  list<array<string, mixed>>  $products  đã qua normalizeProducts
     * @return array{received: int, missing: int}
     */
    public function ingestProducts(string $socialAccountId, string $requestId, string $source, array $products, bool $complete): array
    {
        $now = CarbonImmutable::now();
        $missing = 0;

        DB::transaction(function () use ($socialAccountId, $requestId, $source, $products, $complete, $now, &$missing): void {
            foreach ($products as $p) {
                ShopProduct::query()->updateOrCreate(
                    ['social_account_id' => $socialAccountId, 'product_id' => $p['product_id']],
                    [...$p, 'source' => $source, 'missing' => false, 'synced_at' => $now],
                );
            }

            if (! $complete) {
                return;
            }

            $missing = ShopProduct::query()
                ->where('social_account_id', $socialAccountId)
                ->where('source', $source)
                ->where('missing', false)
                ->whereNotIn('product_id', array_column($products, 'product_id'))
                ->update(['missing' => true, 'updated_at' => $now]);

            // Giỏ bị tạm dừng vì "không còn / hết hàng" mà shop vừa lấy lại có hàng thì mở lại, chủ app không phải chọn lại rồi lưu.
            $inStock = array_column(array_filter($products, fn (array $p): bool => ($p['stock_num'] ?? 0) > 0), 'product_id');
            ProductLink::query()->where('social_account_id', $socialAccountId)
                ->where('paused_reason', ResultWatcher::CART_MESSAGES['product-unavailable'])
                ->whereIn('shop_product_id', $inStock === [] ? [''] : $inStock)
                ->update(['paused_reason' => null, 'updated_at' => $now]);

            $auto = AutoAccount::query()->firstOrCreate(['social_account_id' => $socialAccountId]);
            $changes = ['products_synced_at' => $now];

            if ($requestId !== '' && $auto->products_sync_request === $requestId) {
                $changes['products_sync_request'] = null;
                $changes['products_sync_error'] = null;
            }

            $auto->forceFill($changes)->save();
            Cache::forget(self::progressKey($socialAccountId));
        });

        try {
            app(HubCartAttach::class)->run();   // Shop vừa đồng bộ → gắn ngay giỏ đã chọn ở Xưởng (ô còn trống)
        } catch (Throwable) {
        }

        if ($products !== []) {
            try {
                // Tải sẵn ảnh bìa ở nền để hộp chọn sản phẩm có ảnh ngay.
                PrefetchProductCovers::dispatch($socialAccountId);
            } catch (Throwable) {
            }
        }

        return ['received' => count($products), 'missing' => $missing];
    }

    // ---------------------------------------------------------------- Mẫu anchor

    /**
     * Lưu mẫu mới nhất của kênh. `$anchors` là kết quả json_decode KHÔNG assoc (giữ nguyên object rỗng).
     *
     * @throws InvalidArgumentException
     */
    public function saveTemplate(string $socialAccountId, string $productId, mixed $anchors, mixed $capturedAt): AnchorTemplate
    {
        if (preg_match(self::ID_PATTERN, $productId) !== 1) {
            throw new InvalidArgumentException('product_id phải là chuỗi 6-25 chữ số');
        }

        if (! is_array($anchors) || $anchors === [] || ! array_is_list($anchors)) {
            throw new InvalidArgumentException('anchors phải là danh sách không rỗng');
        }

        $json = json_encode($anchors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        if ($json === false || strlen($json) > 200_000) {
            throw new InvalidArgumentException('anchors không hợp lệ hoặc quá lớn');
        }

        try {
            $at = is_string($capturedAt) && $capturedAt !== '' ? CarbonImmutable::parse($capturedAt) : CarbonImmutable::now();
        } catch (Throwable) {
            $at = CarbonImmutable::now();
        }

        return AnchorTemplate::query()->updateOrCreate(
            ['social_account_id' => $socialAccountId],
            ['product_id' => $productId, 'anchors' => $json, 'captured_at' => $at],
        );
    }

    /** anchors của mẫu dưới dạng cây object/array (giữ nguyên object rỗng), sẵn sàng đưa vào JSON. */
    public function anchorsOf(AnchorTemplate $template): mixed
    {
        return json_decode((string) $template->getRawOriginal('anchors'), false, 512, JSON_BIGINT_AS_STRING);
    }

    // ---------------------------------------------------------------- Payload job

    /**
     * Trường `product` của payload /next: null khi bài không có sản phẩm giỏ hàng.
     *
     * @return array{product_id: string, product_name: string, anchor_template: mixed, template_product_id: ?string}|null
     */
    public function payloadFor(ChromeJob $job): ?array
    {
        $post = Post::query()->find($job->post_id);
        $meta = is_array($post?->meta) ? $post->meta : [];
        $id = $meta['fork_shop_product_id'] ?? null;

        if (! is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }

        $name = $meta['fork_shop_product_name'] ?? null;
        $template = AnchorTemplate::query()->where('social_account_id', $job->social_account_id)->first();

        return [
            'product_id' => $id,
            'product_name' => CartRules::limitName(is_string($name) ? $name : ''),
            'anchor_template' => $template ? $this->anchorsOf($template) : null,
            'template_product_id' => $template ? (string) $template->product_id : null,
        ];
    }
}
