<?php

declare(strict_types=1);

use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Status as AccountStatus;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\Reschedule;
use App\Fork\AutoPost\Rieng\HubToRieng;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Rieng\RiengScanner;
use App\Fork\AutoPost\Scheduling\Reschedules;
use App\Fork\AutoPost\VideoLibrary;
use App\Fork\Chrome\ChromeJobs;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Fork\Chrome\Models\ChromeJob;
use App\Models\Account;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

const HR_UID = '7012345678901234588';
const HR_ITEM = '7570000000000000888';

beforeEach(function (): void {
    Cache::flush();
    config()->set('trypost.self_hosted', true);
    config()->set('fork.auto.hub_api.key', '');
    $base = str_replace('\\', '/', sys_get_temp_dir()).'/hr-'.bin2hex(random_bytes(4));
    $this->hub = $base.'/hub';
    $this->root = $base.'/rieng';
    $this->base = $base;
    File::ensureDirectoryExists($this->hub.'/ra/2026-12-01');
    File::ensureDirectoryExists($this->root);
    config(['fork.auto.hub_path' => $this->hub]);
    $this->folder = RiengFolder::create(['path' => $this->root, 'name' => 'Kho A']);

    $account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->social = SocialAccount::factory()->tiktok()->create([
        'workspace_id' => $this->workspace->id, 'status' => AccountStatus::Connected, 'timezone' => 'Asia/Ho_Chi_Minh', 'username' => 'kenh_hr',
    ]);
    ChromeAccount::query()->create(['social_account_id' => $this->social->id, 'enabled' => true, 'tiktok_user_id' => HR_UID, 'chrome_only' => false]);
    AutoAccount::query()->create(['social_account_id' => $this->social->id, 'enabled' => true, 'daily_cap' => 40, 'window_start' => 0, 'window_end' => 24]);
    $made = app(ChromeJobs::class)->createClient($account->id, 'Chrome test', '1.4.6', 1);
    app(ChromeJobs::class)->touch($made['client'], 1, ['tiktok_user_id' => HR_UID, 'tiktok_username' => 'kenh_hr']);
    $this->client = $made['client']->refresh();

    AutoProduct::query()->create(['code' => 'tc01', 'name' => 'Kích rễ cực mạnh', 'short_name' => 'TC01', 'enabled' => true]);
});

afterEach(fn () => File::deleteDirectory($this->base));

/** Video Xưởng có file thật trong thư mục hub. */
function hrVideo(object $t, string $name = 'v1.mp4', array $over = []): AutoVideo
{
    $path = $t->hub.'/ra/2026-12-01/'.$name;
    file_put_contents($path, 'bytes-'.$name);

    return AutoVideo::query()->create($over + [
        'hub_id' => pathinfo($name, PATHINFO_FILENAME), 'hash' => hash('sha256', 'bytes-'.$name), 'path' => $path, 'source' => 'hub',
        'batch_date' => '2026-12-01', 'file_name' => $name, 'product_code' => 'tc01', 'status' => 'new', 'caption' => 'Cap',
        'meta' => ['giu_boi' => 'may-a', 'hub_claimed_at' => now()->toIso8601String(), 'url_file' => '/trypost/videos/x/file', 'owner_hold' => now()->toIso8601String()],
    ]);
}

function hrMover(): HubToRieng
{
    return app(HubToRieng::class);
}

function hrRun(object $t, array $videos, array $opt = [], string $mode = 'auto', string $sub = '', string $newName = ''): array
{
    return hrMover()->run(array_map(fn ($v) => $v->id, $videos), $t->folder, $mode, $sub, $newName, $opt);
}

/** Bài hẹn giờ cho video + job Chrome. */
function hrScheduled(object $t, AutoVideo $video, ?string $jobState, bool $other = false): Post
{
    $social = $other ? SocialAccount::factory()->tiktok()->create(['workspace_id' => $t->workspace->id, 'status' => AccountStatus::Connected, 'timezone' => 'Asia/Ho_Chi_Minh']) : $t->social;
    $at = CarbonImmutable::now('Asia/Ho_Chi_Minh')->addDay()->setTime(10, 0);
    $post = Post::factory()->forAccount($social)->create([
        'content' => 'x', 'media' => [], 'meta' => ['privacy_level' => 'PUBLIC_TO_EVERYONE'],
        'status' => PostStatus::Scheduled, 'scheduled_at' => $at->utc(),
    ]);
    $video->forceFill(['status' => 'scheduled', 'social_account_id' => $social->id, 'post_id' => $post->id, 'scheduled_for' => $at->utc()])->save();

    if ($jobState !== null) {
        ChromeJob::query()->create([
            'id' => 'ej_'.bin2hex(random_bytes(8)), 'post_id' => $post->id, 'social_account_id' => $social->id, 'attempt' => 1,
            'mode' => 'scheduled', 'expect_user_id' => HR_UID, 'media_path' => 'v/x.mp4', 'video_name' => 'x.mp4', 'caption' => 'x',
            'options' => ['visibility_type' => 0, 'schedule_time' => $at->utc()->format('Y-m-d\TH:i:s\Z')],
            'state' => $jobState, 'nonce' => bin2hex(random_bytes(8)), 'claim_token' => $jobState === 'queued' ? null : bin2hex(random_bytes(8)),
            'result' => $jobState === 'posted' ? ['outcome' => 'posted', 'item_id' => HR_ITEM, 'schedule_time' => $at->getTimestamp()] : null,
            'result_at' => $jobState === 'posted' ? now() : null,
        ]);
    }

    return $post;
}

test('preflight gom video theo tình trạng', function (): void {
    $new = hrVideo($this, 'a.mp4');
    $local = hrVideo($this, 'b.mp4');
    hrScheduled($this, $local, 'queued');
    $tiktok = hrVideo($this, 'c.mp4');
    hrScheduled($this, $tiktok, 'posted', true);
    $busy = hrVideo($this, 'd.mp4');
    hrScheduled($this, $busy, 'uploading', true);
    $posted = hrVideo($this, 'e.mp4', ['status' => 'posted', 'posted_at' => now()->subDay()]);
    $nofile = hrVideo($this, 'f.mp4');
    unlink($nofile->path);

    $res = $this->actingAs($this->owner)->postJson('/auto/kho/chuyen-rieng/kiem-tra', [
        'ids' => [$new->id, $local->id, $tiktok->id, $busy->id, $posted->id, $nofile->id], 'folder_id' => $this->folder->id, 'mode' => 'auto',
    ])->assertOk();
    $state = collect($res->json('videos'))->pluck('state', 'id');

    expect($state[$new->id])->toBe('chua')->and($state[$local->id])->toBe('hen_app')->and($state[$tiktok->id])->toBe('hen_tiktok')
        ->and($state[$busy->id])->toBe('dang')->and($state[$posted->id])->toBe('da_dang')->and($state[$nofile->id])->toBe('khong')
        ->and($res->json('folders.0.name'))->toBe('Kho A')
        ->and(collect($res->json('videos'))->firstWhere('id', $new->id)['dest'])->toBe(['sub' => 'TC01', 'new' => true]);
});

test('video mới được dời: file sang thư mục theo sản phẩm, dòng đổi tại chỗ, hub không nạp lại, quét không tạo bản trùng', function (): void {
    $v = hrVideo($this, 'v1.mp4');
    $old = $v->path;
    $id = $v->id;

    $r = hrRun($this, [$v]);
    $v->refresh();

    expect($r['moved'])->toBe(1)->and($r['skipped'])->toBe([])
        ->and(is_file($old))->toBeFalse()
        ->and($v->id)->toBe($id)->and($v->source)->toBe('rieng')->and($v->hub_id)->toBeNull()
        ->and($v->path)->toBe($this->root.'/TC01/v1.mp4')->and(is_file($v->path))->toBeTrue()
        ->and($v->meta['folder_id'])->toBe($this->folder->id)->and($v->meta['rel_path'])->toBe('TC01/v1.mp4')
        ->and($v->meta['from_hub_id'])->toBe('v1')->and($v->meta['product_by'])->toBe('kid')
        ->and($v->meta)->not->toHaveKeys(['giu_boi', 'hub_claimed_at', 'owner_hold', 'url_file'])
        ->and($v->product_code)->toBe('tc01')->and($v->caption)->toBe('Cap');

    // Hub vẫn liệt kê id này (cả khi file còn): không nạp lại.
    config(['fork.auto.hub_api.key' => 'k', 'fork.auto.hub_api.url' => 'http://hub.test']);
    file_put_contents($old, 'bytes-v1.mp4');
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(['hub.test/trypost/videos*' => Http::response(['videos' => [[
        'id' => 'v1', 'file' => 'ra/2026-12-01/v1.mp4', 'sha256' => hash('sha256', 'khac'), 'ma' => 'tc01', 'quy_cach' => null,
        'caption' => 'Mới', 'hashtag' => [], 'ten_gio' => '', 'anh_bia' => null, 'ngay_lam' => '2026-12-01', 'thoi_luong' => 10,
    ]]])]);
    app(VideoLibrary::class)->ingest();
    expect(AutoVideo::query()->count())->toBe(1)->and(AutoVideo::query()->first()->source)->toBe('rieng');

    // Bộ quét Kho riêng thấy đường dẫn đã biết: không thêm dòng.
    app(RiengScanner::class)->scan();
    expect(AutoVideo::query()->where('source', 'rieng')->count())->toBe(1);
});

test('tên trùng thêm (2), (3) và không ghi đè; thư mục có sẵn theo tên sản phẩm được dùng lại', function (): void {
    File::ensureDirectoryExists($this->root.'/Kích rễ cực mạnh');
    file_put_contents($this->root.'/Kích rễ cực mạnh/v1.mp4', 'cu');
    file_put_contents($this->root.'/Kích rễ cực mạnh/v1 (2).mp4', 'cu2');
    $v = hrVideo($this, 'v1.mp4');

    hrRun($this, [$v]);

    expect($v->refresh()->path)->toBe($this->root.'/Kích rễ cực mạnh/v1 (3).mp4')
        ->and(file_get_contents($this->root.'/Kích rễ cực mạnh/v1.mp4'))->toBe('cu')
        ->and(file_get_contents($v->path))->toBe('bytes-v1.mp4');
});

test('"Tự theo sản phẩm" ưu tiên thư mục có nhiều video riêng cùng sản phẩm nhất; chọn tay: gốc, thư mục con, tạo mới', function (): void {
    File::ensureDirectoryExists($this->root.'/nhom-a');
    File::ensureDirectoryExists($this->root.'/nhom-b');
    foreach ([['nhom-b', 'x1.mp4'], ['nhom-b', 'x2.mp4'], ['nhom-a', 'y1.mp4']] as [$d, $f]) {
        AutoVideo::query()->create(['hash' => hash('sha256', $f), 'path' => $this->root."/$d/$f", 'source' => 'rieng', 'batch_date' => '2026-12-01', 'file_name' => $f, 'status' => 'new',
            'product_code' => 'tc01', 'meta' => ['folder_id' => $this->folder->id, 'rel_path' => "$d/$f"]]);
    }
    $v = hrVideo($this);
    $none = hrVideo($this, 'n.mp4', ['product_code' => null]);
    $mover = hrMover();
    $vs = collect([$v, $none]);

    expect($mover->destinations($this->folder, $vs, 'auto')[$v->id])->toBe(['sub' => 'nhom-b', 'new' => false])
        ->and($mover->destinations($this->folder, $vs, 'auto')[$none->id])->toBe(['sub' => '', 'new' => false])
        ->and($mover->destinations($this->folder, $vs, 'chon', 'nhom-a')[$v->id])->toBe(['sub' => 'nhom-a', 'new' => false])
        ->and($mover->destinations($this->folder, $vs, 'chon', '')[$v->id])->toBe(['sub' => '', 'new' => false])
        ->and($mover->destinations($this->folder, $vs, 'chon', '', 'Mới/../x')[$v->id]['sub'])->toBe('Mới .. x')
        ->and(fn () => $mover->destinations($this->folder, $vs, 'chon', '../ngoai'))->toThrow(RuntimeException::class);
});

test('đã xếp lịch chưa lên TikTok: cần tick mới huỷ lịch rồi dời', function (): void {
    $v = hrVideo($this);
    $post = hrScheduled($this, $v, 'queued');

    $r = hrRun($this, [$v]);
    expect($r['moved'])->toBe(0)->and($r['skipped'])->toHaveCount(1)->and($v->refresh()->source)->toBe('hub')->and($v->status)->toBe('scheduled');

    $r = hrRun($this, [$v], ['cancel_local' => true]);
    $v->refresh();
    expect($r['moved'])->toBe(1)->and($v->source)->toBe('rieng')->and($v->status)->toBe('new')->and($v->post_id)->toBeNull()
        ->and(Post::query()->whereKey($post->id)->exists())->toBeFalse()->and($v->meta)->not->toHaveKey('owner_hold');
});

test('đã hẹn trên TikTok: xếp lệnh xoá, dời sau khi TikTok xác nhận', function (): void {
    $v = hrVideo($this);
    $post = hrScheduled($this, $v, 'posted');

    expect(hrRun($this, [$v])['skipped'])->toHaveCount(1);

    $r = hrRun($this, [$v], ['cancel_tiktok' => true]);
    $v->refresh();
    expect($r['queued'])->toBe(1)->and($r['moved'])->toBe(0)->and($v->source)->toBe('hub')->and(is_file($v->path))->toBeTrue()
        ->and($v->meta['move_to_rieng']['folder_id'])->toBe($this->folder->id);

    $row = Reschedule::query()->firstOrFail();
    $svc = app(Reschedules::class);
    expect($svc->claim($row->id, $row->nonce, $this->client)['ok'])->toBeTrue();
    // Chưa xác nhận: không dời.
    $svc->ingestResult($row->id, $row->nonce, ['outcome' => 'failed', 'reason' => 'not_deleted', 'item_id' => HR_ITEM]);
    expect($v->refresh()->source)->toBe('hub');

    $row = Reschedule::query()->firstOrFail();
    $v->refresh();
    $r2 = hrRun($this, [$v], ['cancel_tiktok' => true]);
    $row = Reschedule::query()->where('state', 'pending')->firstOrFail();
    expect($svc->claim($row->id, $row->nonce, $this->client)['ok'])->toBeTrue();
    $svc->ingestResult($row->id, $row->nonce, ['outcome' => 'deleted', 'verified' => true, 'item_id' => HR_ITEM, 'delete_sent' => true]);

    $v->refresh();
    expect($v->source)->toBe('rieng')->and($v->status)->toBe('new')->and(is_file($v->path))->toBeTrue()
        ->and(str_starts_with($v->path, $this->root.'/'))->toBeTrue()->and($v->meta)->not->toHaveKey('move_to_rieng');
});

test('đã đăng: cần tick mới chuyển, giữ nguyên trạng thái Đã đăng', function (): void {
    $v = hrVideo($this, 'p.mp4', ['status' => 'posted', 'posted_at' => now()->subDay(), 'post_id' => null]);

    expect(hrRun($this, [$v])['skipped'])->toHaveCount(1)->and($v->refresh()->source)->toBe('hub');

    $r = hrRun($this, [$v], ['posted' => true]);
    $v->refresh();
    expect($r['moved'])->toBe(1)->and($v->status)->toBe('posted')->and($v->source)->toBe('rieng')->and(is_file($v->path))->toBeTrue();
});

test('đang đăng (Chrome đang tải lên) không chuyển được', function (): void {
    $v = hrVideo($this);
    hrScheduled($this, $v, 'uploading');

    $r = hrRun($this, [$v], ['cancel_local' => true, 'cancel_tiktok' => true]);

    expect($r['moved'])->toBe(0)->and($r['skipped'][0]['reason'])->toContain('Đang đăng')->and($v->refresh()->source)->toBe('hub');
});

test('không tạo được thư mục đích thì giữ nguyên file và dòng video', function (): void {
    $v = hrVideo($this);
    // Dòng có hash trùng sau khi đổi? Ép lỗi: hash của video đã bị người khác xoá giữa chừng không dễ — dùng thư mục đích là file thường.
    file_put_contents($this->root.'/TC01', 'la-file');

    $r = hrRun($this, [$v]);

    expect($r['moved'])->toBe(0)->and($r['skipped'])->toHaveCount(1)->and(is_file($v->refresh()->path))->toBeTrue()->and($v->source)->toBe('hub');
});

test('file cũ trong Xưởng đang bị giữ: vẫn chuyển được, ghi nhớ file cũ, lượt nạp sau xoá và hub không nạp lại', function (): void {
    // Giả lập khác ổ đĩa (rename hỏng) và file cũ bị giữ.
    $mover = new class extends HubToRieng
    {
        public bool $locked = true;

        protected function renameFile(string $src, string $dst): bool
        {
            return false;
        }

        protected function deleteSource(string $path, bool $retry = true): bool
        {
            return ! $this->locked && @unlink($path);
        }
    };
    app()->instance(HubToRieng::class, $mover);

    $v = hrVideo($this, 'v1.mp4');
    $old = $v->path;
    $r = hrRun($this, [$v]);
    $v->refresh();

    expect($r['moved'])->toBe(1)->and($r['stale'])->toBe(1)->and($r['skipped'])->toBe([])
        ->and($v->source)->toBe('rieng')->and(is_file($v->path))->toBeTrue()
        ->and(is_file($old))->toBeTrue()->and($v->meta['stale_source'])->toBe($old);

    // Hub còn liệt kê file cũ: không nạp lại, và lượt nạp chưa xoá được thì giữ ghi nhớ.
    config(['fork.auto.hub_api.key' => 'k', 'fork.auto.hub_api.url' => 'http://hub.test']);
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(['hub.test/trypost/videos*' => Http::response(['videos' => [[
        'id' => 'v1', 'file' => 'ra/2026-12-01/v1.mp4', 'sha256' => hash('sha256', 'bytes-v1.mp4'), 'ma' => 'tc01', 'quy_cach' => null,
        'caption' => 'Mới', 'hashtag' => [], 'ten_gio' => '', 'anh_bia' => null, 'ngay_lam' => '2026-12-01', 'thoi_luong' => 10,
    ]]])]);
    app(VideoLibrary::class)->ingest();
    expect(AutoVideo::query()->count())->toBe(1)->and($v->refresh()->meta['stale_source'] ?? null)->toBe($old);

    $mover->locked = false;
    app(VideoLibrary::class)->ingest();
    expect(is_file($old))->toBeFalse()->and($v->refresh()->meta)->not->toHaveKey('stale_source')
        ->and(AutoVideo::query()->count())->toBe(1)->and(is_file($v->path))->toBeTrue();
});
