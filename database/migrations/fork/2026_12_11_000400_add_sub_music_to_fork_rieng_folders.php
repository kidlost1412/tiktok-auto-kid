<?php

declare(strict_types=1);

use App\Fork\AutoPost\Rieng\RiengMusic;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fork_rieng_folders', function (Blueprint $table): void {
            // Kho nhạc riêng của thư mục con: "<thư mục con>" => {dir, mode, gain_db}.
            $table->json('sub_music')->nullable();
        });

        // Ghép nhạc không còn cài theo thư mục gốc: cấu hình bật đầu tiên thành kho nhạc chung.
        RiengMusic::migrateLegacy();
    }

    public function down(): void
    {
        Schema::table('fork_rieng_folders', function (Blueprint $table): void {
            $table->dropColumn('sub_music');
        });
    }
};
