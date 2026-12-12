<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Http;

use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Rieng\RiengMusic;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Nhạc trong hộp Đăng hàng loạt của Kho riêng: nhạc mặc định của thư mục video, danh sách bài, nghe thử. */
final class RiengMusicController extends Controller
{
    use ScopesToOwner;

    private const array MIME = [
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav',
        'ogg' => 'audio/ogg', 'flac' => 'audio/flac', 'opus' => 'audio/ogg',
    ];

    /** Nhạc mặc định của hộp Đăng hàng loạt: kho nhạc của video đầu tiên (trong các video chọn) được ghép nhạc; null = không có. */
    public function defaults(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $ids = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['integer']])['ids'];
        $videos = AutoVideo::query()->whereIn('id', $ids)->where('source', AutoVideo::SOURCE_RIENG)->orderBy('id')->get();
        $wanting = $videos->filter(fn (AutoVideo $v): bool => RiengMusic::wants($v));
        $libs = $wanting->map(fn (AutoVideo $v): array => RiengMusic::library($v))->unique('dir');
        $lib = $libs->first();
        // Một kho nhạc cho cả lượt: chỉ khi mọi video đều ghép nhạc và chung một kho; lẫn lộn thì để từng video theo thư mục của nó.
        $single = $wanting->count() === $videos->count() && $libs->count() === 1 && $lib['dir'] !== null;

        return response()->json([
            'ok' => true,
            'music' => $single ? ['enabled' => true] + $lib : null,
            'wants' => $wanting->count(),
            'total' => $videos->count(),
        ]);
    }

    /** Kho nhạc chung + số bài trong đó. */
    public function showShared(Request $request, RiengMusic $music): JsonResponse
    {
        $this->authorizeOwner($request);
        $s = RiengMusic::shared();

        return response()->json(['ok' => true, 'music' => $s, 'tracks' => count($music->tracks($s['dir']))]);
    }

    /** Lưu kho nhạc chung: thư mục nhạc (phải có bài), thay hẳn hay trộn, mức giảm dB. dir rỗng = bỏ kho nhạc. */
    public function saveShared(Request $request, RiengMusic $music): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $this->validateLibrary($request);

        if (($err = $this->dirError($music, $data['dir'] ?? null)) !== null) {
            return response()->json(['ok' => false, 'error' => $err], 422);
        }

        $saved = RiengMusic::saveShared($data);

        return response()->json(['ok' => true, 'music' => $saved, 'tracks' => count($music->tracks($saved['dir']))]);
    }

    /** Kho nhạc riêng của một thư mục con (dir rỗng = bỏ, quay về kho chung). */
    public function saveSub(Request $request, RiengFolder $folder, RiengMusic $music): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $this->validateLibrary($request) + $request->validate(['sub' => ['required', 'string', 'max:500']]);
        $sub = $this->cleanSub((string) $data['sub']);

        if ($sub === null) {
            return response()->json(['ok' => false, 'error' => 'Thư mục con không hợp lệ.'], 422);
        }

        if (($err = $this->dirError($music, $data['dir'] ?? null)) !== null) {
            return response()->json(['ok' => false, 'error' => $err], 422);
        }

        $all = (array) $folder->sub_music;
        $c = RiengMusic::clean($data);

        if ($c['dir'] === null) {
            unset($all[$sub]);
        } else {
            $all[$sub] = $c;
        }

        $folder->forceFill(['sub_music' => $all === [] ? null : $all])->save();

        return response()->json(['ok' => true, 'music' => $c['dir'] === null ? null : $c]);
    }

    /** Tạo thư mục "ghép nhạc" trong một thư mục con để anh kéo video vào. */
    public function makeFolder(Request $request, RiengFolder $folder): JsonResponse
    {
        $this->authorizeOwner($request);
        $sub = $this->cleanSub((string) $request->validate(['sub' => ['required', 'string', 'max:500']])['sub']);
        $root = rtrim((string) $folder->path, '/\\');

        if ($sub === null || ! is_dir($root)) {
            return response()->json(['ok' => false, 'error' => 'Không mở được thư mục này (ổ đĩa đang tắt hoặc đã đổi tên?).'], 422);
        }

        $path = $root.'/'.$sub.'/ghép nhạc';

        if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
            return response()->json(['ok' => false, 'error' => 'Chưa tạo được thư mục "ghép nhạc".'], 422);
        }

        return response()->json(['ok' => true, 'path' => str_replace('/', '\\', $path)]);
    }

    /** Đặt "ghép nhạc" cho nhiều video đã chọn: true = có, false = không, null = theo thư mục. */
    public function setVideos(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:1000'], 'ids.*' => ['integer'], 'music' => ['present', 'nullable', 'boolean']]);
        $n = 0;

        AutoVideo::query()->whereIn('id', $data['ids'])->where('source', AutoVideo::SOURCE_RIENG)->each(function (AutoVideo $v) use ($data, &$n): void {
            $meta = (array) $v->meta;

            if ($data['music'] === null) {
                unset($meta['music']);
            } else {
                $meta['music'] = (bool) $data['music'];
            }

            $v->forceFill(['meta' => $meta])->save();
            $n++;
        });

        return response()->json(['ok' => true, 'count' => $n]);
    }

    /** Bài nhạc của một thư mục + thứ tự bốc cố định theo seed (giao diện và máy chủ chia nhạc y hệt nhau). */
    public function tracks(Request $request, RiengMusic $music): JsonResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['dir' => ['required', 'string', 'max:500'], 'seed' => ['nullable', 'integer']]);
        $tracks = $music->list(trim($data['dir']));

        return response()->json(['ok' => true, 'tracks' => $tracks, 'plan' => RiengMusic::plan(array_column($tracks, 'rel'), (int) ($data['seed'] ?? 0))]);
    }

    /** Nghe thử một bài: chỉ file nhạc nằm trong thư mục nhạc đã chọn (Range do BinaryFileResponse lo). */
    public function listen(Request $request, RiengMusic $music): BinaryFileResponse
    {
        $this->authorizeOwner($request);
        $file = $music->resolveIn(trim((string) $request->query('dir', '')), (string) $request->query('rel', ''));
        abort_if($file === null, 404);

        return response()->file($file, ['Content-Type' => self::MIME[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'audio/mpeg', 'Cache-Control' => 'private, max-age=600']);
    }

    /** @return array<string, mixed> */
    private function validateLibrary(Request $request): array
    {
        return $request->validate([
            'dir' => ['nullable', 'string', 'max:500'],
            'mode' => ['required', 'in:'.RiengMusic::MODE_REPLACE.','.RiengMusic::MODE_MIX],
            'gain_db' => ['required', 'integer', 'between:-40,0'],
        ]);
    }

    private function dirError(RiengMusic $music, ?string $dir): ?string
    {
        $dir = trim((string) $dir);

        return $dir === '' || $music->hasTracks($dir) ? null : 'Thư mục nhạc này không có bài nào (mp3, m4a, wav...).';
    }

    /** Đường dẫn thư mục con an toàn ('/' ngăn cách, không '..'); null = không hợp lệ. */
    private function cleanSub(string $sub): ?string
    {
        $sub = trim(str_replace('\\', '/', $sub), '/');

        return $sub === '' || preg_match('#(^|/)\.\.?(/|$)|[:*?"<>|]#', $sub) === 1 ? null : $sub;
    }
}
