<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Http;

use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\Bytes;
use App\Fork\AutoPost\Scheduling\Trash;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Thùng rác video (JSON): xem, khôi phục, xoá hẳn từng video hoặc dọn sạch. Chỉ chủ app. */
final class TrashController extends Controller
{
    use ScopesToOwner;

    public function index(Request $request, Trash $trash): JsonResponse
    {
        $this->authorizeOwner($request);

        return response()->json(['days' => Trash::days(), 'choices' => Trash::CHOICES, ...Trash::totals(), 'items' => $trash->list()]);
    }

    public function restore(Request $request, AutoVideo $video, Trash $trash): JsonResponse
    {
        $this->authorizeOwner($request);

        return $this->run(fn (): string => $trash->restore($video));
    }

    public function purge(Request $request, AutoVideo $video, Trash $trash): JsonResponse
    {
        $this->authorizeOwner($request);

        return $this->run(function () use ($trash, $video): string {
            $trash->purge($video);

            return 'Đã xoá hẳn video khỏi app.';
        });
    }

    public function days(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        return response()->json(['ok' => true, 'days' => Trash::days()]);
    }

    public function setDays(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['days' => ['required', 'integer', 'in:'.implode(',', Trash::CHOICES)]]);
        Trash::setDays((int) $data['days']);

        return response()->json(['ok' => true, 'days' => Trash::days()]);
    }

    public function purgeAll(Request $request, Trash $trash): JsonResponse
    {
        $this->authorizeOwner($request);
        $t = $trash->purgeAll();
        $size = Bytes::human($t['bytes']);

        return response()->json(['ok' => true, ...$t, 'message' => $t['count'] > 0 ? "Đã xoá vĩnh viễn {$t['count']} video".($t['bytes'] > 0 ? ", giải phóng {$size}" : '') : 'Thùng rác đã trống.']);
    }

    /** @param  callable(): string  $fn */
    private function run(callable $fn): JsonResponse
    {
        try {
            return response()->json(['ok' => true, 'message' => $fn()]);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
