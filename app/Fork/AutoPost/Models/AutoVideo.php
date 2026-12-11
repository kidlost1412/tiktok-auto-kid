<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Models;

use App\Fork\AutoPost\Rieng\RiengCovers;
use App\Models\Post;
use App\Models\SocialAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutoVideo extends Model
{
    public const NEW = 'new';

    public const SKIPPED = 'skipped';

    public const RESERVED = 'reserved';

    public const SCHEDULED = 'scheduled';

    public const POSTED = 'posted';

    public const FAILED = 'failed';

    /** Nguồn của video chủ app tự làm (thư mục "Kho riêng"): không bao giờ vào luồng tự đăng của hub. */
    public const SOURCE_RIENG = 'rieng';

    protected $table = 'fork_auto_videos';

    protected $guarded = [];

    protected static function booted(): void
    {
        // Video riêng bị xoá khỏi app: dọn ảnh bìa riêng của nó (file video của chủ không bao giờ bị đụng).
        static::deleting(function (self $v): void {
            if ($v->isRieng()) {
                app(RiengCovers::class)->forget((int) $v->id);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'batch_date' => 'date',
            'duration' => 'float',
            'hashtags' => 'array',
            'stats' => 'array',
            'meta' => 'array',
            'files_deleted_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'posted_at' => 'datetime',
            'stats_written_at' => 'datetime',
            'trashed_at' => 'datetime',
            'purged_at' => 'datetime',
        ];
    }

    /**
     * Bài đã thật sự lên TikTok: trạng thái posted và giờ đăng không ở tương lai.
     * (Video đã hẹn giờ sẵn có status posted nhưng posted_at là giờ hẹn, chưa tới.)
     *
     * @param  Builder<static>  $q
     */
    public function scopeLivePosted(Builder $q): Builder
    {
        return $q->where('status', self::POSTED)->where(fn ($w) => $w->whereNull('posted_at')->orWhere('posted_at', '<=', now()));
    }

    /**
     * Video `new` đủ điều kiện giữ chỗ để đăng (bộ lọc chung của reserveNext, PlanPreview,
     * cảnh báo sắp hết kho và thẻ "Kho" ở trang Tự động đăng). Lọc sản phẩm đang bật do nơi gọi tự thêm.
     *
     * @param  Builder<static>  $q
     */
    public function scopeEligibleNew(Builder $q): Builder
    {
        return $q->where('status', self::NEW)
            // Video riêng của chủ app chỉ đăng qua "Đăng hàng loạt", không bao giờ do planner tự lấy.
            ->where('source', '!=', self::SOURCE_RIENG)
            // Chủ app vừa "Bỏ xếp lịch" để sửa: chờ bấm "Cho xếp lịch lại".
            ->notHeld()
            // File mp4 của hub chưa có trên đĩa (chế độ API) thì chưa giữ chỗ.
            ->whereNull('files_deleted_at')
            // Không có caption do hub viết thì không đăng (chờ hub bổ sung, lần ingest sau cập nhật).
            ->whereNotNull('caption')->where('caption', '!=', '')
            // Kho chuẩn mới đã là bản sẵn sàng đăng; kiểu cũ chỉ đăng bản MIXKIT.
            ->where(fn ($w) => $w->whereIn('source', ['kho', 'hub'])->orWhere('file_name', 'like', '%\_MIXKIT\_%'))
            // Chế độ API: chỉ đăng video hub đã duyệt (có hub_id). Bản ghi cũ đọc từ thư mục có thể trùng
            // video hub (hub làm sạch metadata nên sha256 đổi) → không bao giờ đăng, tránh đăng 2 lần.
            ->when(filled(config('fork.auto.hub_api.key')), fn ($w) => $w->whereNotNull('hub_id'));
    }

    /**
     * Chỉ video thuộc một trong các gu `$set` (video gu NULL tính là gu mặc định `$default`). Dùng chung cho
     * reserveNext và PlanPreview để bộ lọc gu không lệch nhau.
     *
     * @param  Builder<static>  $q
     * @param  list<string>  $set
     */
    public function scopeOfGus(Builder $q, array $set, string $default): Builder
    {
        return $q->where(fn ($w) => $w->whereIn('gu', $set)->when(in_array($default, $set, true), fn ($x) => $x->orWhereNull('gu')));
    }

    /**
     * Bỏ video chủ app vừa "Bỏ xếp lịch" để sửa (meta.owner_hold, xem PostEdits).
     *
     * @param  Builder<static>  $q
     */
    public function scopeNotHeld(Builder $q): Builder
    {
        return $q->whereRaw("(meta->>'owner_hold') is null");
    }

    /**
     * Bỏ video riêng (source `rieng`); cột source không null (mặc định 'ra') nên so sánh trực tiếp là đủ.
     *
     * @param  Builder<static>  $q
     */
    public function scopeNotRieng(Builder $q): Builder
    {
        return $q->where('source', '!=', self::SOURCE_RIENG);
    }

    public function isRieng(): bool
    {
        return $this->source === self::SOURCE_RIENG;
    }

    /**
     * Bài posted nhưng giờ đăng còn ở tương lai: thực chất là "đã hẹn trên TikTok".
     *
     * @param  Builder<static>  $q
     */
    public function scopeHeldOnTikTok(Builder $q): Builder
    {
        return $q->where('status', self::POSTED)->where('posted_at', '>', now());
    }

    /**
     * Video riêng `new` đang bị giữ vì trùng video ĐÃ lên TikTok (đã đăng, hoặc hẹn giờ xong) mà anh chưa bấm "Vẫn đăng".
     * Cùng điều kiện với RiengInfo::sentDuplicate: video gốc còn trong DB, hoặc chỉ còn dấu vân tay (meta.sent_print).
     *
     * @param  Builder<static>  $q
     */
    public function scopeDuplicateHeld(Builder $q): Builder
    {
        return $q->where('status', self::NEW)
            ->whereRaw("coalesce(meta->>'dup_ok', 'false') <> 'true'")
            ->where(fn ($w) => $w
                ->whereRaw("coalesce(jsonb_typeof(meta->'sent_print') = 'object', false)")
                ->orWhereRaw("exists (select 1 from fork_auto_videos o where o.id::text = (fork_auto_videos.meta->>'duplicate_of') and (o.status = 'posted' or (o.status = 'scheduled' and exists (select 1 from fork_chrome_jobs j where j.post_id = o.post_id and j.state = 'posted' and j.mode = 'scheduled'))))"));
    }

    /** Video `new` còn lại sau khi bỏ video trùng đang chờ anh: "Chưa đăng" đúng nghĩa. */
    public function scopeNewNotHeld(Builder $q): Builder
    {
        return $q->where('status', self::NEW)->whereNot(fn ($w) => $w->duplicateHeld());
    }

    /** Biểu thức SQL cho trạng thái hiển thị (posted có giờ đăng ở tương lai => scheduled), để gom nhóm. */
    public static function effectiveStatusSql(): string
    {
        return "CASE WHEN status = 'posted' AND posted_at > '".now()->format('Y-m-d H:i:s')."' THEN 'scheduled' ELSE status END";
    }

    /** Trạng thái hiển thị: posted có giờ đăng ở tương lai được coi là scheduled. */
    public function effectiveStatus(): string
    {
        return $this->status === self::POSTED && $this->posted_at?->isFuture() ? self::SCHEDULED : (string) $this->status;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(AutoProduct::class, 'product_code', 'code');
    }

    public function socialAccount(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }
}
