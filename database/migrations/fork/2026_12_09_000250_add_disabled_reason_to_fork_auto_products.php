<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fork_auto_products', function (Blueprint $table): void {
            // Vì sao sản phẩm đang tắt: user (chủ app tắt) / deleted (đã xoá) / missing_folder (thư mục hub biến mất). NULL = bật hoặc không rõ.
            $table->string('disabled_reason', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fork_auto_products', function (Blueprint $table): void {
            $table->dropColumn('disabled_reason');
        });
    }
};
