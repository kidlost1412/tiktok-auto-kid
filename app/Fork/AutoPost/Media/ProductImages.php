<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Media;

use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Shop\HubCartAttach;
use App\Fork\AutoPost\Models\ShopProduct;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Ảnh bìa sản phẩm TikTok Shop: tải một lần về storage/app/product-covers và phục vụ qua route nội bộ
 * (link CDN gốc hết hạn). Tên file chứa mã băm của cover_url nên đổi ảnh trên shop là tự tải lại.
 */
final class ProductImages
{
    public static function dir(): string
    {
        return storage_path('app/product-covers');
    }

    /**
     * Mã phiên bản ảnh: theo ẢNH (host + đường dẫn tới mã ảnh, trước dấu "~"), không theo cả link. Mỗi lần lấy giỏ TikTok
     * trả link mới cho cùng một ảnh (tham số ký thay đổi); tính theo cả link thì ảnh đang có bị bỏ và phải tải lại, tải
     * không kịp là mất ảnh.
     */
    public static function version(ShopProduct $p): string
    {
        $url = (string) $p->cover_url;
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $key = $host !== '' && $path !== '' ? $host.explode('~', $path, 2)[0] : $url;

        return substr(md5($key), 0, 8);
    }

    /** Đường dẫn tương đối trả cho giao diện, hoặc null nếu sản phẩm chưa có ảnh. */
    public static function url(?ShopProduct $p): ?string
    {
        return $p && filled($p->cover_url) ? route('fork.auto.product-image', ['shopProduct' => $p->id, 'v' => self::version($p)], false) : null;
    }

    /** Cạnh dài nhất (px) của ảnh lưu về máy: đủ nét cho khung 96px trên màn hình 2x, nhẹ để hiện tức thì. */
    public const int MAX_SIDE = 360;

    /** Đường dẫn file ảnh đã có trên máy, không tải; null nếu chưa có. */
    public function cached(ShopProduct $p): ?string
    {
        if (blank($p->cover_url)) {
            return null;
        }

        $base = self::dir().DIRECTORY_SEPARATOR.$p->id.'-'.self::version($p);

        foreach (['jpg', 'png', 'webp', 'gif'] as $ext) {
            if (is_file($base.'.'.$ext)) {
                return $base.'.'.$ext;
            }
        }

        return null;
    }

    /** Ảnh cũ của sản phẩm (phiên bản trước) còn trên máy: dùng tạm khi bản mới chưa tải được. */
    private function stale(ShopProduct $p): ?string
    {
        $files = glob(self::dir().DIRECTORY_SEPARATOR.$p->id.'-*') ?: [];

        return $files === [] ? null : $files[0];
    }

    /** Đường dẫn file ảnh trên máy (tải nếu chưa có); null khi chưa lấy được. */
    public function file(ShopProduct $p): ?string
    {
        if (blank($p->cover_url)) {
            return null;
        }

        if (($have = $this->cached($p)) !== null) {
            return $have;
        }

        $failKey = self::failKey($p);

        if (Cache::has($failKey)) {
            return $this->stale($p);
        }

        $img = RemoteImage::fetch(self::largeUrl($p), 30);
        $img ??= self::largeUrl($p) !== (string) $p->cover_url ? RemoteImage::fetch((string) $p->cover_url, 30) : null;

        return $this->store($p, $img) ?? $this->stale($p);
    }

    /**
     * Tải sẵn ảnh của các sản phẩm chưa có ảnh trên máy, nhiều ảnh cùng lúc (chạy nền sau mỗi lần lấy sản phẩm
     * để lúc mở hộp chọn ảnh đã sẵn). Ảnh nào lỗi thì để route nội bộ thử lại khi cần.
     *
     * @param  iterable<ShopProduct>  $products
     * @return int số ảnh vừa lưu
     */
    public function prefetch(iterable $products, int $concurrency = 6): int
    {
        $todo = [];

        foreach ($products as $p) {
            if (filled($p->cover_url) && RemoteImage::allowed((string) $p->cover_url) && $this->cached($p) === null && ! Cache::has(self::failKey($p))) {
                $todo[] = $p;
            }
        }

        $saved = 0;

        foreach (array_chunk($todo, max(1, $concurrency)) as $batch) {
            try {
                $responses = Http::pool(fn (Pool $pool): array => array_map(
                    // Máy chủ ảnh TikTok lần đầu có khi chờ rất lâu (đo được hơn 1 phút): chờ đủ lâu, đây là việc chạy nền.
                    fn (ShopProduct $p) => $pool->as((string) $p->id)->timeout(90)->connectTimeout(10)->withoutRedirecting()
                        ->withHeaders(['User-Agent' => RemoteImage::USER_AGENT, 'Referer' => 'https://www.tiktok.com/'])
                        ->get(self::largeUrl($p)),
                    $batch,
                ));
            } catch (Throwable) {
                $responses = [];
            }

            foreach ($batch as $p) {
                $img = RemoteImage::fromResponse($responses[(string) $p->id] ?? null);

                // Bản lớn không được thì thử đúng link gốc (từng cái một, hiếm khi xảy ra).
                if ($img === null && self::largeUrl($p) !== (string) $p->cover_url) {
                    $img = RemoteImage::fetch((string) $p->cover_url, 60);
                }

                if ($this->store($p, $img) !== null) {
                    $saved++;
                }
            }
        }

        return $saved;
    }

    /**
     * Xin bản JPEG 400px của cùng ảnh: shop hay gửi bản thu nhỏ 48x48 (resize-image) hoặc ảnh gốc (origin-image, có khi là
     * PNG vài MB, có cái hỏng không mở được). Máy chủ ảnh TikTok tự đổi cỡ/định dạng theo mẫu "tplv-…-resize-jpeg:400:400.jpeg".
     */
    private static function largeUrl(ShopProduct $p): string
    {
        $url = (string) $p->cover_url;
        $big = preg_replace('/(~tplv-[a-z0-9]+-)(?:origin-image|resize-image:\d+:\d+)\.image/i', '${1}resize-jpeg:400:400.jpeg', $url);

        return is_string($big) ? $big : $url;
    }

    private static function failKey(ShopProduct $p): string
    {
        return 'fork-product-image-fail:'.$p->id.':'.self::version($p);
    }

    /**
     * Ghi ảnh (đã thu nhỏ) vào thư mục ảnh; ảnh cũ của sản phẩm bị xoá. Không có ảnh thì nhớ lỗi 10 phút.
     *
     * @param  array{body: string, ext: string}|null  $img
     */
    private function store(ShopProduct $p, ?array $img): ?string
    {
        if ($img === null) {
            Cache::put(self::failKey($p), 1, 600);

            return null;
        }

        $img = self::shrink($img);

        if (! is_dir(self::dir())) {
            @mkdir(self::dir(), 0775, true);
        }

        foreach (glob(self::dir().DIRECTORY_SEPARATOR.$p->id.'-*') ?: [] as $stale) {
            @unlink($stale);
        }

        $path = self::dir().DIRECTORY_SEPARATOR.$p->id.'-'.self::version($p).'.'.$img['ext'];
        file_put_contents($path, $img['body']);

        return $path;
    }

    /**
     * Ảnh gốc của shop hay nặng cả MB; thu về tối đa MAX_SIDE px dạng JPEG (nền trắng) để hiện tức thì.
     * Không có GD hoặc ảnh động (gif) thì giữ nguyên.
     *
     * @param  array{body: string, ext: string}  $img
     * @return array{body: string, ext: string}
     */
    public static function shrink(array $img): array
    {
        if ($img['ext'] === 'gif' || ! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return $img;
        }

        $src = @imagecreatefromstring($img['body']);

        if ($src === false) {
            return $img;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, self::MAX_SIDE / max(1, $w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($dst, null, 82);
        $jpg = (string) ob_get_clean();

        return $jpg !== '' && strlen($jpg) < strlen($img['body']) ? ['body' => $jpg, 'ext' => 'jpg'] : $img;
    }

    /**
     * Tra ảnh theo (kênh, mã hub, quy cách) và theo mã hub, nạp một lần cho cả trang.
     *
     * @param  list<string>|null  $accountIds  null = mọi kênh
     */
    public static function lookup(?array $accountIds = null): ProductImageLookup
    {
        $links = ProductLink::query()
            ->when($accountIds !== null, fn ($q) => $q->whereIn('social_account_id', $accountIds))
            ->orderBy('id')
            ->get(['social_account_id', 'auto_product_id', 'quy_cach', 'shop_product_id']);

        $shop = ShopProduct::query()
            ->whereIn('product_id', $links->pluck('shop_product_id')->filter()->unique()->all())
            ->whereNotNull('cover_url')
            ->get()
            ->keyBy(fn (ShopProduct $p): string => $p->social_account_id.'|'.$p->product_id);

        // Ảnh chung của sản phẩm (chip, dòng sản phẩm chưa gắn kênh): đúng listing Shop đã chọn cho sản phẩm ở Xưởng.
        $hubIds = AutoProduct::query()->get()->mapWithKeys(fn (AutoProduct $p): array => [(string) $p->code => HubCartAttach::hubShopIds($p)[0] ?? null])->filter();
        $byId = ShopProduct::query()->whereIn('product_id', $hubIds->values()->unique()->all())->whereNotNull('cover_url')
            ->orderBy('social_account_id')->get()->unique('product_id')->keyBy('product_id');
        $hubPick = $hubIds->map(fn (string $id): ?string => isset($byId[$id]) ? self::url($byId[$id]) : null)->filter()->all();

        // Xưởng chưa chọn listing: ảnh giỏ gắn sớm nhất của sản phẩm (cố định, không đổi qua lại giữa các kênh).
        foreach ($links as $l) {
            $p = $shop[$l->social_account_id.'|'.$l->shop_product_id] ?? null;
            $hubPick[(string) $l->auto_product_id] ??= $p ? self::url($p) : null;
        }

        $hubPick = array_filter($hubPick);

        return new ProductImageLookup($links, $shop, $hubPick);
    }
}
