<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Media;

use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use Illuminate\Support\Collection;

/** Kết quả nạp sẵn của ProductImages::lookup(): trả URL ảnh cho video / mã sản phẩm mà không truy vấn thêm. */
final class ProductImageLookup
{
    /**
     * @param  Collection<int, ProductLink>  $links
     * @param  Collection<string, ShopProduct>  $shop
     * @param  array<string, string>  $hubPick  mã hub => ảnh listing Shop đã chọn ở Xưởng
     */
    public function __construct(private readonly Collection $links, private readonly Collection $shop, private readonly array $hubPick = []) {}

    /**
     * Ảnh giỏ của ĐÚNG kênh: khe (kênh, mã, quy cách) trước, không có thì khe khác cùng mã trên cùng kênh. Không bao giờ
     * mượn ảnh giỏ của kênh khác. Chưa biết kênh: ảnh chung (forCode). Kênh chưa có giỏ: null (giao diện hiện khung trống).
     */
    public function forSlot(?string $accountId, ?string $code, ?string $quyCach): ?string
    {
        if (blank($code)) {
            return null;
        }

        if ($accountId === null) {
            return $this->forCode($code);
        }

        $mine = $this->links->where('auto_product_id', $code)->where('social_account_id', $accountId);
        $exact = $mine->filter(fn (ProductLink $l): bool => ($l->quy_cach ?: null) === ($quyCach ?: null));

        foreach ($exact->concat($mine) as $l) {
            $p = $this->shop[$l->social_account_id.'|'.$l->shop_product_id] ?? null;

            if ($p !== null) {
                return ProductImages::url($p);
            }
        }

        return null;
    }

    /** Ảnh chung của sản phẩm khi chưa biết kênh: ảnh listing Shop đã chọn ở Xưởng (không bốc giỏ của một kênh nào). */
    public function forCode(?string $code): ?string
    {
        return $code === null ? null : ($this->hubPick[$code] ?? null);
    }

    /** Ảnh giỏ của một kênh theo mã hub (khe nào của mã đó có ảnh cũng được), chỉ các mã có ảnh. @return array<string, string> */
    public function byCodeFor(string $accountId): array
    {
        $out = [];

        foreach ($this->links->where('social_account_id', $accountId)->pluck('auto_product_id')->unique() as $code) {
            $url = $this->forSlot($accountId, (string) $code, null);

            if ($url !== null) {
                $out[(string) $code] = $url;
            }
        }

        return $out;
    }

    /** @return array<string, string> mã hub => ảnh chung (xem forCode) */
    public function byCode(): array
    {
        return $this->hubPick;
    }
}
