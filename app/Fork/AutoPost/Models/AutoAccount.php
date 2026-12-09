<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Models;

use App\Fork\AutoPost\Scheduling\Planner;
use App\Models\SocialAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutoAccount extends Model
{
    public const EXPLORE = 'explore';

    public const OPTIMIZED = 'optimized';

    /** Nguồn video của kênh (cột video_source). */
    public const SOURCE_BOTH = 'both';

    public const SOURCE_RIENG = 'rieng';

    public const SOURCE_HUB = 'hub';

    public const SOURCES = [self::SOURCE_BOTH, self::SOURCE_RIENG, self::SOURCE_HUB];

    public function videoSource(): string
    {
        return in_array($this->video_source, self::SOURCES, true) ? (string) $this->video_source : self::SOURCE_BOTH;
    }

    /** Kênh nhận video Xưởng (tự tạo). */
    public function usesHub(): bool
    {
        return $this->videoSource() !== self::SOURCE_RIENG;
    }

    /** Kênh nhận video Kho riêng tự đăng theo khung. */
    public function usesRieng(): bool
    {
        return $this->videoSource() !== self::SOURCE_HUB;
    }

    /**
     * Chỉ giữ các sản phẩm mà kênh này được đăng. product_codes rỗng/NULL = không giới hạn.
     *
     * @param  array<string, mixed>  $allowed  mã sản phẩm => dữ liệu (kết quả CartRules::evaluate)
     * @return array<string, mixed>
     */
    public function limitProducts(array $allowed): array
    {
        $codes = $this->product_codes;

        if (! is_array($codes) || $codes === []) {
            return $allowed;
        }

        return array_intersect_key($allowed, array_flip(array_map('strval', $codes)));
    }

    /**
     * Các gói gu kênh này đăng. gu_codes rỗng/NULL = chỉ gu mặc định của hub.
     *
     * @return list<string>
     */
    public function guSet(string $default): array
    {
        $codes = is_array($this->gu_codes) ? array_values(array_unique(array_filter(array_map('strval', $this->gu_codes), fn (string $c): bool => $c !== ''))) : [];

        return $codes === [] ? [$default] : $codes;
    }

    /** Kênh đã xoá khỏi app (social_accounts.archived_at) không còn xuất hiện ở bất cứ truy vấn thường nào. */
    protected static function booted(): void
    {
        static::addGlobalScope('notArchived', fn (Builder $q) => $q->whereNotIn(
            'fork_auto_accounts.social_account_id',
            SocialAccount::query()->withoutGlobalScopes()->whereNotNull('archived_at')->select('id'),
        ));
    }

    protected $table = 'fork_auto_accounts';

    protected $primaryKey = 'social_account_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'mix_products' => 'boolean',
            'product_codes' => 'array',
            'gu_codes' => 'array',
            'gu_changed_at' => 'datetime',
            'daily_cap' => 'integer',
            'schedule_ahead_days' => 'integer',
            'window_start' => 'integer',
            'window_end' => 'integer',
            'preferred_hours' => 'array',
            'explore_ratio' => 'float',
            'products_synced_at' => 'datetime',
            'products_sync_requested_at' => 'datetime',
        ];
    }

    public function socialAccount(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    public function timezone(): string
    {
        return Planner::zone()->getName();
    }
}
