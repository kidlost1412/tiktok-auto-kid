<?php

declare(strict_types=1);

use App\Fork\AutoPost\Models\AutoSetting;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Rieng\RiengReady;
use App\Fork\AutoPost\Rieng\RiengScanner;
use App\Fork\AutoPost\Scheduling\PostEdits;
use App\Fork\AutoPost\Scheduling\Trash;
use App\Models\Account;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    Cache::flush();
    app()->instance(RiengReady::class, new RiengReady(fn (string $p): ?float => 5.0, fn () => null));
    $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/rieng-md-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->root.'/sub');
    $this->folder = RiengFolder::create(['path' => $this->root]);
    $account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $this->owner->id])->id]);

    $this->make = function (string $rel, string $status = 'new', array $meta = []): AutoVideo {
        file_put_contents($this->root.'/'.$rel, 'video-'.$rel);

        return AutoVideo::create([
            'hash' => hash('sha256', 'v-'.$rel), 'content_hash' => hash('sha256', 'video-'.$rel), 'path' => $this->root.'/'.$rel, 'source' => 'rieng',
            'batch_date' => '2026-11-20', 'file_name' => basename($rel), 'status' => $status, 'product_code' => 'x',
            'meta' => ['folder_id' => $this->folder->id, 'rel_path' => $rel, 'kich_thuoc' => 1048576, ...$meta],
        ]);
    };
});

afterEach(fn () => File::deleteDirectory($this->root));

test('mark posted moves the file into Đã đăng, counts as posted and is never re-imported', function () {
    $v = ($this->make)('sub/a.mp4');
    $res = $this->actingAs($this->owner)->postJson('/auto/kho/rieng/danh-dau-da-dang', ['ids' => [$v->id]])->assertOk()->assertJsonPath('done', 1);
    $v->refresh();

    expect($v->status)->toBe('posted')->and($v->posted_at)->not->toBeNull()
        ->and($v->path)->toBe($this->root.'/Đã đăng/sub/a.mp4')
        ->and(data_get($v->meta, 'marked_posted'))->toBeTrue()
        ->and(data_get($v->meta, 'rel_path'))->toBe('Đã đăng/sub/a.mp4')
        ->and(is_file($this->root.'/Đã đăng/sub/a.mp4'))->toBeTrue()
        ->and(is_file($this->root.'/sub/a.mp4'))->toBeFalse();

    $count = fn (string $s) => $this->actingAs($this->owner)->get('/auto/kho/rieng?status='.$s)->viewData('page')['props']['counts'];
    $ids = fn (string $s) => collect($this->actingAs($this->owner)->get('/auto/kho/rieng?status='.$s)->viewData('page')['props']['videos']['data'])->pluck('id')->all();
    expect($ids('dang'))->toContain($v->id)->and($ids('chua'))->not->toContain($v->id)->and($ids('trung'))->not->toContain($v->id);

    $before = AutoVideo::count();
    app(RiengScanner::class)->scan();
    expect(AutoVideo::count())->toBe($before)->and($v->fresh()->status)->toBe('posted');
    expect(AutoVideo::query()->where('source', 'rieng')->where('status', 'new')->count())->toBe(0);
});

test('unmark moves the file back and the video is new again', function () {
    $v = ($this->make)('sub/a.mp4');
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/danh-dau-da-dang', ['ids' => [$v->id]])->assertOk();
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/bo-danh-dau-da-dang', ['ids' => [$v->id]])->assertOk()->assertJsonPath('done', 1);
    $v->refresh();

    expect($v->status)->toBe('new')->and($v->posted_at)->toBeNull()->and(data_get($v->meta, 'marked_posted'))->toBeNull()
        ->and($v->path)->toBe($this->root.'/sub/a.mp4')->and(is_file($this->root.'/sub/a.mp4'))->toBeTrue();
});

test('mark posted skips scheduled videos with a reason and validates ids', function () {
    $v = ($this->make)('a.mp4', 'scheduled');
    $r = $this->actingAs($this->owner)->postJson('/auto/kho/rieng/danh-dau-da-dang', ['ids' => [$v->id, 99999]])->assertOk()->assertJsonPath('done', 0);
    expect($r->json('results.0.ok'))->toBeFalse()->and($r->json('results.0.message'))->not->toBe('')->and($r->json('results.1.message'))->toBe('Không tìm thấy video')
        ->and($v->fresh()->status)->toBe('scheduled')->and(is_file($this->root.'/a.mp4'))->toBeTrue();
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/danh-dau-da-dang', ['ids' => []])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/danh-dau-da-dang', ['ids' => ['x']])->assertUnprocessable();

    $other = User::factory()->create(['account_id' => $this->owner->account_id]);
    $this->actingAs($other)->postJson('/auto/kho/rieng/xoa-video', ['ids' => [$v->id]])->assertForbidden();
});

test('delete moves the file to _thung-rac, rescan ignores it, restore moves it back, purge deletes the file', function () {
    $v = ($this->make)('sub/a.mp4');
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/xoa-video', ['ids' => [$v->id]])->assertOk()->assertJsonPath('done', 1);
    $v->refresh();

    expect($v->trashed_at)->not->toBeNull()->and($v->path)->toBe($this->root.'/_thung-rac/sub/a.mp4')
        ->and(is_file($this->root.'/_thung-rac/sub/a.mp4'))->toBeTrue()->and(is_file($this->root.'/sub/a.mp4'))->toBeFalse();

    $n = AutoVideo::count();
    app(RiengScanner::class)->scan();
    expect(AutoVideo::count())->toBe($n);

    $this->actingAs($this->owner)->postJson('/auto/thung-rac/'.$v->id.'/khoi-phuc')->assertOk();
    $v->refresh();
    expect($v->status)->toBe('new')->and($v->trashed_at)->toBeNull()->and($v->path)->toBe($this->root.'/sub/a.mp4')->and(is_file($v->path))->toBeTrue();

    app(PostEdits::class)->remove($v);
    $this->actingAs($this->owner)->postJson('/auto/thung-rac/'.$v->id.'/xoa')->assertOk();
    expect(is_file($this->root.'/_thung-rac/sub/a.mp4'))->toBeFalse()->and($v->fresh()->purged_at)->not->toBeNull();
});

test('delete of a marked-posted video restores back as posted', function () {
    $v = ($this->make)('a.mp4');
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/danh-dau-da-dang', ['ids' => [$v->id]])->assertOk();
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/xoa-video', ['ids' => [$v->id]])->assertOk()->assertJsonPath('done', 1);
    $this->actingAs($this->owner)->postJson('/auto/thung-rac/'.$v->id.'/khoi-phuc')->assertOk();
    expect($v->fresh()->status)->toBe('posted')->and(is_file($this->root.'/Đã đăng/a.mp4'))->toBeTrue();
});

test('permanent delete removes the file now and rescan does not re-import', function () {
    $v = ($this->make)('a.mp4');
    $sched = ($this->make)('b.mp4', 'scheduled');
    $sched->forceFill(['post_id' => null])->save();
    $r = $this->actingAs($this->owner)->postJson('/auto/kho/rieng/xoa-video', ['ids' => [$v->id, $sched->id], 'permanent' => true])->assertOk();
    $v->refresh();

    expect($r->json('results.0.ok'))->toBeTrue()->and($r->json('results.1.ok'))->toBeFalse()
        ->and(is_file($this->root.'/a.mp4'))->toBeFalse()->and($v->purged_at)->not->toBeNull()
        ->and(is_file($this->root.'/b.mp4'))->toBeTrue();
    $n = AutoVideo::count();
    app(RiengScanner::class)->scan();
    expect(AutoVideo::count())->toBe($n)->and(Trash::query()->count())->toBe(0);
});

test('empty trash deletes all files and reports count and size; payload carries sizes', function () {
    $a = ($this->make)('a.mp4');
    $b = ($this->make)('sub/b.mp4');
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/xoa-video', ['ids' => [$a->id, $b->id]])->assertOk();

    $j = $this->actingAs($this->owner)->getJson('/auto/thung-rac')->assertOk()->assertJsonPath('count', 2)->assertJsonPath('bytes', 2097152);
    expect($j->json('items.0.size'))->toBe(1048576);

    $this->actingAs($this->owner)->postJson('/auto/thung-rac/don-sach')->assertOk()->assertJsonPath('count', 2)->assertJsonPath('bytes', 2097152);
    expect(is_file($this->root.'/_thung-rac/a.mp4'))->toBeFalse()->and(is_file($this->root.'/_thung-rac/sub/b.mp4'))->toBeFalse()
        ->and($a->fresh()->purged_at)->not->toBeNull()->and(Trash::query()->count())->toBe(0);
});

test('trash days setting validates and purge honours it', function () {
    $this->actingAs($this->owner)->patchJson('/auto/thung-rac/so-ngay', ['days' => 5])->assertUnprocessable();
    expect(Trash::days())->toBe(30);

    $v = ($this->make)('a.mp4');
    $this->actingAs($this->owner)->postJson('/auto/kho/rieng/xoa-video', ['ids' => [$v->id]])->assertOk();
    $v->refresh()->forceFill(['trashed_at' => now()->subDays(2)])->save();

    $this->actingAs($this->owner)->patchJson('/auto/thung-rac/so-ngay', ['days' => 7])->assertOk()->assertJsonPath('days', 7);
    expect(Trash::purgeExpired())->toBe(0)->and(is_file($v->path))->toBeTrue();

    $this->actingAs($this->owner)->patchJson('/auto/thung-rac/so-ngay', ['days' => 1])->assertOk();
    expect(AutoSetting::read('trash.days'))->toBe('1')->and(Trash::purgeExpired())->toBe(1)
        ->and(is_file($v->path))->toBeFalse()->and($v->fresh()->purged_at)->not->toBeNull();
});
