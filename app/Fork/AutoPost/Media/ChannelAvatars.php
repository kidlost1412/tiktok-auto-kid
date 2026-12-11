<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Media;

use App\Enums\SocialAccount\Platform;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Ảnh đại diện kênh TikTok do tiện ích báo về: tải vào storage/app/public/avatars (Caddy phục vụ /storage/*)
 * rồi ghi đường dẫn vào social_accounts.avatar_url, nơi mọi thành phần ảnh đại diện của app đã đọc.
 */
final class ChannelAvatars
{
    /** Làm mới ảnh nhiều nhất mỗi chừng này giờ (tiện ích gửi hello mỗi ~1 phút). */
    private const int REFRESH_HOURS = 24;

    public static function needsRefresh(SocialAccount $account): bool
    {
        if (blank($account->getRawOriginal('avatar_url'))) {
            return true;
        }

        $at = data_get($account->meta, 'avatar_synced_at');

        return ! is_string($at) || now()->diffInHours($at, false) < -self::REFRESH_HOURS;
    }

    /** Kênh đang cần ảnh: chưa có ảnh, hoặc chủ app vừa bấm "Lấy lại avatar" (meta.avatar_wanted_at). */
    public static function isWanted(SocialAccount $account): bool
    {
        return blank($account->getRawOriginal('avatar_url')) || filled(data_get($account->meta, 'avatar_wanted_at'));
    }

    /**
     * Kênh TikTok (chưa xoá) của tài khoản cần tiện ích lấy ảnh công khai, yêu cầu bấm tay xếp trước. Tiện ích xử lý vài kênh mỗi lượt.
     *
     * @return list<array{username: string}>
     */
    public static function wantedList(string $accountId, int $limit = 6): array
    {
        return self::scope($accountId)
            ->where(fn ($q) => $q->whereNull('avatar_url')->orWhere('avatar_url', '')->orWhereNotNull('meta->avatar_wanted_at'))
            ->orderByRaw('case when avatar_url is null or avatar_url = \'\' then 1 else 0 end')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('username')
            ->map(fn ($u): array => ['username' => (string) $u])
            ->values()
            ->all();
    }

    public static function findWanted(string $accountId, string $username): ?SocialAccount
    {
        return self::scope($accountId)->whereRaw('lower(username) = ?', [mb_strtolower($username)])->first();
    }

    private static function scope(string $accountId): Builder
    {
        return SocialAccount::query()->withoutGlobalScopes()
            ->whereIn('workspace_id', Workspace::query()->where('account_id', $accountId)->pluck('id'))
            ->where('platform', Platform::TikTok->value)
            ->whereNull('archived_at')
            ->whereNotNull('username')
            ->where('username', '!=', '');
    }

    /**
     * Dự phòng khi tiện ích chưa kịp báo ảnh: app tự đọc trang công khai của kênh (chạy ở lịch nền, không ở request trang).
     * Timeout ngắn, lỗi thì im lặng (giao diện dùng chữ cái đầu) và giãn dần 6h → 12h → … tối đa 3 ngày.
     */
    public function fetchPublic(SocialAccount $account): bool
    {
        $username = (string) $account->username;
        $url = null;

        try {
            $res = Http::timeout(6)->connectTimeout(4)->withoutRedirecting()
                ->withHeaders(['User-Agent' => RemoteImage::USER_AGENT])
                ->get('https://www.tiktok.com/@'.rawurlencode($username));

            if ($res->ok() && preg_match('#<script id="__UNIVERSAL_DATA_FOR_REWIND__"[^>]*>(.*?)</script>#s', $res->body(), $m) === 1) {
                $user = (json_decode($m[1], true)['__DEFAULT_SCOPE__']['webapp.user-detail'] ?? [])['userInfo']['user'] ?? null;
                $same = is_array($user) && strtolower((string) ($user['uniqueId'] ?? '')) === strtolower($username);
                $url = $same ? ($user['avatarLarger'] ?? $user['avatarMedium'] ?? $user['avatarThumb'] ?? null) : null;
            }
        } catch (\Throwable) {
            // mạng lỗi: coi như chưa lấy được
        }

        if (is_string($url) && $this->store($account, $url)) {
            return true;
        }

        $fails = (int) data_get($account->meta, 'avatar_fetch_fails', 0) + 1;
        $account->forceFill(['meta' => [...(array) $account->meta, 'avatar_fetch_fails' => $fails, 'avatar_fetch_at' => now()->toIso8601String()]])->save();

        return false;
    }

    /** Kênh TikTok chưa có ảnh và đã qua thời gian giãn sau lần lấy lỗi trước. */
    public static function dueForFetch(int $limit = 5): Collection
    {
        return SocialAccount::query()->withoutGlobalScopes()
            ->where('platform', Platform::TikTok->value)->whereNull('archived_at')
            ->whereNotNull('username')->where('username', '!=', '')
            ->where(fn ($q) => $q->whereNull('avatar_url')->orWhere('avatar_url', ''))
            ->get()
            ->filter(function (SocialAccount $a): bool {
                $at = data_get($a->meta, 'avatar_fetch_at');
                $wait = min(72, 6 * 2 ** max(0, (int) data_get($a->meta, 'avatar_fetch_fails', 0) - 1));

                return ! is_string($at) || now()->diffInHours($at, false) <= -$wait;
            })
            ->take($limit)->values();
    }

    public function store(SocialAccount $account, ?string $url): bool
    {
        if (! RemoteImage::allowed($url)) {
            return false;
        }

        $img = RemoteImage::fetch((string) $url);

        if ($img === null) {
            return false;
        }

        $disk = Storage::disk('public');
        $path = 'avatars/tiktok-'.$account->id.'-'.substr(md5($img['body']), 0, 8).'.'.$img['ext'];
        $old = $account->getRawOriginal('avatar_url');

        $disk->put($path, $img['body']);

        if (is_string($old) && $old !== $path && str_starts_with($old, 'avatars/tiktok-')) {
            $disk->delete($old);
        }

        $meta = [...(array) $account->meta, 'avatar_synced_at' => now()->toIso8601String()];
        unset($meta['avatar_wanted_at'], $meta['avatar_fetch_fails'], $meta['avatar_fetch_at']);

        $account->forceFill(['avatar_url' => $path, 'meta' => $meta])->save();

        return true;
    }
}
