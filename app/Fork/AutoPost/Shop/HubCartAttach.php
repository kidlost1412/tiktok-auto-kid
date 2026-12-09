<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Shop;

use App\Fork\AutoPost\HubText;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoSetting;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\Chrome\Models\ChromeAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tự gắn giỏ hàng theo sản phẩm TikTok Shop chủ app đã chọn trong hub (san-pham.json -> shop_product_id,
 * đã có sẵn trong AutoProduct.facts sau syncProducts), để không phải chọn lại ở trang Giỏ hàng.
 *
 * Thận trọng ("gắn sai tệ hơn không gắn"):
 * - Chỉ gắn trên kênh (Chrome đang bật) mà shop của kênh CÓ sản phẩm đó (fork_shop_products), còn trong shop, không bị ẩn.
 * - Chỉ gắn vào ô CHƯA có liên kết; không bao giờ sửa/ghi đè liên kết đã có.
 * - Sản phẩm hub có từ 2 quy cách trở lên: hub chỉ chọn một sản phẩm Shop cho cả mã nên không đoán quy cách nào, bỏ qua.
 * - Liên kết do máy tạo có auto_attached = true (hiện nhãn "Máy tự gắn"); chủ app chọn tay lại thì cờ được xoá.
 * - Chủ app tắt được tính năng này (AutoSetting 'cart.auto_attach').
 * - Mỗi lựa chọn (kênh, mã, quy cách, sản phẩm Shop) chỉ được xét một lần (bảng fork_cart_auto_attach): chủ app bỏ chọn
 *   thì không gắn lại; hub đổi sang sản phẩm Shop khác và ô đang trống thì gắn sản phẩm mới.
 */
final class HubCartAttach
{
    public const string TABLE = 'fork_cart_auto_attach';

    /** Cài đặt của chủ app: '0' = tắt tự gắn giỏ (mặc định bật). */
    public const string SETTING_KEY = 'cart.auto_attach';

    public static function enabled(): bool
    {
        return AutoSetting::read(self::SETTING_KEY, '1') !== '0';
    }

    public static function setEnabled(bool $on): void
    {
        AutoSetting::write(self::SETTING_KEY, $on ? '1' : '0');
    }

    /** @return int số liên kết vừa tạo */
    public function run(): int
    {
        if (! self::enabled()) {
            return 0;
        }

        $channels = ChromeAccount::query()->where('enabled', true)->pluck('social_account_id')->all();

        if ($channels === []) {
            return 0;
        }

        $created = 0;

        foreach (AutoProduct::query()->where('enabled', true)->orderBy('code')->get() as $product) {
            $shopIds = self::hubShopIds($product);

            if ($shopIds === []) {
                continue;
            }

            $codes = CartRules::quyCachCodes($product);

            if (count($codes) !== 1) {
                continue;
            }

            $shops = ShopProduct::query()
                ->whereIn('social_account_id', $channels)
                ->whereIn('product_id', $shopIds)
                ->get();

            // Một sản phẩm hub có thể gắn nhiều listing (mỗi shop/kênh một id). Kênh nào khớp đúng 1 listing thì gắn;
            // khớp từ 2 trở lên (vd. cùng shop có bản thường + hàng tặng) là mơ hồ → bỏ qua, để chủ app chọn tay.
            foreach ($shops->groupBy('social_account_id') as $perChannel) {
                if ($perChannel->unique('product_id')->count() !== 1) {
                    continue;
                }

                if ($this->attach($product, $codes[0], $perChannel->first())) {
                    $created++;
                }
            }
        }

        return $created;
    }

    /**
     * Các listing Shop chủ app gắn cho mã này trong hub: shop_product_id (cũ, listing chính) + shop_product_ids (nhiều shop/kênh).
     *
     * @return list<string> rỗng = chưa chọn / không hợp lệ / kho cảnh chung
     */
    public static function hubShopIds(AutoProduct $product): array
    {
        $facts = is_array($product->facts) ? $product->facts : [];

        if (($facts['loai'] ?? null) === 'kho-chung') {
            return [];
        }

        $raw = [$facts['shop_product_id'] ?? null, ...(is_array($facts['shop_product_ids'] ?? null) ? $facts['shop_product_ids'] : [])];
        $ids = [];

        foreach ($raw as $id) {
            $id = is_int($id) ? (string) $id : $id;

            if (is_string($id) && preg_match(ShopSync::ID_PATTERN, $id) === 1) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private function attach(AutoProduct $product, ?string $quyCach, ShopProduct $shop): bool
    {
        if ($shop->missing || $shop->hidden) {
            return false;   // chưa xét: hiện lại / có lại trong shop thì lượt sau gắn
        }

        $key = [
            'social_account_id' => (string) $shop->social_account_id,
            'auto_product_id' => (string) $product->code,
            'quy_cach' => $quyCach ?? '',
            'shop_product_id' => (string) $shop->product_id,
        ];

        if (DB::table(self::TABLE)->where($key)->exists()) {
            return false;
        }

        $name = self::cartName($product, $quyCach) ?? CartRules::suggestName((string) $shop->title);

        if ($name === '') {
            return false;
        }

        try {
            return DB::transaction(function () use ($key, $product, $quyCach, $shop, $name): bool {
                $taken = ProductLink::slot($key['social_account_id'], $key['auto_product_id'], $quyCach)->exists();
                $now = now();
                $recorded = DB::table(self::TABLE)->insertOrIgnore([...$key, 'attached' => ! $taken, 'created_at' => $now, 'updated_at' => $now]);

                if ($taken || $recorded === 0) {
                    return false;
                }

                ProductLink::query()->create([
                    'social_account_id' => $key['social_account_id'],
                    'auto_product_id' => $key['auto_product_id'],
                    'quy_cach' => $quyCach,
                    'shop_product_id' => $key['shop_product_id'],
                    'display_name' => $name,
                    'auto_attached' => true,
                ]);

                Log::info('Giỏ hàng: tự gắn theo lựa chọn trong hub.', [...$key, 'product' => $product->short_name]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;   // chủ app vừa chọn tay cùng lúc: giữ lựa chọn của chủ app
        }
    }

    /** ten_gio của hub (chuỗi, hoặc {quy_cach: tên, "": tên chung}) nếu dài 1..30 ký tự. */
    private static function cartName(AutoProduct $product, ?string $quyCach): ?string
    {
        $raw = (is_array($product->facts) ? $product->facts : [])['ten_gio'] ?? null;

        if (is_array($raw)) {
            $raw = HubText::cartName($raw[$quyCach ?? ''] ?? null) ?? ($raw[''] ?? null);
        }

        return HubText::cartName($raw);
    }
}
