<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng;

/** Dung lượng đọc được cho người xem: "850 MB", "1,2 GB". */
final class Bytes
{
    public static function human(int $bytes): string
    {
        if ($bytes >= 1024 ** 3) {
            return number_format($bytes / 1024 ** 3, 1, ',', '.').' GB';
        }

        return number_format(max(0, $bytes) / 1024 ** 2, 0, ',', '.').' MB';
    }
}
