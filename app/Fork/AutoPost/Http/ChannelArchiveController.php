<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Http;

use App\Enums\SocialAccount\Platform;
use App\Fork\AutoPost\Channels\ChannelArchive;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** "Xoá kênh khỏi app", "Lấy lại avatar" và trang chỉ-xem "Kênh đã xoá". */
final class ChannelArchiveController
{
    use ScopesToOwner;

    /** Số bài đã đăng hiện tối đa cho mỗi kênh đã xoá. */
    private const int POSTED_LIMIT = 200;

    /** Hộp xác nhận hỏi trước: bao nhiêu video về kho, bao nhiêu bài còn trên TikTok. */
    public function preview(Request $request, string $socialAccount, ChannelArchive $archive): JsonResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);

        return response()->json($archive->summary($account));
    }

    public function destroy(Request $request, string $socialAccount, ChannelArchive $archive): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);
        $name = '@'.($account->username ?: $account->display_name);

        try {
            $r = $archive->archive($account);
        } catch (Throwable $e) {
            report($e);

            return back()->with('flash.error', 'Chưa xoá được '.$name.': '.$e->getMessage());
        }

        return redirect('/auto')->with('flash.success', 'Đã xoá '.$name.' khỏi app. '.$r['released'].' video đã về kho'
            .($r['on_tiktok'] > 0 ? '; '.$r['on_tiktok'].' bài đã hẹn trên TikTok vẫn còn ở đó (xoá trong TikTok Studio nếu không muốn đăng).' : '.')
            .' Lịch sử bài đã đăng xem ở "Kênh đã xoá".');
    }

    public function refreshAvatar(Request $request, string $socialAccount, ChannelArchive $archive): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);
        $archive->forgetAvatar($account);

        return back()->with('flash.success', 'Đã xoá ảnh đại diện cũ. Chrome sẽ tự lấy ảnh mới của kênh này trong ít phút (Chrome phải đang mở và đã ghép với app); ảnh hiện ra khi tải lại trang.');
    }

    public function index(Request $request): Response
    {
        $owner = $this->authorizeOwner($request);

        $accounts = SocialAccount::query()->withoutGlobalScopes()
            ->whereIn('workspace_id', Workspace::query()->where('account_id', $owner)->pluck('id'))
            ->where('platform', Platform::TikTok->value)
            ->whereNotNull('archived_at')
            ->orderByDesc('archived_at')
            ->get();

        return Inertia::render('fork/KenhDaXoa', [
            'channels' => $accounts->map(fn (SocialAccount $a): array => [
                'id' => (string) $a->id,
                'username' => $a->username,
                'display_name' => $a->display_name,
                'avatar_url' => $a->avatar_url,
                'archived_at' => $a->archived_at?->toIso8601String(),
                'videos' => $this->posted($a),
            ])->values()->all(),
        ]);
    }

    /** @return array{total: int, items: list<array<string, mixed>>} */
    private function posted(SocialAccount $a): array
    {
        $q = AutoVideo::query()->livePosted()->where('social_account_id', $a->id);

        return [
            'total' => (clone $q)->count(),
            'items' => $q->orderByDesc('posted_at')->limit(self::POSTED_LIMIT)->get()->map(function (AutoVideo $v): array {
                $l = (array) data_get($v->stats, 'latest', []);
                $link = data_get($v->stats, 'link');
                $caption = trim((string) preg_replace('/\s+/u', ' ', (string) $v->caption));

                return [
                    'id' => $v->id,
                    'path' => $v->path,
                    'caption' => $caption === '' ? null : mb_strimwidth($caption, 0, 160, '…'),
                    'posted_at' => $v->posted_at?->toIso8601String(),
                    'views' => isset($l['views']) ? (int) $l['views'] : null,
                    'likes' => isset($l['likes']) ? (int) $l['likes'] : null,
                    'comments' => isset($l['comments']) ? (int) $l['comments'] : null,
                    'shares' => isset($l['shares']) ? (int) $l['shares'] : null,
                    'link' => is_string($link) && preg_match('#^https://#i', $link) === 1 ? $link : null,
                ];
            })->all(),
        ];
    }
}
