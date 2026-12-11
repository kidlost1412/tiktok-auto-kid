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
        Schema::table('fork_rieng_folders', function (Blueprint $table): void {
            // Mỗi thư mục gốc đăng lên đúng một kênh; kế hoạch từng ngày: {"YYYY-MM-DD": "mix" | "<mã sản phẩm>"}.
            $table->uuid('social_account_id')->nullable()->index();
            $table->json('day_plan')->nullable();
        });

        // Mang dữ liệu cũ sang: thư mục chỉ chọn đúng một kênh trong "Kênh được đăng" thì dùng kênh đó.
        $raw = DB::table('fork_auto_settings')->where('key', 'rieng.auto')->value('value');
        $map = is_string($raw) ? (json_decode($raw, true)['folder_channels'] ?? []) : [];

        foreach (is_array($map) ? $map : [] as $folderId => $list) {
            $list = is_array($list) ? array_values(array_unique(array_filter($list, 'is_string'))) : [];

            if (is_numeric($folderId) && count($list) === 1) {
                DB::table('fork_rieng_folders')->where('id', (int) $folderId)->update(['social_account_id' => $list[0]]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('fork_rieng_folders', function (Blueprint $table): void {
            $table->dropColumn(['social_account_id', 'day_plan']);
        });
    }
};
