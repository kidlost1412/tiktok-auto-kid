<?php

declare(strict_types=1);

namespace App\Fork\AutoPost;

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

        // Dòng lệnh tự viết, đưa thẳng cho Windows (bypass_shell): Symfony Process bọc cả `/select,<đường dẫn có dấu cách>`
        // trong ngoặc kép, explorer không hiểu và mở thư mục Documents.
        $p = proc_open(self::commandLine($args), [], $pipes, null, null, ['bypass_shell' => true]);

        // Phải chờ explorer.exe thoát (nó chỉ nhờ Explorer đang chạy mở cửa sổ): nếu không, hết request là bị giết trước khi kịp mở.
        if (is_resource($p)) {
            proc_close($p);
        }
    }

    /** `explorer.exe /select,"D:\a b\x.mp4"` hoặc `explorer.exe "D:\a b"`. Đường dẫn Windows không chứa dấu ". */
    public static function commandLine(array $args): string
    {
        return 'explorer.exe '.implode(' ', array_map(
            fn (string $a): string => str_starts_with($a, '/select,') ? '/select,"'.substr($a, 8).'"' : '"'.$a.'"',
            $args,
        ));
    }
}
