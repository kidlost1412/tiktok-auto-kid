<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fork_product_links', function (Blueprint $table): void {
            // Liên kết do máy tự gắn theo lựa chọn trong hub (không phải chủ app chọn tay ở trang Giỏ hàng).
            $table->boolean('auto_attached')->default(false);
        });

        // Liên kết cũ do máy tự gắn: có dòng ghi nhận "attached" cùng kênh, mã, quy cách và sản phẩm Shop.
        DB::table('fork_product_links as l')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('fork_cart_auto_attach as a')
                ->whereColumn('a.social_account_id', 'l.social_account_id')
                ->whereColumn('a.auto_product_id', 'l.auto_product_id')
                ->whereColumn('a.shop_product_id', 'l.shop_product_id')
                ->whereRaw("coalesce(a.quy_cach, '') = coalesce(l.quy_cach, '')")
                ->where('a.attached', true))
            ->update(['auto_attached' => true]);
    }

    public function down(): void
    {
        Schema::table('fork_product_links', function (Blueprint $table): void {
            $table->dropColumn('auto_attached');
        });
    }
};
