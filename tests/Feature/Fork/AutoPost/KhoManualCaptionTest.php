<?php

declare(strict_types=1);

use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Scheduling\Readiness;
use App\Fork\AutoPost\VideoLibrary;
use App\Models\Account;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->hub = str_replace(chr(92), '/', sys_get_temp_dir()).'/hub-cap-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->hub.'/ra/2026-11-10');
    config(['fork.auto.hub_path' => $this->hub, 'trypost.self_hosted' => true, 'fork.auto.hub_api.key' => null]);

    AutoProduct::create(['code' => 'bo-tri-top-one', 'name' => 'Bộ trị Top One', 'short_name' => 'Bộ trị Top One', 'facts' => [], 'enabled' => true]);

    $account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $this->owner->id]);
    $workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $workspace->id]);

    $this->video = function (array $attrs = []): AutoVideo {
        static $n = 0;
        $n++;
        $path = $this->hub."/ra/2026-11-10/cap{$n}.mp4";
        file_put_contents($path, "mp4-{$n}");

        return AutoVideo::create($attrs + [
            'hash' => hash('sha256', "cap{$n}"), 'path' => $path, 'batch_date' => '2026-11-10', 'file_name' => "cap{$n}.mp4",
            'product_code' => 'bo-tri-top-one', 'source' => 'hub', 'status' => 'new', 'caption' => null,
            'skip_reason' => 'thiếu caption từ hub',
        ]);
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->hub);
});

it('chủ app nhập caption tay: lưu, đánh dấu owner, xoá lý do thiếu caption, video hết bị chặn vì caption', function (): void {
    $v = ($this->video)();

    $this->actingAs($this->owner)->postJson("/auto/kho/video/{$v->id}/caption", ['caption' => '  Diệt rầy cực mạnh  ', 'hashtags' => ['nongnghiep', '#rayxanh']])
        ->assertOk()->assertJsonPath('hashtags', ['#nongnghiep', '#rayxanh']);

    $v->refresh();
    expect($v->caption)->toBe('Diệt rầy cực mạnh')
        ->and($v->caption_source)->toBe('owner')
        ->and($v->skip_reason)->toBeNull()
        ->and(app(Readiness::class)->assess(collect([$v]))[$v->id]['code'])->not->toBe(Readiness::NO_CAPTION);
});

it('từ chối caption trống, quá dài, video đã có caption hub hoặc không còn ở trạng thái new', function (): void {
    $v = ($this->video)();
    $this->actingAs($this->owner)->postJson("/auto/kho/video/{$v->id}/caption", ['caption' => '   '])->assertStatus(422);
    $this->actingAs($this->owner)->postJson("/auto/kho/video/{$v->id}/caption", ['caption' => str_repeat('a', 2190), 'hashtags' => ['#abcdefghijk']])->assertStatus(422);

    $hub = ($this->video)(['caption' => 'Của hub', 'caption_source' => 'hub']);
    $this->actingAs($this->owner)->postJson("/auto/kho/video/{$hub->id}/caption", ['caption' => 'Sửa'])->assertStatus(409);

    $posted = ($this->video)(['status' => 'posted']);
    $this->actingAs($this->owner)->postJson("/auto/kho/video/{$posted->id}/caption", ['caption' => 'Sửa'])->assertStatus(409);
});

it('đọc lại chữ của hub không ghi đè caption chủ app đã nhập', function (): void {
    $v = ($this->video)();
    file_put_contents($this->hub.'/ra/2026-11-10/'.pathinfo($v->path, PATHINFO_FILENAME).'.txt', "Caption hub ghi đè\n#hub");

    $this->actingAs($this->owner)->postJson("/auto/kho/video/{$v->id}/caption", ['caption' => 'Caption của anh'])->assertOk();

    $lib = app(VideoLibrary::class);
    $m = new ReflectionMethod($lib, 'refreshHubText');
    $m->invoke($lib);

    expect($v->refresh()->caption)->toBe('Caption của anh')->and($v->caption_source)->toBe('owner');

    // Đối chứng: video thiếu caption không do chủ nhập vẫn được hub điền.
    $other = ($this->video)();
    file_put_contents($this->hub.'/ra/2026-11-10/'.pathinfo($other->path, PATHINFO_FILENAME).'.txt', "Caption hub\n#hub");
    $m->invoke($lib);
    expect($other->refresh()->caption)->toBe('Caption hub')->and($other->caption_source)->toBe('hub');
});

it('lọc ly_do chỉ trả đúng các video chờ vì lý do đó và báo kèm đường dẫn lọc trong banner', function (): void {
    $noCap = ($this->video)();
    ($this->video)(['status' => 'posted', 'caption' => 'Đã đăng']);

    $this->actingAs($this->owner)->get('/auto/kho?ly_do=no_caption')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('filters.ly_do', 'no_caption')
        ->where('videos.total', 1)
        ->where('videos.data.0.id', $noCap->id)
        ->where('blockers.0.code', 'no_caption')
        ->where('blockers.0.filter_href', '/auto/kho?tab=cho&ly_do=no_caption'));

    $this->actingAs($this->owner)->get('/auto/kho?ly_do=khong-co')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('filters.ly_do', '')->where('videos.total', 1));
});
