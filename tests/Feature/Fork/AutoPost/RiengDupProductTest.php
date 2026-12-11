<?php

declare(strict_types=1);

use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\Ai\RiengAnalyzer;
use App\Fork\AutoPost\Rieng\RiengBatch;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Shop\ProductMerge;
use App\Models\Account;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    config()->set('trypost.self_hosted', true);
    $account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->folder = RiengFolder::create(['path' => sys_get_temp_dir().'/rieng-dp-'.bin2hex(random_bytes(4))]);
    $this->make = fn (string $rel, array $attrs = [], array $meta = []): AutoVideo => AutoVideo::create($attrs + [
        'hash' => hash('sha256', $rel.random_bytes(4)), 'path' => $this->folder->path.'/'.$rel, 'source' => 'rieng', 'batch_date' => '2026-12-01',
        'file_name' => basename($rel), 'status' => 'new', 'meta' => ['folder_id' => $this->folder->id, 'rel_path' => $rel] + $meta,
    ]);
    $this->product = fn (string $code, bool $enabled = true, ?string $reason = null): AutoProduct => AutoProduct::create([
        'code' => $code, 'name' => $code, 'short_name' => $code, 'facts' => [], 'enabled' => $enabled, 'disabled_reason' => $reason,
    ]);
    $this->props = fn (string $q = ''): array => $this->actingAs($this->owner)->get('/auto/kho/rieng?folder='.$this->folder->id.$q)->viewData('page')['props'];
    // Một video gốc đã đăng trên TikTok + các video trùng.
    $social = SocialAccount::factory()->tiktok()->create(['workspace_id' => $this->workspace->id, 'username' => 'kenh_a']);
    $this->original = ($this->make)('Đã đăng/goc.mp4', ['status' => 'posted', 'social_account_id' => $social->id, 'posted_at' => CarbonImmutable::parse('2026-12-05 12:00:00', 'UTC'), 'stats' => ['link' => 'https://www.tiktok.com/@kenh_a/video/1']]);
});

test('a held duplicate is one block: sent flags, dup_held badge flag, auto box only repeats nothing', function (): void {
    $dup = ($this->make)('a/trung.mp4', [], ['duplicate_of' => $this->original->id]);
    $dup->update(['product_code' => null]);

    $row = collect(($this->props)()['videos']['data'])->firstWhere('id', $dup->id);

    expect($row['duplicate']['sent'])->toBeTrue()
        ->and($row['duplicate']['channel'])->toBe('@kenh_a')
        ->and($row['duplicate']['state'])->toBe('posted')
        ->and($row['duplicate']['link'])->toBe('https://www.tiktok.com/@kenh_a/video/1')
        ->and($row['dup_held'])->toBeTrue()
        ->and($row['dup_ok'])->toBeFalse();

    // Có sản phẩm thì lý do chặn chính là trùng: ô tự đăng được báo "chỉ trùng" để không lặp lại.
    ($this->product)('sp-a');
    $dup->update(['product_code' => 'sp-a']);
    $auto = collect(($this->props)()['videos']['data'])->firstWhere('id', $dup->id)['auto'];
    expect($auto['dup_hold'])->toBeTrue();

    $this->actingAs($this->owner)->postJson("/auto/kho/rieng/video/{$dup->id}/tu-dong", ['dup_ok' => true])->assertOk();
    $row = collect(($this->props)()['videos']['data'])->firstWhere('id', $dup->id);
    expect($row['dup_held'])->toBeFalse()->and($row['dup_ok'])->toBeTrue()->and($row['auto']['dup_hold'])->toBeFalse();
});

test('trung vs chua filter, counts, subfolder chips and select-all treat held duplicates exactly', function (): void {
    $plain = ($this->make)('a/binh-thuong.mp4');
    $held = ($this->make)('a/trung-da-dang.mp4', [], ['duplicate_of' => $this->original->id]);
    $print = ($this->make)('b/trung-dau-van-tay.mp4', [], ['sent_print' => ['kenh' => 'kenh_b', 'luc' => '2026-12-04T10:00:00+07:00', 'trang_thai' => 'da_dang']]);
    $ok = ($this->make)('a/da-cho-dang.mp4', [], ['duplicate_of' => $this->original->id, 'dup_ok' => true]);
    $unsentOriginal = ($this->make)('a/goc-chua-dang.mp4');
    $dupOfUnsent = ($this->make)('a/trung-goc-chua-dang.mp4', [], ['duplicate_of' => $unsentOriginal->id]);
    $names = fn (string $q): array => collect(($this->props)($q)['videos']['data'])->pluck('file_name')->sort()->values()->all();

    expect($names('&status=trung'))->toBe(['trung-da-dang.mp4', 'trung-dau-van-tay.mp4'])
        ->and($names('&status=chua'))->toBe(['binh-thuong.mp4', 'da-cho-dang.mp4', 'goc-chua-dang.mp4', 'trung-goc-chua-dang.mp4']);

    $props = ($this->props)();
    expect($props['counts']['trung'])->toBe(2)->and($props['counts']['chua'])->toBe(4)->and($props['counts']['all'])->toBe(7);
    // "Chọn tất cả" không đếm / không trả video trùng đang chờ anh.
    expect(($this->props)('&status=chua')['selectable_count'])->toBe(4)
        ->and(($this->props)('')['selectable_count'])->toBe(4);
    $all = $this->actingAs($this->owner)->getJson('/auto/kho/rieng/chon-tat-ca?folder='.$this->folder->id)->assertOk()->json();
    expect($all['total'])->toBe(4)->and(collect($all['items'])->pluck('id')->all())->not->toContain($held->id, $print->id);

    // Chip thư mục con theo đúng bộ lọc trạng thái.
    expect(collect(($this->props)('&status=trung')['subfolders'])->pluck('count', 'dir')->all())->toBe(['a' => 1, 'b' => 1])
        ->and(collect(($this->props)('&status=chua')['subfolders'])->pluck('count', 'dir')->all())->toBe(['a' => 4])
        ->and($plain->id)->toBeInt();
});

test('merging a product re-points rieng videos not yet sent (new or failed) and clears their packaging', function (): void {
    $a = ($this->product)('kich-re');
    $b = ($this->product)('kich-re-tc01');
    $new = ($this->make)('x/new.mp4', ['product_code' => 'kich-re', 'quy_cach' => '500ml']);
    $failed = ($this->make)('x/failed.mp4', ['product_code' => 'kich-re', 'status' => 'failed']);
    $sent = ($this->make)('x/sent.mp4', ['product_code' => 'kich-re', 'status' => 'scheduled']);

    $r = app(ProductMerge::class)->merge($a, $b);

    expect($r['videos'])->toBe(2)
        ->and($new->refresh()->product_code)->toBe('kich-re-tc01')->and($new->quy_cach)->toBeNull()
        ->and($failed->refresh()->product_code)->toBe('kich-re-tc01')
        ->and($sent->refresh()->product_code)->toBe('kich-re');
});

test('deleting a product clears AI-chosen codes and requeues the AI, but keeps the owner choice and shows a note', function (): void {
    config(['fork.auto.hub_path' => sys_get_temp_dir().'/rieng-dp-hub-'.bin2hex(random_bytes(4))]);
    ($this->product)('kich-re');
    $ai = ($this->make)('x/ai.mp4', ['product_code' => 'kich-re'], ['ai' => ['state' => 'ok', 'product_code' => 'kich-re', 'chac' => 'cao']]);
    $kid = ($this->make)('x/kid.mp4', ['product_code' => 'kich-re'], ['product_by' => 'kid', 'ai' => ['state' => 'ok', 'product_code' => 'kich-re']]);

    $this->actingAs($this->owner)->delete('/auto/hub-products/kich-re')->assertSessionHas('flash.success');

    $ai->refresh();
    expect($ai->product_code)->toBeNull()->and($ai->meta['ai']['state'])->toBe('error')
        ->and(collect(app(RiengAnalyzer::class)->pending(10, CarbonImmutable::now()->addMinute()))->pluck('id')->all())->toContain($ai->id)
        ->and($kid->refresh()->product_code)->toBe('kich-re');

    $row = collect(($this->props)()['videos']['data'])->firstWhere('id', $kid->id);
    expect($row['auto']['blocker'])->toBe('Sản phẩm đã xoá ở Xưởng — chọn lại')->and($row['auto']['ready'])->toBeFalse();

    // Hộp đăng hàng loạt: báo "đã xoá ở Xưởng", không còn là "chưa có giỏ".
    $vp = app(RiengBatch::class)->videoProducts([$kid->id], (string) SocialAccount::factory()->tiktok()->create(['workspace_id' => $this->workspace->id])->id)[$kid->id];
    expect($vp['gone'])->toBe('đã xoá ở Xưởng')->and($vp['cart'])->toBeFalse();
});

test('the AI prompt names the subfolder as a hint, without Đã đăng/ and a trailing ghép nhạc segment', function (): void {
    $v = ($this->make)('tc01/ghép nhạc/a.mp4');
    $archived = ($this->make)('Đã đăng/tc01/b.mp4');
    $root = ($this->make)('c.mp4');

    expect(RiengAnalyzer::folderHint($v))->toBe('tc01')
        ->and(RiengAnalyzer::folderHint($archived))->toBe('tc01')
        ->and(RiengAnalyzer::folderHint($root))->toBeNull();

    $an = app(RiengAnalyzer::class);
    expect($an->prompt([], 2, [], null, 'tc01'))->toContain('Video nằm trong thư mục: tc01')
        ->and($an->prompt([], 2))->not->toContain('Video nằm trong thư mục');
});
