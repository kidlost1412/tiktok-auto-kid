<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Scheduling;

use App\Dto\MediaItem;
use App\Enums\Media\Type as MediaType;
use App\Enums\Post\CreatedVia;
use App\Enums\Post\PublishStatus;
use App\Enums\Post\ScheduleMode;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Fork\AutoPost\Hub\HubFiles;
use App\Fork\AutoPost\Hub\HubReporter;
use App\Fork\AutoPost\HubText;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductCover;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Persona\CoverStore;
use App\Fork\AutoPost\Persona\Hashtags;
use App\Fork\AutoPost\Rieng\RiengClean;
use App\Fork\AutoPost\Rieng\RiengCovers;
use App\Fork\AutoPost\Rieng\RiengMusic;
use App\Fork\AutoPost\Shop\CartRules;
use App\Fork\AutoPost\Shop\ShopSync;
use App\Models\Media;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Support\VideoDurationProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Đưa một video của hub vào hàng đợi thành bài TikTok hẹn giờ: tạo bài, chép file vào kho media,
 * rồi ghi AutoVideo. Tất cả trong một transaction; lỗi thì không để lại bài hay file thừa.
 */
final class PostBuilder
{
    public const string PRIVACY = 'PUBLIC_TO_EVERYONE';

    /**
     * @param  array{caption: string, hashtags: list<string>, source: string, product_name?: ?string}  $caption
     */
    public function build(SocialAccount $social, AutoVideo $video, array $caption, CarbonImmutable $slot, ?string $ownCover = null, ?string $productCover = null, array|false|null $musicChoice = null): Post
    {
        // Ưu tiên file trên đĩa; không có thì tải từ hub qua HTTP vào cache (MissingVideoFile nếu file mất/sai sha256,
        // lỗi thường nếu hub tắt: video về kho, thử lại sau).
        $path = app(HubFiles::class)->video($video);

        $workspace = $social->workspace ?? throw new RuntimeException('Tài khoản không có workspace.');
        $owner = $workspace->owner ?? throw new RuntimeException('Workspace không có chủ.');
        $hashtags = array_values($caption['hashtags'] ?? []);

        // Cá nhân hoá theo sản phẩm: hashtag riêng (hoặc mặc định chung) và ảnh bìa riêng. Caption/hashtag hub gốc vẫn được
        // lưu vào AutoVideo bên dưới; chữ cuối cùng chỉ nằm ở nội dung bài.
        $product = filled($video->product_code) ? AutoProduct::query()->find($video->product_code) : null;
        $final = app(Hashtags::class)->apply($caption['caption'], $hashtags, $product);
        // $ownCover: ảnh bìa riêng của video (Kho riêng: tải lên / chọn khung), thay cho xoay vòng bìa sản phẩm.
        $coverFile = $ownCover !== null && $ownCover !== ''
            ? $ownCover
            : ($product !== null ? app(CoverStore::class)->pick(ProductCover::for((string) $social->id, (string) $product->code), $productCover) : null);
        $content = HubText::compose($final['caption'], $final['hashtags']);

        // Kho riêng: TikTok cho hẹn giờ không caption, nên bài này được phép rỗng (cờ fork_caption_optional trong meta).
        $optional = ($caption['source'] ?? '') === 'rieng';

        if ($content === '' && ! $optional) {
            throw new CaptionRefused('Caption rỗng.');
        }

        if (mb_strlen($content) > HubText::MAX_CHARS) {
            throw new CaptionRefused('Caption dài quá '.HubText::MAX_CHARS.' ký tự (giới hạn TikTok).');
        }

        // K4: sản phẩm giỏ hàng lấy từ liên kết chủ app đã chọn cho (kênh, mã hub). Không có liên kết thì không tạo bài.
        // Theo đúng (kênh, mã hub, quy cách) của video, không bao giờ dùng sản phẩm của quy cách khác.
        $link = filled($video->product_code)
            ? ProductLink::slot((string) $social->id, (string) $video->product_code, $video->quy_cach)->first()
            : null;

        if ($link === null || ! preg_match(ShopSync::ID_PATTERN, (string) $link->shop_product_id) || CartRules::limitName((string) $link->display_name) === '') {
            throw new RuntimeException('Sản phẩm '.($video->product_code ?? '?').(filled($video->quy_cach) ? ' ('.$video->quy_cach.')' : '').' chưa được chọn sản phẩm giỏ hàng trên kênh này.');
        }

        // Tên giỏ hàng riêng của video (ten_gio của hub) nếu hợp lệ 1..30 ký tự, không thì dùng tên hiển thị của liên kết.
        $videoName = HubText::cartName($caption['product_name'] ?? null);
        $cartName = $videoName ?? CartRules::limitName((string) $link->display_name);

        $storedPath = null;
        // Kho riêng: thư mục bật "Ghép nhạc" thì đăng bản đã ghép (file tạm, xoá sau khi chép). Lỗi ghép = không đăng.
        $music = app(RiengMusic::class)->apply($video, $path, $musicChoice);
        // Video Kho riêng luôn đăng bản đã xoá metadata (bản ghép nhạc đã sạch sẵn). Lỗi làm sạch = không đăng.
        $tmp = $music['path'] ?? ($video->isRieng() ? app(RiengClean::class)->file((int) $video->id, $path) : null);

        if ($tmp !== null) {
            $path = $tmp;
        }

        try {
            $post = DB::transaction(function () use ($social, $video, $caption, $slot, $workspace, $owner, $content, $path, $link, $hashtags, $cartName, $videoName, $coverFile, $ownCover, $optional, $music, $tmp, &$storedPath): Post {
                $post = $workspace->posts()->forceCreate([
                    'post_group_id' => (string) Str::uuid7(),
                    'user_id' => $owner->id,
                    'content' => $content,
                    'media' => [],
                    'status' => PostStatus::Scheduled,
                    'schedule_mode' => ScheduleMode::Custom,
                    'created_via' => CreatedVia::Api,
                    'scheduled_at' => $slot->utc(),
                    'social_account_id' => $social->id,
                    'platform' => $social->platform,
                    ...$social->channelSnapshot(),
                    'content_type' => ContentType::TikTokVideo,
                    'publish_status' => PublishStatus::Pending,
                    'meta' => [
                        'privacy_level' => self::PRIVACY,
                        'allow_comments' => true,
                        'allow_duet' => false,
                        'allow_stitch' => false,
                        // Khoá riêng của app: video nguồn và sản phẩm giỏ hàng.
                        'fork_auto_video_id' => $video->id,
                        ...($optional ? ['fork_caption_optional' => true] : []),
                        'fork_shop_product_id' => (string) $link->shop_product_id,
                        'fork_shop_product_name' => $cartName,
                        // tên giỏ lấy từ đâu: 'video' (hub đặt riêng) hay 'link' (tên của liên kết) — đổi liên kết thì chỉ tên 'link' đổi theo
                        'fork_shop_name_src' => $videoName !== null ? 'video' : 'link',
                        ...($coverFile !== null ? ['fork_cover' => $coverFile] : []),
                        ...($coverFile !== null && $coverFile === $ownCover ? ['fork_cover_src' => RiengCovers::SOURCE] : []),
                        ...($music !== null ? ['fork_music' => $music['track'], 'fork_music_mode' => $music['mode']] : []),
                    ],
                ]);

                // Chép file vào kho media, hàng media thuộc về bài.
                // Giữ đúng định dạng của file nguồn (mp4, mov, webm) để tiện ích Chrome gửi đúng tên + MIME lên TikTok;
                // m4v là mp4 đổi đuôi nên lưu và gửi như mp4.
                $sourceExt = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $ext = in_array($sourceExt, ['mov', 'webm'], true) ? $sourceExt : 'mp4';
                $mime = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm'][$ext];
                $displayName = (string) $video->file_name;

                if ($sourceExt === 'm4v' || ($tmp !== null && strtolower(pathinfo($displayName, PATHINFO_EXTENSION)) !== $ext)) {
                    $displayName = pathinfo($displayName, PATHINFO_FILENAME).'.'.$ext;
                }

                $storedPath = 'medias/'.Str::uuid().'.'.$ext;
                $stream = fopen($path, 'rb');

                if ($stream === false) {
                    throw new RuntimeException('Không mở được file video: '.$path);
                }

                try {
                    Storage::writeStream($storedPath, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                $media = Media::query()->create([
                    'workspace_id' => $workspace->id,
                    'post_id' => $post->id,
                    'group_id' => (string) Str::uuid(),
                    'collection' => Media::COLLECTION_MEDIA,
                    'type' => MediaType::Video,
                    'path' => $storedPath,
                    'original_filename' => mb_scrub($displayName, 'UTF-8'),
                    'mime_type' => $mime,
                    'size' => (int) filesize($path),
                    'order' => 0,
                    'meta' => VideoDurationProbe::mergeInto([], VideoDurationProbe::fromFile($path)),
                ]);

                $post->forceFill(['media' => [MediaItem::fromMedia($media)->toArray()]])->save();

                // Bài mới xếp: bỏ dấu "giờ do chủ app chọn" của lần hẹn trước (nếu có), nơi gọi tự đánh dấu lại khi cần.
                $meta = (array) ($video->meta ?? []);
                unset($meta[ProductMix::PIN]);

                $video->forceFill([
                    'meta' => $meta === [] ? null : $meta,
                    'status' => 'scheduled',
                    'social_account_id' => $social->id,
                    'post_id' => $post->id,
                    'scheduled_for' => $slot->utc(),
                    'caption' => $caption['caption'],
                    'hashtags' => $hashtags,
                    'caption_source' => $caption['source'] ?? HubText::SOURCE,
                    'product_name' => $videoName,
                ])->save();

                return $post;
            });
        } catch (Throwable $e) {
            // Transaction đã rollback hàng media; file đã chép vào kho thì xoá để khỏi mồ côi.
            if ($storedPath !== null) {
                try {
                    Storage::delete($storedPath);
                } catch (Throwable) {
                }
            }

            throw $e;
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }

        // Video hub vừa xếp lịch: báo hub "đã hẹn" ngay (sau transaction; đổi giờ về sau do fork:auto-ingest quét báo bù). Lỗi báo không làm hỏng bài.
        try {
            app(HubReporter::class)->scheduled($video);
        } catch (Throwable $e) {
            report($e);
        }

        return $post;
    }
}
