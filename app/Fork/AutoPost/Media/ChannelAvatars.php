<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Media;

use App\Enums\SocialAccount\Platform;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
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
        unset($meta['avatar_wanted_at']);

        $account->forceFill(['avatar_url' => $path, 'meta' => $meta])->save();

        return true;
    }
}
