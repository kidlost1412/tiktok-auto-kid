<?php

declare(strict_types=1);

use App\Fork\AutoPost\Hub\HubOutboxItem;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Scheduling\PostEdits;
use App\Models\Account;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    Cache::flush();
    $this->hub = str_replace('\\', '/', sys_get_temp_dir()).'/xuong-bulk-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->hub.'/kho-dang/nano-dong');
    // Hub API tắt (không khoá): lời báo hub không đi đâu cả, chỉ kiểm phần trong app.
    config(['fork.auto.hub_path' => $this->hub, 'trypost.self_hosted' => true, 'fork.auto.hub_api.key' => null]);

    $account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    AutoProduct::query()->create(['code' => 'nano-dong', 'name' => 'Nano Đồng', 'short_name' => 'NanoĐồng', 'facts' => [], 'enabled' => true]);

    $this->make = function (string $name, string $status = 'new', array $attrs = []): AutoVideo {
        static $n = 0;
        $n++;
        $path = $this->hub.'/kho-dang/nano-dong/'.$name;
        file_put_contents($path, 'video-'.$name);
        file_put_contents(substr($path, 0, -4).'.json', '{}');

        return AutoVideo::query()->create($attrs + [
            'hash' => hash('sha256', "xb{$n}{$name}"), 'path' => $path, 'source' => 'kho', 'batch_date' => '2026-11-09', 'file_name' => $name,
            'product_code' => 'nano-dong', 'status' => $status, 'caption' => 'xin chào',
        ]);
    };
});

afterEach(fn () => File::deleteDirectory($this->hub));

test('mark posted flags Xưởng videos as posted without moving the file, and unmark brings them back', function (): void {
    $v = ($this->make)('a.mp4');

    $this->actingAs($this->owner)->postJson('/auto/kho/danh-dau-da-dang', ['ids' => [$v->id]])->assertOk()->assertJsonPath('done', 1);
    $v->refresh();
    expect($v->status)->toBe('posted')->and($v->posted_at)->not->toBeNull()->and(data_get($v->meta, 'marked_posted'))->toBeTrue()
        ->and(is_file($this->hub.'/kho-dang/nano-dong/a.mp4'))->toBeTrue()->and($v->path)->toBe($this->hub.'/kho-dang/nano-dong/a.mp4');

    $this->actingAs($this->owner)->postJson('/auto/kho/bo-danh-dau-da-dang', ['ids' => [$v->id]])->assertOk()->assertJsonPath('done', 1);
    $v->refresh();
    expect($v->status)->toBe('new')->and($v->posted_at)->toBeNull()->and(data_get($v->meta, 'marked_posted'))->toBeNull();
});

test('mark posted reports to the hub only when the hub API applies', function (): void {
    $v = ($this->make)('a.mp4', 'new', ['hub_id' => 'h-1', 'source' => 'hub']);
    $this->actingAs($this->owner)->postJson('/auto/kho/danh-dau-da-dang', ['ids' => [$v->id]])->assertOk();
    expect(HubOutboxItem::query()->count())->toBe(0);

    config(['fork.auto.hub_api.key' => 'k', 'fork.auto.hub_api.url' => 'http://hub.invalid']);
    Cache::put(\App\Fork\AutoPost\Hub\HubReporter::OFFLINE_CACHE_KEY, true, 60);
    $w = ($this->make)('b.mp4', 'new', ['hub_id' => 'h-2', 'source' => 'hub']);
    $this->actingAs($this->owner)->postJson('/auto/kho/danh-dau-da-dang', ['ids' => [$w->id]])->assertOk()->assertJsonPath('done', 1);
    expect(HubOutboxItem::query()->where('kind', 'da-dang')->where('hub_id', 'h-2')->count())->toBe(1);
});

test('mark posted skips scheduled, posted and unknown videos with a reason', function (): void {
    $sched = ($this->make)('s.mp4', 'scheduled');
    $posted = ($this->make)('p.mp4', 'posted');
    $r = $this->actingAs($this->owner)->postJson('/auto/kho/danh-dau-da-dang', ['ids' => [$sched->id, $posted->id, 99999]])->assertOk()->assertJsonPath('done', 0);

    expect(collect($r->json('results'))->every(fn (array $x): bool => $x['ok'] === false && $x['message'] !== ''))->toBeTrue()
        ->and($r->json('results.2.message'))->toBe('Không tìm thấy video')
        ->and($sched->fresh()->status)->toBe('scheduled')->and(data_get($posted->fresh()->meta, 'marked_posted'))->toBeNull();

    $this->actingAs($this->owner)->postJson('/auto/kho/danh-dau-da-dang', ['ids' => []])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson('/auto/kho/bo-danh-dau-da-dang', ['ids' => [$posted->id]])->assertOk()->assertJsonPath('done', 0);
});

test('bulk actions need the owner and never touch private or foreign-channel videos', function (): void {
    $otherAccount = Account::factory()->create();
    $otherUser = User::factory()->create(['account_id' => $otherAccount->id]);
    $otherWs = Workspace::factory()->create(['account_id' => $otherAccount->id, 'user_id' => $otherUser->id]);
    $foreignSa = SocialAccount::factory()->tiktok()->create(['workspace_id' => $otherWs->id, 'timezone' => 'Asia/Ho_Chi_Minh']);

    $foreign = ($this->make)('f.mp4', 'new', ['social_account_id' => $foreignSa->id]);
    $private = ($this->make)('r.mp4', 'new', ['source' => 'rieng']);

    foreach (['danh-dau-da-dang', 'xoa-video'] as $url) {
        $this->actingAs($this->owner)->postJson('/auto/kho/'.$url, ['ids' => [$foreign->id, $private->id]])->assertOk()->assertJsonPath('done', 0);
        $this->actingAs(User::factory()->create(['account_id' => $this->owner->account_id]))->postJson('/auto/kho/'.$url, ['ids' => [1]])->assertForbidden();
    }

    expect($foreign->fresh()->status)->toBe('new')->and($private->fresh()->status)->toBe('new')
        ->and(is_file($this->hub.'/kho-dang/nano-dong/f.mp4'))->toBeTrue();
});

test('delete puts videos in the trash and leaves the hub file alone; marked-posted videos can be deleted too', function (): void {
    $a = ($this->make)('a.mp4');
    $b = ($this->make)('b.mp4');
    $this->actingAs($this->owner)->postJson('/auto/kho/danh-dau-da-dang', ['ids' => [$b->id]])->assertOk();

    $this->actingAs($this->owner)->postJson('/auto/kho/xoa-video', ['ids' => [$a->id, $b->id]])->assertOk()->assertJsonPath('done', 2);

    foreach ([$a, $b] as $v) {
        $v->refresh();
        expect($v->status)->toBe('skipped')->and($v->trashed_at)->not->toBeNull()->and($v->purged_at)->toBeNull();
    }

    expect(is_file($this->hub.'/kho-dang/nano-dong/a.mp4'))->toBeTrue()->and(is_file($this->hub.'/kho-dang/nano-dong/b.mp4'))->toBeTrue();
    $this->actingAs($this->owner)->get('/auto/kho?tab=all')->assertInertia(fn (AssertableInertia $p) => $p->where('videos.total', 0));
});

test('permanent delete removes only the mp4, keeps the row as a marker and never re-imports', function (): void {
    $v = ($this->make)('a.mp4', 'failed');

    $this->actingAs($this->owner)->postJson('/auto/kho/xoa-video', ['ids' => [$v->id], 'permanent' => true])->assertOk()->assertJsonPath('done', 1);
    $v->refresh();

    expect($v->status)->toBe('skipped')->and($v->purged_at)->not->toBeNull()->and($v->trashed_at)->not->toBeNull()->and($v->files_deleted_at)->not->toBeNull()
        ->and(is_file($this->hub.'/kho-dang/nano-dong/a.mp4'))->toBeFalse()
        ->and(is_file($this->hub.'/kho-dang/nano-dong/a.json'))->toBeTrue();
});

test('permanent delete refuses scheduled videos and files outside the hub folder', function (): void {
    $sched = ($this->make)('s.mp4', 'scheduled');
    $outside = sys_get_temp_dir().'/xuong-outside-'.bin2hex(random_bytes(3)).'.mp4';
    file_put_contents($outside, 'x');
    $stray = ($this->make)('o.mp4', 'new', ['path' => $outside]);

    $r = $this->actingAs($this->owner)->postJson('/auto/kho/xoa-video', ['ids' => [$sched->id, $stray->id], 'permanent' => true])->assertOk()->assertJsonPath('done', 0);

    expect($r->json('results.0.ok'))->toBeFalse()->and($r->json('results.0.message'))->toContain('xếp lịch')
        ->and($r->json('results.1.ok'))->toBeFalse()->and(is_file($outside))->toBeTrue()
        ->and($sched->fresh()->status)->toBe('scheduled')->and($stray->fresh()->status)->toBe('new');
    @unlink($outside);
});

test('permanent delete releases an API hub video back to the hub', function (): void {
    config(['fork.auto.hub_api.key' => 'k', 'fork.auto.hub_api.url' => 'http://hub.invalid']);
    Cache::put(\App\Fork\AutoPost\Hub\HubReporter::OFFLINE_CACHE_KEY, true, 60);
    $v = ($this->make)('a.mp4', 'new', ['hub_id' => 'h-9', 'source' => 'hub']);

    $this->actingAs($this->owner)->postJson('/auto/kho/xoa-video', ['ids' => [$v->id], 'permanent' => true])->assertOk()->assertJsonPath('done', 1);

    expect(HubOutboxItem::query()->where('kind', 'nha')->where('hub_id', 'h-9')->count())->toBe(1);
});

test('select all lists selectable videos across pages by the current filters, with a count on the page', function (): void {
    ($this->make)('moi-1.mp4');
    ($this->make)('moi-2.mp4');
    ($this->make)('loi.mp4', 'failed');
    ($this->make)('xep.mp4', 'scheduled');
    ($this->make)('xoa.mp4', 'new', ['trashed_at' => now()]);

    $r = $this->actingAs($this->owner)->getJson('/auto/kho/chon-tat-ca?tab=all')->assertOk()
        ->assertJsonPath('total', 3)->assertJsonPath('capped', false)->assertJsonPath('max', 1000);
    expect(collect($r->json('items'))->pluck('file_name')->sort()->values()->all())->toBe(['loi.mp4', 'moi-1.mp4', 'moi-2.mp4']);

    $this->actingAs($this->owner)->getJson('/auto/kho/chon-tat-ca?tab=cho&q=moi-1')->assertJsonPath('total', 1);
    $this->actingAs($this->owner)->getJson('/auto/kho/chon-tat-ca?tab=loi')->assertJsonPath('total', 1);
    $this->actingAs(User::factory()->create(['account_id' => $this->owner->account_id]))->getJson('/auto/kho/chon-tat-ca')->assertForbidden();

    $this->actingAs($this->owner)->get('/auto/kho?tab=cho')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('selectable_count', 2)->where('videos.data.0.selectable', true));
});

test('PostEdits::remove sends a marked-posted Xưởng video to the trash instead of asking TikTok', function (): void {
    $v = ($this->make)('a.mp4', 'posted', ['meta' => ['marked_posted' => true]]);

    $r = app(PostEdits::class)->remove($v);

    expect($r['state'])->toBe('done')->and($v->fresh()->status)->toBe('skipped');
});
