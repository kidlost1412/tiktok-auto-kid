<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutoProduct extends Model
{
    protected $table = 'fork_auto_products';

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** Giá trị disabled_reason: chủ app tắt / đã xoá / thư mục hub biến mất. */
    public const string OFF_USER = 'user';

    public const string OFF_DELETED = 'deleted';

    public const string OFF_MISSING_FOLDER = 'missing_folder';

    /** Lý do tắt bằng chữ cho chủ app. */
    public function disabledReasonText(): string
    {
        return match ($this->disabled_reason) {
            self::OFF_USER => 'anh đã tắt',
            self::OFF_DELETED, self::OFF_MISSING_FOLDER => 'sản phẩm đã xoá ở Xưởng',
            default => 'không rõ lý do',
        };
    }

    /** Sản phẩm đã bị xoá ở Xưởng (hoặc xoá trong app): không còn hồ sơ để đăng, khác với tắt tay. */
    public function isGone(): bool
    {
        return ! $this->enabled && in_array($this->disabled_reason, [self::OFF_DELETED, self::OFF_MISSING_FOLDER], true);
    }

    protected function casts(): array
    {
        return [
            'facts' => 'array',
            'quy_cach' => 'array',
            'enabled' => 'boolean',
            'cover_images' => 'array',
            'hashtags' => 'array',
            'hashtag_pick' => 'integer',
        ];
    }

    public function videos(): HasMany
    {
        return $this->hasMany(AutoVideo::class, 'product_code', 'code');
    }
}
