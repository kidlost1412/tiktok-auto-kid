<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Http;

use App\Fork\AutoPost\ExplorerLauncher;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Nút "Mở thư mục" của mọi video: mở File Explorer, chọn sẵn file. Đường dẫn chỉ lấy từ DB, không nhận từ request. */
final class VideoFolderController extends Controller
{
    use ScopesToOwner;

    public function open(Request $request, AutoVideo $video, ExplorerLauncher $explorer): JsonResponse
    {
        $this->authorizeOwner($request);
        $path = trim((string) $video->path);

        if ($path === '') {
            return response()->json(['ok' => false, 'error' => 'Video này chưa có đường dẫn file.'], 422);
        }

        if (is_file($path)) {
            $explorer->run(['/select,'.self::win($path)]);

            return response()->json(['ok' => true]);
        }

        // File không còn (đã dời / xoá): mở thư mục gần nhất còn tồn tại.
        $dir = dirname($path);

        while (! is_dir($dir)) {
            $up = dirname($dir);

            if ($up === $dir) {
                return response()->json(['ok' => false, 'error' => 'Không tìm thấy file lẫn thư mục của video này (ổ đĩa đang tắt hoặc đã đổi tên?).'], 422);
            }

            $dir = $up;
        }

        $explorer->run([self::win($dir)]);

        return response()->json(['ok' => true, 'message' => 'File video không còn nữa, đã mở thư mục gần nhất: '.self::win($dir)]);
    }

    /** Explorer cần dấu gạch ngược. */
    private static function win(string $path): string
    {
        return str_replace('/', '\\', $path);
    }
}
