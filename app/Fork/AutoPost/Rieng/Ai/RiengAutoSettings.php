<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Rieng\Ai;

use App\Fork\AutoPost\Models\AutoSetting;

/**
 * Cài đặt "Kho riêng tự đăng theo khung" (một JSON trong fork_auto_settings).
 *
 * - enabled: bật thì video riêng đủ điều kiện được Planner xếp vào giờ trống (trước video Xưởng).
 * - caption_mode: ai = ChatGPT viết caption từ nội dung video; kid = chủ app tự viết.
 * - empty_caption_ok: video chưa có caption vẫn đăng (TikTok cho bài không chữ).
 * - approve_first: caption AI phải được chủ app bấm "Duyệt" mới đăng.
 * - duplicates: ask = video trùng phải bấm "Vẫn đăng"; allow = cứ đăng (thẻ vẫn cảnh báo).
 * - model / effort / fast: model ChatGPT (Codex CLI), mức nghĩ và chế độ Fast (nhanh gấp đôi, tốn lượt hơn).
 */
final class RiengAutoSettings
{
    public const string KEY = 'rieng.auto';

    /**
     * Model ChatGPT trong Codex CLI (tên, mô tả và mức nghĩ theo `codex debug models`). Mọi model đều có chế độ Fast
     * (service_tier "fast": nhanh gấp đôi, tốn lượt hơn).
     *
     * @var array<string, array{name: string, note: string, efforts: list<string>}>
     */
    public const array MODELS = [
        'gpt-6-luna' => ['name' => 'GPT-6-Luna', 'note' => 'Nhanh, tiết kiệm, thử trước', 'efforts' => ['low', 'medium', 'high']],
        'gpt-6.1-terra' => ['name' => 'GPT-6.1 Terra', 'note' => 'Thử sau nếu Luna chưa chắc', 'efforts' => ['low', 'medium', 'high']],
    ];

    /** Bậc thang AI xem video: đúng 2 lần hỏi, Luna rồi Terra, không model nào khác. */
    public const array LADDER = ['gpt-6-luna', 'gpt-6.1-terra'];

    /** Mức nghĩ cao nhất được dùng (chủ app không muốn xhigh/max/ultra). */
    public const string MAX_EFFORT = 'high';

    /** Mức nghĩ (reasoning effort) của Codex, tên như trong Codex; chỉ tới High. */
    public const array EFFORTS = [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
    ];

    /** Kẹp mức nghĩ về tối đa High: mức cao hơn (xhigh/max/ultra) hay mức lạ đều thành High / mặc định. */
    public static function capEffort(string $effort): string
    {
        if (isset(self::EFFORTS[$effort])) {
            return $effort;
        }

        return in_array($effort, ['xhigh', 'max', 'ultra'], true) ? self::MAX_EFFORT : self::DEFAULTS['effort'];
    }

    public const array DEFAULTS = [
        'enabled' => false,
        'caption_mode' => 'ai',
        'empty_caption_ok' => true,
        'approve_first' => false,
        'duplicates' => 'ask',
        'model' => 'gpt-6-luna',
        'effort' => 'low',
        'fast' => false,
    ];

    /** @return array{enabled: bool, caption_mode: string, empty_caption_ok: bool, approve_first: bool, duplicates: string, model: string, effort: string, fast: bool} */
    public static function get(): array
    {
        $raw = json_decode((string) AutoSetting::read(self::KEY, '{}'), true);

        return self::clean(is_array($raw) ? $raw : []);
    }

    /**
     * Gộp thay đổi vào cài đặt hiện có rồi lưu.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public static function update(array $changes): array
    {
        $next = self::clean(array_merge(self::get(), array_intersect_key($changes, self::DEFAULTS)));
        AutoSetting::write(self::KEY, (string) json_encode($next, JSON_UNESCAPED_UNICODE));

        return $next;
    }

    /** Khoá cũ `folder_channels` (kênh theo thư mục, nay nằm ở fork_rieng_folders.social_account_id) nếu còn trong JSON thì bỏ qua. @param  array<string, mixed>  $in */
    private static function clean(array $in): array
    {
        $s = array_merge(self::DEFAULTS, $in);
        // Chỉ Luna / Terra (cũ lưu Sol hay model khác thì về Luna).
        $model = in_array($s['model'], self::LADDER, true) ? (string) $s['model'] : self::DEFAULTS['model'];

        return [
            'enabled' => (bool) $s['enabled'],
            'caption_mode' => in_array($s['caption_mode'], ['ai', 'kid'], true) ? $s['caption_mode'] : 'ai',
            'empty_caption_ok' => (bool) $s['empty_caption_ok'],
            'approve_first' => (bool) $s['approve_first'],
            'duplicates' => in_array($s['duplicates'], ['ask', 'allow'], true) ? $s['duplicates'] : 'ask',
            'model' => $model,
            'effort' => self::capEffort((string) $s['effort']),
            'fast' => (bool) $s['fast'],
        ];
    }

    /** @return list<string> */
    public static function ids(mixed $list): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($v): string => is_scalar($v) ? trim((string) $v) : '',
            is_array($list) ? $list : [],
        ), fn (string $v): bool => $v !== '' && preg_match('/^[A-Za-z0-9-]{1,64}$/', $v) === 1)));
    }
}
