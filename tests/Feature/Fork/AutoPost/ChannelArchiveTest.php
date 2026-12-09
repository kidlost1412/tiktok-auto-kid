<?php

declare(strict_types=1);

use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Status as AccountStatus;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Scheduling\PlanPreview;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Fork\Chrome\Models\ChromeJob;
use App\Models\Account;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    config()->set('trypost.self_hosted', true);
    config()->set('fork.auto.hub_api.key', '');

    $account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);

    $make = function (string $name, string $uid): SocialAccount {
        $s = SocialAccount::factory()->tiktok()->create([
            'workspace_id' => $this->workspace->id, 'status' => AccountStatus::Connected, 'timezone' => 'Asia/Ho_Chi_Minh', 'username' => $name,
        ]);
        ChromeAccount::query()->create(['social_account_id' => $s->id, 'enabled' => true, 'tiktok_user_id' => $uid, 'chrome_only' => false]);
        AutoAccount::query()->create(['social_account_id' => $s->id, 'enabled' => true, 'daily_cap' => 8, 'window_start' => 0, 'window_end' => 24]);

        return $s;
    };

    $this->gone = $make('kenh_xoa', '7012345678901234501');
    $this->keep = $make('kenh_giu', '7012345678901234502');
});

function caVideo(SocialAccount $s, string $status, ?Post $post = null, array $extra = []): AutoVideo
{
    static $n = 0;
    $n++;

    return AutoVideo::query()->create(array_merge([
        'hash' => hash('sha256', 'ca'.$n.random_int(0, 99999)), 'path' => "/nonexistent/ca{$n}.mp4", 'batch_date' => '2026-12-01', 'file_name' => "ca{$n}.mp4",
        'product_code' => 'p1', 'status' => $status, 'source' => 'hub', 'caption' => 'Cap '.$n,
        'social_account_id' => $s->id, 'post_id' => $post?->id, 'scheduled_for' => $post?->scheduled_at,
    ], $extra));
}

function caPost(SocialAccount $s): Post
{
    return Post::factory()->forAccount($s)->create([
        'content' => 'xin chào', 'meta' => ['privacy_level' => 'PUBLIC_TO_EVERYONE'],
        'status' => PostStatus::Scheduled, 'scheduled_at' => CarbonImmutable::now()->addDay()->utc(),
    ]);
}

test('xoá kênh: video giữ chỗ và bài chưa lên TikTok về kho, bài đã hẹn trên TikTok và lịch sử đăng được giữ', function (): void {
    $reserved = caVideo($this->gone, AutoVideo::RESERVED);
    $localPost = caPost($this->gone);
    $local = caVideo($this->gone, AutoVideo::SCHEDULED, $localPost);
    $tiktokPost = caPost($this->gone);
    $onTikTok = caVideo($this->gone, AutoVideo::SCHEDULED, $tiktokPost);
    ChromeJob::query()->create([
        'id' => 'ej_'.bin2hex(random_bytes(8)), 'post_id' => $tiktokPost->id, 'social_account_id' => $this->gone->id, 'attempt' => 1,
        'mode' => 'scheduled', 'expect_user_id' => '7012345678901234501', 'media_path' => 'v/x.mp4', 'video_name' => 'x.mp4', 'caption' => 'x',
        'options' => ['visibility_type' => 0], 'state' => 'posted', 'nonce' => bin2hex(random_bytes(8)), 'claim_token' => bin2hex(random_bytes(8)),
        'result' => ['outcome' => 'posted', 'item_id' => '7570000000000000777'], 'result_at' => now(),
    ]);
    $posted = caVideo($this->gone, AutoVideo::POSTED, null, ['posted_at' => now()->subDay(), 'stats' => ['latest' => ['views' => 1234]]]);
    $other = caVideo($this->keep, AutoVideo::RESERVED);

    $this->actingAs($this->owner)->getJson("/auto/accounts/{$this->gone->id}/xoa-kenh")
        ->assertOk()->assertJson(['release' => 2, 'on_tiktok' => 1, 'posted' => 1]);

    $this->actingAs($this->owner)->delete("/auto/accounts/{$this->gone->id}")->assertRedirect('/auto');

    expect($reserved->refresh()->status)->toBe(AutoVideo::NEW)
        ->and($reserved->social_account_id)->toBeNull()
        ->and($local->refresh()->status)->toBe(AutoVideo::NEW)
        ->and($local->social_account_id)->toBeNull()
        ->and($local->post_id)->toBeNull()
        ->and(data_get($local->meta, 'owner_hold'))->toBeNull()
        ->and(Post::query()->whereKey($localPost->id)->exists())->toBeFalse()
        ->and($onTikTok->refresh()->status)->toBe(AutoVideo::SCHEDULED)
        ->and($onTikTok->social_account_id)->toBe($this->gone->id)
        ->and($posted->refresh()->status)->toBe(AutoVideo::POSTED)
        ->and($posted->social_account_id)->toBe($this->gone->id)
        // Hàng vẫn còn (không cascade), chỉ bị ẩn.
        ->and(SocialAccount::query()->withoutGlobalScopes()->whereKey($this->gone->id)->whereNotNull('archived_at')->exists())->toBeTrue()
        ->and(SocialAccount::query()->whereKey($this->gone->id)->exists())->toBeFalse()
        ->and(AutoAccount::query()->find($this->gone->id))->toBeNull()
        ->and(AutoAccount::query()->withoutGlobalScopes()->find($this->gone->id)->enabled)->toBeFalse()
        ->and(ChromeAccount::query()->find($this->gone->id)->enabled)->toBeFalse();

    // Kênh khác không bị đụng tới.
    expect($other->refresh()->status)->toBe(AutoVideo::RESERVED)
        ->and(AutoAccount::query()->find($this->keep->id)->enabled)->toBeTrue()
        ->and(ChromeAccount::query()->find($this->keep->id)->enabled)->toBeTrue();
});

test('kênh đã xoá biến khỏi trang Tự động đăng và hiện ở trang Kênh đã xoá cùng bài đã đăng', function (): void {
    caVideo($this->gone, AutoVideo::POSTED, null, ['posted_at' => now()->subDay(), 'caption' => 'Bài cũ của kênh xoá', 'stats' => ['latest' => ['views' => 99]]]);
    $this->actingAs($this->owner)->delete("/auto/accounts/{$this->gone->id}")->assertRedirect('/auto');

    $this->actingAs($this->owner)->get('/auto')->assertInertia(fn ($page) => $page
        ->has('accounts', 1)
        ->where('accounts.0.id', $this->keep->id));

    $this->actingAs($this->owner)->get('/auto/kenh-da-xoa')->assertInertia(fn ($page) => $page
        ->component('fork/KenhDaXoa')
        ->has('channels', 1)
        ->where('channels.0.username', 'kenh_xoa')
        ->where('channels.0.videos.total', 1)
        ->where('channels.0.videos.items.0.views', 99));

    // Không xoá được kênh đã xoá lần nữa / sửa nó.
    $this->actingAs($this->owner)->delete("/auto/accounts/{$this->gone->id}")->assertNotFound();
});

test('xoá kênh cần chủ tài khoản', function (): void {
    $this->delete("/auto/accounts/{$this->gone->id}")->assertRedirect();
    expect(SocialAccount::query()->whereKey($this->gone->id)->exists())->toBeTrue();
});

test('không xoá kênh khi Chrome đang đăng dở bài của kênh', function (): void {
    $post = caPost($this->gone);
    caVideo($this->gone, AutoVideo::SCHEDULED, $post);
    ChromeJob::query()->create([
        'id' => 'ej_'.bin2hex(random_bytes(8)), 'post_id' => $post->id, 'social_account_id' => $this->gone->id, 'attempt' => 1,
        'mode' => 'scheduled', 'expect_user_id' => '7012345678901234501', 'media_path' => 'v/x.mp4', 'video_name' => 'x.mp4', 'caption' => 'x',
        'options' => ['visibility_type' => 0], 'state' => 'uploading', 'nonce' => bin2hex(random_bytes(8)), 'claim_token' => bin2hex(random_bytes(8)),
    ]);

    $this->actingAs($this->owner)->delete("/auto/accounts/{$this->gone->id}")->assertSessionHas('flash.error');
    expect(SocialAccount::query()->whereKey($this->gone->id)->exists())->toBeTrue()
        ->and(AutoAccount::query()->whereKey($this->gone->id)->value('enabled'))->toBeTrue();
});

test('lấy lại avatar xoá ảnh đã lưu để tiện ích gửi ảnh mới', function (): void {
    $this->gone->forceFill(['avatar_url' => 'avatars/tiktok-x.jpg', 'meta' => ['avatar_synced_at' => now()->toIso8601String(), 'chrome_only' => true]])->save();

    $this->actingAs($this->owner)->post("/auto/accounts/{$this->gone->id}/lay-lai-avatar")->assertRedirect();

    $fresh = SocialAccount::query()->find($this->gone->id);
    expect($fresh->getRawOriginal('avatar_url'))->toBeNull()
        ->and(data_get($fresh->meta, 'avatar_synced_at'))->toBeNull()
        ->and(data_get($fresh->meta, 'chrome_only'))->toBeTrue()
        ->and(data_get($fresh->meta, 'avatar_wanted_at'))->not->toBeNull();
});

test('nhãn chờ giỏ chỉ đếm sản phẩm kênh định đăng và đã chọn giỏ', function (): void {
    foreach (['sp-a' => 'Sản phẩm A', 'sp-b' => 'Sản phẩm B'] as $code => $name) {
        AutoProduct::query()->create(['code' => $code, 'name' => $name, 'short_name' => $name, 'facts' => [], 'enabled' => true]);
        caVideo($this->keep, AutoVideo::NEW, null, ['product_code' => $code, 'social_account_id' => null]);
    }
    // Kênh có giỏ cho A (chưa dùng được) nhưng chưa từng chọn giỏ cho B: B không phải việc của kênh.
    ProductLink::query()->create(['social_account_id' => $this->keep->id, 'auto_product_id' => 'sp-a', 'shop_product_id' => '7000000000000000001', 'display_name' => 'MUA 1']);

    $auto = AutoAccount::query()->find($this->keep->id);
    $blocked = app(PlanPreview::class)->forAccount($auto, CarbonImmutable::now())['blocked'];

    expect(collect($blocked)->pluck('code')->all())->toBe(['sp-a']);

    // Kênh giới hạn sản phẩm: sản phẩm ngoài danh sách không bao giờ bị báo.
    $auto->update(['product_codes' => ['sp-b']]);
    expect(app(PlanPreview::class)->forAccount($auto->refresh(), CarbonImmutable::now())['blocked'])->toBe([]);
});
