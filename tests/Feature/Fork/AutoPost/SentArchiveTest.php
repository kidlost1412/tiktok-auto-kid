<?php

declare(strict_types=1);

use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Status as AccountStatus;
use App\Fork\AutoPost\Hub\HubApi;
use App\Fork\AutoPost\KhoStore;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoSetting;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\Ai\RiengAutoPoster;
use App\Fork\AutoPost\Rieng\Ai\RiengAutoSettings;
use App\Fork\AutoPost\Rieng\RiengFolder;
use App\Fork\AutoPost\Rieng\RiengInfo;
use App\Fork\AutoPost\Rieng\RiengReady;
use App\Fork\AutoPost\Rieng\RiengScanner;
use App\Fork\AutoPost\SentArchive;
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
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake();
    Cache::flush();
    $tmp = str_replace('\\', '/', sys_get_temp_dir());
    $this->hub = $tmp.'/sent-hub-'.bin2hex(random_bytes(4));
    $this->own = $tmp.'/sent-own-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->hub.'/kho-dang');
    File::ensureDirectoryExists($this->own);
    config(['fork.auto.hub_path' => $this->hub, 'fork.auto.settle_seconds' => 0, 'fork.auto.hub_api.key' => '', 'trypost.self_hosted' => true]);
    app()->instance(RiengReady::class, new RiengReady(fn (string $p): ?float => 5.0, fn () => null));

    $acct = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $acct->id]);
    $acct->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $acct->id, 'user_id' => $this->owner->id]);
    $this->social = SocialAccount::factory()->tiktok()->create([
        'workspace_id' => $this->workspace->id, 'status' => AccountStatus::Connected, 'timezone' => 'Asia/Ho_Chi_Minh', 'username' => 'kenh_a',
    ]);
    ChromeAccount::query()->create(['social_account_id' => $this->social->id, 'enabled' => true, 'tiktok_user_id' => '7012345678901234501', 'chrome_only' => false]);
    AutoAccount::query()->create(['social_account_id' => $this->social->id, 'enabled' => true, 'daily_cap' => 8, 'window_start' => 0, 'window_end' => 24]);
    AutoProduct::create(['code' => 'nano-dong', 'name' => 'Nano Đồng', 'short_name' => 'NanoĐồng', 'facts' => [], 'enabled' => true]);
    $this->folder = RiengFolder::create(['path' => $this->own, 'social_account_id' => (string) \Illuminate\Support\Str::uuid()]);

    // Video riêng đã xếp lịch trên kênh (có bài + job Chrome); $jobState = trạng thái job Chrome của bài.
    $this->sent = function (string $rel, string $jobState = 'posted', string $status = 'scheduled', string $mode = 'scheduled'): AutoVideo {
        $path = $this->own.'/'.$rel;
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, 'video-'.$rel);
        $post = Post::factory()->forAccount($this->social)->create([
            'content' => 'x', 'status' => PostStatus::Scheduled, 'scheduled_at' => CarbonImmutable::now()->addDay()->utc(),
        ]);
        ChromeJob::query()->create([
            'id' => 'ej_'.bin2hex(random_bytes(8)), 'post_id' => $post->id, 'social_account_id' => $this->social->id, 'attempt' => 1,
            'mode' => $mode, 'expect_user_id' => '7012345678901234501', 'media_path' => 'medias/'.bin2hex(random_bytes(4)).'.mp4', 'video_name' => 'x.mp4', 'caption' => 'x',
            'options' => ['visibility_type' => 0], 'state' => $jobState, 'nonce' => bin2hex(random_bytes(8)), 'claim_token' => bin2hex(random_bytes(8)),
            'result' => $jobState === 'posted' ? ['outcome' => 'posted'] : null, 'result_at' => $jobState === 'posted' ? now() : null,
        ]);

        return AutoVideo::create([
            'hash' => hash('sha256', 'video-'.$rel), 'content_hash' => hash('sha256', 'video-'.$rel), 'path' => $path, 'source' => 'rieng', 'batch_date' => '2026-11-09',
            'file_name' => basename($rel), 'status' => $status, 'product_code' => 'nano-dong', 'social_account_id' => $this->social->id, 'post_id' => $post->id,
            'scheduled_for' => $post->scheduled_at, 'caption' => 'cap', 'caption_source' => 'kid',
            'meta' => ['folder_id' => $this->folder->id, 'rel_path' => $rel],
        ]);
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->hub);
    File::deleteDirectory($this->own);
});

// ---------------------------------------------------------------- Kho riêng: dời + dấu vân tay

test('a private video scheduled on TikTok moves into Đã đăng keeping its sub-path, with a fingerprint json', function () {
    $v = ($this->sent)('ngay-1/a.mp4');
    $hash = $v->content_hash;

    expect(app(SentArchive::class)->archive($v))->toBeTrue();

    $v->refresh();
    $target = $this->own.'/Đã đăng/ngay-1/a.mp4';
    expect($v->path)->toBe($target)->and(is_file($target))->toBeTrue()->and(is_file($this->own.'/ngay-1/a.mp4'))->toBeFalse()
        ->and($v->meta['rel_path'])->toBe('Đã đăng/ngay-1/a.mp4')->and($v->meta['sent_from']['rel_path'])->toBe('ngay-1/a.mp4')
        ->and($v->status)->toBe('scheduled');

    $print = json_decode(file_get_contents($this->own.'/Đã đăng/_dau-van-tay/'.$hash.'.json'), true);
    expect($print)->toMatchArray(['file' => 'a.mp4', 'content_hash' => $hash, 'kenh' => 'kenh_a', 'ma' => 'nano-dong', 'trang_thai' => 'da_hen'])
        ->and($print['luc'])->not->toBeNull();

    // Chạy lại không dời thêm, không lỗi.
    expect(app(SentArchive::class)->archive($v))->toBeTrue()->and($v->refresh()->path)->toBe($target);
});

test('the Chrome result for a scheduled job moves the file, and markPosted keeps it there with the link in the fingerprint', function () {
    $v = ($this->sent)('b.mp4', 'authorized');
    $job = ChromeJob::query()->where('post_id', $v->post_id)->firstOrFail();

    expect(is_file($this->own.'/b.mp4'))->toBeTrue();

    app(ChromeJobs::class)->ingestResult($job->id, ['outcome' => 'posted']);

    $v->refresh();
    expect($v->path)->toBe($this->own.'/Đã đăng/b.mp4')->and(is_file($v->path))->toBeTrue();

    $v->forceFill(['stats' => ['link' => 'https://www.tiktok.com/@kenh_a/video/123']])->save();
    app(VideoLibrary::class)->markPosted($v, '123');
    $v->refresh();
    $print = json_decode(file_get_contents($this->own.'/Đã đăng/_dau-van-tay/'.$v->content_hash.'.json'), true);

    expect($v->status)->toBe('posted')->and($v->path)->toBe($this->own.'/Đã đăng/b.mp4')
        ->and($print['trang_thai'])->toBe('da_dang')->and($print['tiktok_link'])->toBe('https://www.tiktok.com/@kenh_a/video/123')->and($print['tiktok_video_id'])->toBe('123');
});

test('a direct post (mode now) is only moved once posted, never while the job is still open', function () {
    $v = ($this->sent)('c.mp4', 'posted', 'scheduled', 'now');

    expect(app(SentArchive::class)->archive($v))->toBeFalse()->and(is_file($this->own.'/c.mp4'))->toBeTrue();

    $v->forceFill(['status' => 'posted', 'posted_at' => now()])->save();

    expect(app(SentArchive::class)->archive($v))->toBeTrue()->and(is_file($this->own.'/Đã đăng/c.mp4'))->toBeTrue();
});

test('the file stays while a Chrome job of the post is still open, and the periodic scan moves it afterwards', function () {
    $v = ($this->sent)('d.mp4');
    ChromeJob::query()->where('post_id', $v->post_id)->update(['state' => 'posted']);
    // Một lượt giao khác của cùng bài đang mở.
    ChromeJob::query()->create([
        'id' => 'ej_'.bin2hex(random_bytes(8)), 'post_id' => $v->post_id, 'social_account_id' => $this->social->id, 'attempt' => 2,
        'mode' => 'scheduled', 'expect_user_id' => '7012345678901234501', 'media_path' => 'medias/z.mp4', 'video_name' => 'x.mp4', 'caption' => 'x',
        'options' => ['visibility_type' => 0], 'state' => 'uploading', 'nonce' => bin2hex(random_bytes(8)), 'claim_token' => bin2hex(random_bytes(8)),
    ]);

    expect(app(SentArchive::class)->archive($v))->toBeFalse()->and(is_file($this->own.'/d.mp4'))->toBeTrue();

    // Job mở thứ hai xong (posted) thì lượt quét kế dời được.
    ChromeJob::query()->where('post_id', $v->post_id)->update(['state' => 'posted']);
    app(RiengScanner::class)->scan();

    expect(is_file($this->own.'/Đã đăng/d.mp4'))->toBeTrue()->and(is_file($this->own.'/d.mp4'))->toBeFalse()->and($v->refresh()->path)->toBe($this->own.'/Đã đăng/d.mp4');
});

test('a video not yet on TikTok (job queued) is never moved', function () {
    $v = ($this->sent)('e.mp4', 'queued');

    expect(app(SentArchive::class)->archive($v))->toBeFalse()->and(is_file($this->own.'/e.mp4'))->toBeTrue();
});

test('a name clash inside Đã đăng gets the video id, nothing is overwritten', function () {
    File::ensureDirectoryExists($this->own.'/Đã đăng');
    file_put_contents($this->own.'/Đã đăng/f.mp4', 'cu');
    $v = ($this->sent)('f.mp4');

    app(SentArchive::class)->archive($v);

    expect(file_get_contents($this->own.'/Đã đăng/f.mp4'))->toBe('cu')->and($v->refresh()->path)->toBe($this->own.'/Đã đăng/f-'.$v->id.'.mp4')
        ->and($v->file_name)->toBe('f-'.$v->id.'.mp4');
});

// ---------------------------------------------------------------- Quét bỏ qua Đã đăng

test('the scanner ignores everything under Đã đăng and does not list it as a sub-folder', function () {
    File::ensureDirectoryExists($this->own.'/Đã đăng/ngay-1');
    File::ensureDirectoryExists($this->own.'/ngay-2');
    file_put_contents($this->own.'/Đã đăng/ngay-1/x.mp4', 'xx');
    file_put_contents($this->own.'/ngay-2/y.mp4', 'yy');
    file_put_contents($this->own.'/z.mp4', 'zz');

    $r = app(RiengScanner::class)->scan();

    expect($r['new'])->toBe(2)->and(AutoVideo::query()->pluck('file_name')->sort()->values()->all())->toBe(['y.mp4', 'z.mp4']);

    // Chip thư mục con: video đã dời vào "Đã đăng/" vẫn tính theo thư mục cũ, không có chip "Đã đăng".
    $v = ($this->sent)('ngay-2/w.mp4');
    app(SentArchive::class)->archive($v);
    $this->actingAs($this->owner)->get('/auto/kho/rieng?folder='.$this->folder->id)->assertInertia(
        fn ($page) => $page->where('subfolders', fn ($subs) => collect($subs)->pluck('dir')->sort()->values()->all() === ['', 'ngay-2']
            && collect($subs)->firstWhere('dir', 'ngay-2')['count'] === 2),
    );
});

test('deleting posted files from Đã đăng raises no flag and nothing is re-ingested', function () {
    $v = ($this->sent)('g.mp4');
    app(SentArchive::class)->archive($v);
    $v->forceFill(['status' => 'posted', 'posted_at' => now()->subHour()])->save();
    @unlink($this->own.'/Đã đăng/g.mp4');

    $r = app(RiengScanner::class)->scan();
    $v->refresh();

    expect($r['gone'])->toBe(0)->and($r['new'])->toBe(0)->and($v->status)->toBe('posted')->and($v->files_deleted_at)->toBeNull()->and($v->skip_reason)->toBeNull()
        ->and(AutoVideo::query()->count())->toBe(1);
});

test('a posted video whose file the owner already removed is marked done silently', function () {
    $v = ($this->sent)('h.mp4');
    @unlink($v->path);

    expect(app(SentArchive::class)->archive($v))->toBeTrue()
        ->and($v->refresh()->path)->toBe($this->own.'/h.mp4')->and($v->files_deleted_at)->toBeNull()->and($v->meta['sent_done'])->not->toBeNull()
        ->and(is_file($this->own.'/Đã đăng/_dau-van-tay/'.$v->content_hash.'.json'))->toBeTrue();
});

// ---------------------------------------------------------------- Trùng video đã đăng

test('a new file identical to a posted video gets the "Đã đăng trên @kênh" badge with the link and stays out of auto posting', function () {
    $v = ($this->sent)('i.mp4');
    app(SentArchive::class)->archive($v);
    $v->forceFill(['status' => 'posted', 'posted_at' => now()->subHours(3), 'stats' => ['link' => 'https://www.tiktok.com/@kenh_a/video/9']])->save();

    // Anh xoá file đã đăng, rồi thả lại đúng video đó vào Kho riêng.
    @unlink($v->path);
    file_put_contents($this->own.'/lai.mp4', 'video-i.mp4');
    $r = app(RiengScanner::class)->scan();

    $dup = AutoVideo::query()->where('file_name', 'lai.mp4')->firstOrFail();
    $info = (new RiengInfo)->duplicates([$dup])[$dup->id];

    expect($r['duplicate'])->toBe(1)->and($dup->meta['duplicate_of'])->toBe($v->id)
        ->and($info['sent'])->toBeTrue()->and($info['channel'])->toBe('@kenh_a')->and($info['link'])->toBe('https://www.tiktok.com/@kenh_a/video/9')
        ->and($info['text'])->toStartWith('Đã đăng trên @kenh_a · ');

    // Badge hiện trên trang Kho riêng.
    $this->actingAs($this->owner)->get('/auto/kho/rieng?folder='.$this->folder->id)->assertInertia(
        fn ($page) => $page->where('videos.data', fn ($rows) => collect($rows)->firstWhere('id', $dup->id)['duplicate']['sent'] === true),
    );

    // Tự đăng: kể cả cài "cứ đăng video trùng" vẫn chờ anh bấm "Vẫn đăng".
    RiengAutoSettings::update(['enabled' => true, 'duplicates' => 'allow']);
    $dup->forceFill(['product_code' => 'nano-dong', 'caption' => 'cap', 'caption_source' => 'kid'])->save();
    $poster = app(RiengAutoPoster::class);

    expect($poster->blocker($dup, null, null, RiengAutoSettings::get()))->toContain('Đã đăng trên @kenh_a')->toContain('Vẫn đăng');

    $dup->forceFill(['meta' => [...$dup->meta, 'dup_ok' => true]])->save();
    expect($poster->blocker($dup->refresh(), null, null, RiengAutoSettings::get()))->toBeNull();
});

test('a duplicate of a video that is only scheduled on TikTok says "Đã hẹn", a duplicate of an unsent video keeps the old wording', function () {
    $sent = ($this->sent)('j.mp4');
    $queued = ($this->sent)('k.mp4', 'queued');
    $dupSent = AutoVideo::create(['hash' => 'd1', 'path' => $this->own.'/j2.mp4', 'source' => 'rieng', 'batch_date' => '2026-11-09', 'file_name' => 'j2.mp4', 'status' => 'new', 'meta' => ['duplicate_of' => $sent->id]]);
    $dupQueued = AutoVideo::create(['hash' => 'd2', 'path' => $this->own.'/k2.mp4', 'source' => 'rieng', 'batch_date' => '2026-11-09', 'file_name' => 'k2.mp4', 'status' => 'new', 'meta' => ['duplicate_of' => $queued->id]]);

    $d = (new RiengInfo)->duplicates([$dupSent, $dupQueued]);

    expect($d[$dupSent->id]['sent'])->toBeTrue()->and($d[$dupSent->id]['text'])->toStartWith('Đã hẹn trên @kenh_a')
        ->and($d[$dupQueued->id]['sent'])->toBeFalse()->and($d[$dupQueued->id]['text'])->toStartWith('Trùng video #');
});

test('with the original gone from the DB the fingerprint json still recognises the video', function () {
    $v = ($this->sent)('l.mp4');
    app(SentArchive::class)->archive($v);
    $v->forceFill(['status' => 'posted', 'posted_at' => now()->subHours(3)])->save();
    app(SentArchive::class)->archive($v);
    $hash = $v->content_hash;
    @unlink($v->path);
    $v->delete();

    file_put_contents($this->own.'/l-lai.mp4', 'video-l.mp4');
    app(RiengScanner::class)->scan();

    $dup = AutoVideo::query()->firstOrFail();
    $info = (new RiengInfo)->duplicates([$dup])[$dup->id];
    RiengAutoSettings::update(['enabled' => true, 'duplicates' => 'allow']);
    $dup->forceFill(['product_code' => 'nano-dong', 'caption' => 'cap', 'caption_source' => 'kid'])->save();

    expect($dup->content_hash)->toBe($hash)->and($dup->meta['sent_print']['kenh'])->toBe('kenh_a')
        ->and($info['sent'])->toBeTrue()->and($info['text'])->toStartWith('Đã đăng trên @kenh_a')
        ->and(app(RiengAutoPoster::class)->blocker($dup, null, null, RiengAutoSettings::get()))->toContain('Vẫn đăng');
});

// ---------------------------------------------------------------- Kho Xưởng

test('a hub video moves into da-dang/<scheduled date> as soon as TikTok has the schedule, and markPosted does not move it again', function () {
    file_put_contents($this->hub.'/kho-dang/p1.mp4', 'video-hub');
    $post = Post::factory()->forAccount($this->social)->create(['content' => 'x', 'status' => PostStatus::Scheduled, 'scheduled_at' => CarbonImmutable::parse('2026-12-20 03:00:00', 'UTC')]);
    $job = ChromeJob::query()->create([
        'id' => 'ej_'.bin2hex(random_bytes(8)), 'post_id' => $post->id, 'social_account_id' => $this->social->id, 'attempt' => 1,
        'mode' => 'scheduled', 'expect_user_id' => '7012345678901234501', 'media_path' => 'medias/h.mp4', 'video_name' => 'x.mp4', 'caption' => 'x',
        'options' => ['visibility_type' => 0], 'state' => 'authorized', 'nonce' => bin2hex(random_bytes(8)), 'claim_token' => bin2hex(random_bytes(8)),
    ]);
    $v = AutoVideo::create([
        'hash' => hash('sha256', 'video-hub'), 'path' => $this->hub.'/kho-dang/p1.mp4', 'json_path' => $this->hub.'/kho-dang/p1.json', 'source' => 'kho', 'batch_date' => '2026-12-01',
        'file_name' => 'p1.mp4', 'status' => 'scheduled', 'product_code' => 'nano-dong', 'social_account_id' => $this->social->id, 'post_id' => $post->id,
        'scheduled_for' => $post->scheduled_at, 'caption' => 'cap',
    ]);
    file_put_contents($this->hub.'/kho-dang/p1.json', '{}');

    // Job còn mở (chưa xong trên TikTok): chưa dời.
    expect(app(SentArchive::class)->archive($v))->toBeFalse()->and(is_file($this->hub.'/kho-dang/p1.mp4'))->toBeTrue();

    app(ChromeJobs::class)->ingestResult($job->id, ['outcome' => 'posted']);

    $v->refresh();
    $dir = $this->hub.'/da-dang/2026-12-20';
    expect($v->status)->toBe('scheduled')->and($v->path)->toBe($dir.'/p1.mp4')->and(is_file($dir.'/p1.mp4'))->toBeTrue()
        ->and(is_file($this->hub.'/kho-dang/p1.mp4'))->toBeFalse()->and(is_file($dir.'/p1.json'))->toBeTrue();
    $result = json_decode(file_get_contents($dir.'/p1.ket-qua.json'), true);
    expect($result)->toMatchArray(['kenh' => 'kenh_a', 'trang_thai' => 'da_hen']);

    // Tới giờ bài lên thật: file đã ở da-dang, chỉ cập nhật ket-qua.json.
    $v->forceFill(['stats' => ['link' => 'https://www.tiktok.com/@kenh_a/video/5']])->save();
    app(VideoLibrary::class)->markPosted($v, '5');
    $v->refresh();
    $result = json_decode(file_get_contents($dir.'/p1.ket-qua.json'), true);

    expect($v->status)->toBe('posted')->and($v->path)->toBe($dir.'/p1.mp4')->and($result)->toMatchArray(['trang_thai' => 'da_dang', 'tiktok_video_id' => '5', 'tiktok_link' => 'https://www.tiktok.com/@kenh_a/video/5'])
        ->and(HubApi::enabled())->toBeFalse();
});

test('the hub sweep moves a scheduled-on-TikTok video the Chrome hook missed, and respects retention xoa_ngay', function () {
    file_put_contents($this->hub.'/kho-dang/p2.mp4', 'video-hub-2');
    $v = ($this->sent)('p2.mp4');
    $v->forceFill(['source' => 'kho', 'path' => $this->hub.'/kho-dang/p2.mp4', 'json_path' => null, 'meta' => null])->save();
    AutoSetting::write(KhoStore::RETENTION_KEY, 'xoa_ngay');

    expect(app(SentArchive::class)->sweep(['kho']))->toBe(1);

    $v->refresh();
    expect(is_file($v->path))->toBeFalse()->and(str_starts_with($v->path, $this->hub.'/da-dang/'))->toBeTrue()->and($v->files_deleted_at)->not->toBeNull()
        ->and(is_file(substr($v->path, 0, -4).'.ket-qua.json'))->toBeTrue();
    // Lượt sau không làm gì nữa.
    expect(app(SentArchive::class)->sweep(['kho']))->toBe(0);
});
