<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Hub;

use Illuminate\Support\Facades\Cache;

/**
 * Gói gu của hub (GET /trypost/gu), có nhớ đệm. Hub tắt thì dùng giá trị lần trước, chưa từng có thì `khoi-dau`.
 */
final class HubGu
{
    public const FALLBACK = 'khoi-dau';

    private const FRESH_KEY = 'fork-hub:gu:fresh';

    private const LAST_KEY = 'fork-hub:gu:last';

    /** Hub lỗi thì nghỉ ít phút rồi mới hỏi lại, để mỗi lượt giữ chỗ không chờ timeout. */
    private const RETRY_AFTER = 120;

    /** @return array{mac_dinh: string, goi: list<array<string, mixed>>} */
    public function catalog(): array
    {
        $fresh = Cache::get(self::FRESH_KEY);

        if (is_array($fresh)) {
            return $fresh;
        }

        $got = null;

        if (HubApi::enabled() && ! Cache::has(self::FRESH_KEY.':down')) {
            $got = (new HubApi)->gu();
            $got === null && Cache::put(self::FRESH_KEY.':down', true, self::RETRY_AFTER);
        }

        if ($got === null) {
            $last = Cache::get(self::LAST_KEY);

            return is_array($last) ? $last : ['mac_dinh' => self::FALLBACK, 'goi' => []];
        }

        Cache::put(self::FRESH_KEY, $got, 600);
        Cache::forever(self::LAST_KEY, $got);

        return $got;
    }

    public function default(): string
    {
        return (string) ($this->catalog()['mac_dinh'] ?? self::FALLBACK) ?: self::FALLBACK;
    }
}
