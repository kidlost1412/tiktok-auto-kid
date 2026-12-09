<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fork_auto_accounts', function (Blueprint $table): void {
            // Gói gu của hub mà kênh này đăng. NULL = gu mặc định của hub; nhiều phần tử = xen kẽ.
            $table->json('gu_codes')->nullable();
            // Lúc chủ app đổi gu gần nhất (hub ưu tiên dựng gu mới chọn trong 24 giờ).
            $table->timestamp('gu_changed_at')->nullable();
        });

        Schema::table('fork_auto_videos', function (Blueprint $table): void {
            // Gói gu video thuộc về. NULL = video cũ, tính là gu mặc định.
            $table->string('gu', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('fork_auto_videos', function (Blueprint $table): void {
            $table->dropColumn('gu');
        });

        Schema::table('fork_auto_accounts', function (Blueprint $table): void {
            $table->dropColumn(['gu_codes', 'gu_changed_at']);
        });
    }
};
