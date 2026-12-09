<?php

declare(strict_types=1);

namespace App\Fork\AutoPost;

use Symfony\Component\Process\Process;

/**
 * Chạy Windows Explorer. Tách riêng để test thay bằng bản giả (không mở cửa sổ thật);
 * ngoài Windows thì không làm gì.
 */
class ExplorerLauncher
{
    /** @param list<string> $args Tham số đưa cho explorer.exe (mỗi phần tử một tham số). */
    public function run(array $args): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        // Phải chờ explorer.exe chạy xong (nó chỉ báo Explorer đang chạy mở cửa sổ rồi thoát ngay):
        // nếu chỉ start() thì hết request PHP giết nó trước khi kịp mở. Nó trả mã 1 cả khi mở được: không xét mã.
        (new Process(['explorer.exe', ...$args]))->setTimeout(15)->run();
    }
}
