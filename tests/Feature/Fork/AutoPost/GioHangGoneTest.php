<?php

declare(strict_types=1);

use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\AutoPost\Scheduling\PostBuilder;
use App\Fork\AutoPost\Scheduling\Readiness;
use App\Fork\AutoPost\Shop\ProductMerge;
use App\Fork\AutoPost\VideoLibrary;
use App\Fork\Chrome\ChromeJobs;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Models\Account;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

const GG_A = '1729384756000000011';
const GG_B = '1729384756000000022';

beforeEach(function (): void {
    config()->set('trypost.self_hosted', true);
    Storage::fake();

    $this->hubDir = str_replace('\\', '/', sys_get_temp_dir()).'/gg-hub-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->hubDir.'/san-pham');
    config(['fork.auto.hub_path' => $this->hubDir, 'fork.auto.settle_seconds' => 0, 'fork.xuong.url' => 'http://127.0.0.1:8765']);

    $this->account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $this->account->id]);
    $this->account->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $this->account->id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->sa = SocialAccount::factory()->tiktok()->create(['workspace_id' => $this->workspace->id, 'username' => 'kenh_a', 'timezone' => 'Asia/Ho_Chi_Minh']);
    $this->sb = SocialAccount::factory()->tiktok()->create(['workspace_id' => $this->workspace->id, 'username' => 'kenh_b', 'timezone' => 'Asia/Ho_Chi_Minh']);

    foreach ([$this->sa, $this->sb] as $i => $s) {
        ChromeAccount::query()->create(['social_account_id' => $s->id, 'enabled' => true, 'tiktok_user_id' => '77'.$i]);
        AutoAccount::query()->create(['social_account_id' => $s->id, 'enabled' => true, 'daily_cap' => 20]);
        foreach ([GG_A, GG_B] as $id) {
            ShopProduct::query()->create(['social_account_id' => $s->id, 'product_id' => $id, 'source' => 'my_shop', 'title' => 'SP '.$id, 'price' => '1đ', 'stock_num' => 5, 'synced_at' => now()]);
        }
    }

    // Sản phẩm có thư mục thật trong Xưởng (xoá thư mục = chủ app xoá ở Xưởng).
    $this->folder = function (string $code, string $name): void {
        File::ensureDirectoryExists($this->hubDir.'/san-pham/'.$code);
        File::put($this->hubDir.'/san-pham/'.$code.'/san-pham.json', json_encode(['ma' => $code, 'ten_goi' => $name, 'ten_ngan' => $name], JSON_UNESCAPED_UNICODE));
    };
    $this->gone = fn (string $code) => File::deleteDirectory($this->hubDir.'/san-pham/'.$code);
    $this->link = fn (SocialAccount $s, string $code, string $id = GG_A, ?string $qc = null): ProductLink => ProductLink::query()->create([
        'social_account_id' => $s->id, 'auto_product_id' => $code, 'quy_cach' => $qc, 'shop_product_id' => $id, 'display_name' => strtoupper($code),
    ]);
    $this->video = fn (string $code, string $status = 'new', ?string $qc = null): AutoVideo => AutoVideo::query()->create([
        'hash' => bin2hex(random_bytes(8)), 'path' => $this->hubDir.'/v.mp4', 'batch_date' => '2026-11-09', 'file_name' => 'v.mp4', 'product_code' => $code,
        'quy_cach' => $qc, 'status' => $status, 'caption' => 'Caption', 'hashtags' => ['#a'], 'source' => 'hub',
    ]);
    $this->rows = function (): array {
        $rows = [];
        $this->actingAs($this->owner)->get('/auto/gio-hang?kenh='.$this->sa->id)->assertInertia(function (AssertableInertia $p) use (&$rows) {
            $p->where('rows', function ($r) use (&$rows): bool {
                $rows = collect($r)->keyBy('code')->all();

                return true;
            });
        });

        return $rows;
    };
});

afterEach(fn () => File::deleteDirectory($this->hubDir));

test('a product whose folder is gone is switched off at once even with busy videos; its scheduled post still builds and queues for Chrome', function (): void {
    ($this->folder)('kich-re', 'Kích Rễ Cực Mạnh');
    ($this->folder)('kich-re-tc01', 'Kích Rễ Cực Mạnh TC01');
    app(VideoLibrary::class)->syncProducts();
    ($this->link)($this->sa, 'kich-re');
    $new = ($this->video)('kich-re');
    $reserved = ($this->video)('kich-re', 'reserved');

    ($this->gone)('kich-re');
    app(VideoLibrary::class)->syncProducts();

    $old = AutoProduct::query()->find('kich-re');
    expect($old->enabled)->toBeFalse()
        ->and($old->disabled_reason)->toBe(AutoProduct::OFF_MISSING_FOLDER)
        ->and(ProductLink::query()->where('auto_product_id', 'kich-re')->count())->toBe(1);   // giỏ giữ nguyên

    // Video đã giữ chỗ vẫn dựng được bài + vào hàng đợi Chrome dù sản phẩm đã tắt.
    File::put($this->hubDir.'/v.mp4', 'video-bytes');
    $post = app(PostBuilder::class)->build($this->sa->load('workspace'), $reserved, ['caption' => 'Caption', 'hashtags' => ['#a'], 'source' => 'hub'], CarbonImmutable::now('UTC')->addDays(2));
    $job = app(ChromeJobs::class)->queueForPost($post, 'now');

    expect($post->meta['fork_shop_product_id'])->toBe(GG_A)->and($job->exists)->toBeTrue();

    // Video `new` ở lại Kho với lý do đọc được.
    $r = app(Readiness::class)->assess(collect([$new]))[$new->id];
    expect($r['code'])->toBe(Readiness::PRODUCT_OFF)->and($r['reason'])->toContain('đã xoá ở Xưởng');
});

test('Giỏ hàng syncs the Xưởng folders on load and groups gone products only while a cart or unfinished videos remain', function (): void {
    ($this->folder)('con-song', 'Còn sống');
    ($this->folder)('kich-re', 'Kích Rễ Cực Mạnh');
    ($this->folder)('canxi-bo', 'Canxi Bo');
    app(VideoLibrary::class)->syncProducts();
    ($this->link)($this->sa, 'kich-re');
    ($this->video)('kich-re', 'scheduled');
    ($this->video)('canxi-bo');   // chỉ video chờ, không giỏ

    ($this->gone)('kich-re');
    ($this->gone)('canxi-bo');
    $rows = ($this->rows)();   // chưa chạy fork:auto-ingest: trang tự đồng bộ

    expect(array_keys($rows))->toEqualCanonicalizing(['con-song', 'kich-re', 'canxi-bo'])
        ->and($rows['con-song']['enabled'])->toBeTrue()
        ->and($rows['kich-re']['enabled'])->toBeFalse()
        ->and($rows['kich-re']['gone'])->toBeTrue()
        ->and($rows['kich-re']['off_note'])->toBe('Đã xoá trong Xưởng · còn 1 bài đã xếp lịch sẽ đăng nốt')
        ->and($rows['canxi-bo']['off_note'])->toBe('Đã xoá trong Xưởng · 1 video chờ chưa có sản phẩm');

    // Hết bài, hết video, bỏ giỏ: dòng tự biến mất.
    AutoVideo::query()->where('product_code', 'kich-re')->update(['status' => 'posted']);
    AutoVideo::query()->where('product_code', 'canxi-bo')->update(['status' => 'posted']);
    ProductLink::query()->delete();

    expect(array_keys(($this->rows)()))->toBe(['con-song']);
});

test('deleting in the app is not blocked by videos: scheduled ones keep their cart, waiting ones stay in Kho', function (): void {
    ($this->folder)('kich-re', 'Kích Rễ Cực Mạnh');
    app(VideoLibrary::class)->syncProducts();
    Http::fake(['127.0.0.1:8765/api/xoa-san-pham/*' => Http::response(['ok' => true])]);
    ($this->link)($this->sa, 'kich-re');
    $sched = ($this->video)('kich-re', 'scheduled');
    $wait = ($this->video)('kich-re');

    $this->actingAs($this->owner)->delete('/auto/hub-products/kich-re')
        ->assertSessionHas('flash.success', fn (string $m): bool => str_contains($m, '1 bài đã xếp lịch') && str_contains($m, '1 video chờ'));

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/xoa-san-pham/kich-re'));
    expect(AutoProduct::query()->find('kich-re')->disabled_reason)->toBe(AutoProduct::OFF_DELETED)
        ->and(ProductLink::query()->where('auto_product_id', 'kich-re')->count())->toBe(1)
        ->and($wait->refresh()->status)->toBe('new')
        ->and($sched->refresh()->status)->toBe('scheduled');

    // Hết bài đã xếp lịch rồi xoá lại: giỏ được bỏ.
    $sched->update(['status' => 'posted']);
    $this->actingAs($this->owner)->delete('/auto/hub-products/kich-re')->assertSessionHas('flash.success');
    expect(ProductLink::query()->where('auto_product_id', 'kich-re')->count())->toBe(0);
});

test('deleting a product whose folder is already gone in Xưởng just cleans the app side without asking the hub', function (): void {
    ($this->folder)('canxi-bo', 'Canxi Bo');
    app(VideoLibrary::class)->syncProducts();
    ($this->gone)('canxi-bo');
    Http::fake();
    ($this->video)('canxi-bo');

    $this->actingAs($this->owner)->delete('/auto/hub-products/canxi-bo')->assertSessionHas('flash.success');

    Http::assertNothingSent();
    expect(AutoProduct::query()->find('canxi-bo')->disabled_reason)->toBe(AutoProduct::OFF_DELETED);
});

test('manual merge moves links (target keeps its own on a channel), waiting videos and turns the source off', function (): void {
    ($this->folder)('kich-re', 'Kích Rễ Cực Mạnh');
    ($this->folder)('kich-re-tc01', 'Kích Rễ Cực Mạnh TC01');
    app(VideoLibrary::class)->syncProducts();
    ($this->link)($this->sa, 'kich-re', GG_A);
    ($this->link)($this->sb, 'kich-re', GG_A);
    ($this->link)($this->sb, 'kich-re-tc01', GG_B);
    $waiting = ($this->video)('kich-re', 'new', 'khong-co');   // quy cách không hợp lệ cho đích
    $sched = ($this->video)('kich-re', 'scheduled');
    ($this->gone)('kich-re');
    app(VideoLibrary::class)->syncProducts();

    $this->actingAs($this->owner)->post('/auto/hub-products/kich-re/merge', ['target' => 'kich-re-tc01'])
        ->assertSessionHas('flash.success', fn (string $m): bool => str_contains($m, 'chuyển 1 giỏ, 1 video chờ'));

    expect(ProductLink::slot($this->sa->id, 'kich-re-tc01', null)->value('shop_product_id'))->toBe(GG_A)    // chuyển sang
        ->and(ProductLink::slot($this->sb->id, 'kich-re-tc01', null)->value('shop_product_id'))->toBe(GG_B) // giữ giỏ của đích
        ->and(ProductLink::query()->where('auto_product_id', 'kich-re')->count())->toBe(0)
        ->and($waiting->refresh()->product_code)->toBe('kich-re-tc01')
        ->and($waiting->quy_cach)->toBeNull()
        ->and($sched->refresh()->product_code)->toBe('kich-re')   // bài đã xếp lịch không đổi
        ->and(AutoProduct::query()->find('kich-re')->enabled)->toBeFalse();
});

test('merge refuses a disabled, missing or same target and keeps the user-off reason for a live source', function (): void {
    ($this->folder)('a-sp', 'Sản phẩm A');
    ($this->folder)('b-sp', 'Sản phẩm B');
    app(VideoLibrary::class)->syncProducts();
    AutoProduct::query()->find('b-sp')->update(['enabled' => false, 'disabled_reason' => AutoProduct::OFF_USER]);

    $this->actingAs($this->owner)->post('/auto/hub-products/a-sp/merge', ['target' => 'b-sp'])->assertSessionHas('flash.error');
    $this->actingAs($this->owner)->post('/auto/hub-products/a-sp/merge', ['target' => 'a-sp'])->assertSessionHas('flash.error');
    $this->actingAs($this->owner)->post('/auto/hub-products/a-sp/merge', ['target' => 'khong-co'])->assertSessionHas('flash.error');
    expect(AutoProduct::query()->find('a-sp')->enabled)->toBeTrue();

    AutoProduct::query()->find('b-sp')->update(['enabled' => true, 'disabled_reason' => null]);
    $this->actingAs($this->owner)->post('/auto/hub-products/a-sp/merge', ['target' => 'b-sp'])->assertSessionHas('flash.success');
    expect(AutoProduct::query()->find('a-sp')->disabled_reason)->toBe(AutoProduct::OFF_USER);

    $member = User::factory()->create(['account_id' => $this->account->id]);
    $this->actingAs($member)->post('/auto/hub-products/b-sp/merge', ['target' => 'a-sp'])->assertForbidden();
});

test('similar names are hinted (one name contained in the other) but never merged by themselves', function (): void {
    ($this->folder)('kich-re', 'Kích Rễ Cực Mạnh');
    ($this->folder)('kich-re-tc01', 'Kích Rễ Cực Mạnh TC01');
    ($this->folder)('dam-ca', 'Đạm Cá');
    app(VideoLibrary::class)->syncProducts();

    $rows = ($this->rows)();

    expect($rows['kich-re']['similar'])->toBe(['Kích Rễ Cực Mạnh TC01'])
        ->and($rows['kich-re-tc01']['similar_codes'])->toBe(['kich-re'])
        ->and($rows['kich-re-tc01']['similar'])->toBe(['Kích Rễ Cực Mạnh'])
        ->and($rows['dam-ca']['similar'])->toBe([])
        ->and(AutoProduct::query()->where('enabled', true)->count())->toBe(3);

    $map = ProductMerge::similar(AutoProduct::query()->get());
    expect($map['kich-re'])->toBe(['kich-re-tc01'])->and($map)->not->toHaveKey('dam-ca');
});
