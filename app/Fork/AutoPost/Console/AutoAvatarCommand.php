<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Console;

use App\Fork\AutoPost\Media\ChannelAvatars;
use Illuminate\Console\Command;

final class AutoAvatarCommand extends Command
{
    protected $signature = 'fork:auto-avatar';

    protected $description = 'Tự lấy ảnh đại diện công khai cho kênh TikTok chưa có ảnh (tối đa vài kênh mỗi lượt, giãn cách khi lỗi)';

    public function handle(ChannelAvatars $avatars): int
    {
        $ok = 0;

        foreach (ChannelAvatars::dueForFetch() as $account) {
            $ok += $avatars->fetchPublic($account) ? 1 : 0;
        }

        $this->info("Đã lấy ảnh cho {$ok} kênh.");

        return self::SUCCESS;
    }
}
