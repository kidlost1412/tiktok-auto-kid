<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Shop;

use App\Fork\AutoPost\Media\ProductImages;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use Illuminate\Support\Collection;

/**
 * Danh sách sản phẩm trong hộp "Chỉnh kênh", nhìn từ MỘT kênh: ảnh và tên giỏ là của giỏ kênh đó (không mượn của kênh khác).
 * Kênh chưa gắn giỏ cho sản phẩm thì linked = false (nghĩa là kênh không bán sản phẩm đó, không phải lỗi).
 */
final class ChannelProductOptions
{
    /**
     * @param  list<string>  $accountIds
     * @return array<string, list<array{code: string, name: string, linked: bool, cart_name: ?string, cart_title: ?string, image: ?string, auto_attached: bool, cart_href: string}>> khoá là social_account_id
     */
    public static function forAccounts(array $accountIds): array
    {
        $products = AutoProduct::query()->where('enabled', true)->orderBy('short_name')->get();
        $links = ProductLink::query()->whereIn('social_account_id', $accountIds)->get()->groupBy('social_account_id');
        $shop = ShopProduct::query()->whereIn('social_account_id', $accountIds)
            ->whereIn('product_id', $links->flatten(1)->pluck('shop_product_id')->unique()->all())
            ->get()->keyBy(fn (ShopProduct $p): string => $p->social_account_id.'|'.$p->product_id);

        $out = [];

        foreach ($accountIds as $id) {
            /** @var Collection<int, ProductLink> $mine */
            $mine = $links[$id] ?? collect();
            $out[$id] = $products->map(function (AutoProduct $p) use ($mine, $shop, $id): array {
                $ofCode = $mine->where('auto_product_id', $p->code);
                $link = $ofCode->first(fn (ProductLink $l): bool => blank($l->quy_cach)) ?? $ofCode->first();
                $card = $link ? ($shop[$id.'|'.$link->shop_product_id] ?? null) : null;

                return [
                    'code' => (string) $p->code,
                    'name' => (string) ($p->short_name ?: $p->name),
                    'linked' => $link !== null,
                    'cart_name' => $link ? (string) $link->display_name : null,
                    'cart_title' => $card?->title,
                    'image' => ProductImages::url($card),
                    'auto_attached' => (bool) ($link?->auto_attached ?? false),
                    'cart_href' => route('fork.auto.gio-hang', ['kenh' => $id], false),
                ];
            })->values()->all();
        }

        return $out;
    }
}
