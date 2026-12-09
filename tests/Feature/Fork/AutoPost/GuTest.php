<?php

declare(strict_types=1);

use App\Fork\AutoPost\Hub\GuDemand;
use App\Fork\AutoPost\Hub\HubGu;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\AutoPost\Scheduling\PlanPreview;
use App\Fork\AutoPost\VideoLibrary;
use App\Models\Account;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    $this->hub = str_replace('\\', '/', sys_get_temp_dir()).'/hub-gu-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->hub.'/ra/2026-12-01');
    config([
        'fork.auto.hub_path' => $this->hub, 'fork.auto.settle_seconds' => 0, 'trypost.self_hosted' => true,
        'fork.auto.hub_api.key' => 'k', 'fork.auto.hub_api.url' => 'http://hub.test',
    ]);
    foreach (['tc01', 'tc02'] as $code) {
        AutoProduct::query()->create(['code' => $code, 'name' => $code, 'short_name' => $code, 'facts' => [], 'enabled' => true]);
    }
    $this->lib = app(VideoLibrary::class);
});

afterEach(fn () => File::deleteDirectory($this->hub));

function guFake(array|Closure $stubs): void
{
    Http::swap(new Factory);
    Http::fake($stubs);
}

function guHub(string $default = 'khoi-dau'): array
{
    return ['hub.test/trypost/gu' => Http::response(['mac_dinh' => $default, 'goi' => [
        ['id' => 'khoi-dau', 'ten' => 'Khởi đầu', 'phien_ban' => 1, 'mo_ta' => '', 'tac_gia' => ''],
        ['id' => 'kid', 'ten' => 'Kid', 'phien_ban' => 1, 'mo_ta' => '', 'tac_gia' => ''],
    ]])];
}

function guVideo(string $id, ?string $gu, array $over = []): AutoVideo
{
    return AutoVideo::create($over + [
        'hub_id' => $id, 'hash' => hash('sha256', $id), 'path' => '/x/'.$id.'.mp4', 'batch_date' => '2026-12-01', 'file_name' => $id.'.mp4',
        'source' => 'hub', 'status' => 'new', 'product_code' => 'tc01', 'caption' => 'x', 'hashtags' => ['#a'], 'caption_source' => 'hub', 'gu' => $gu,
    ]);
}

function guChannel(array $auto = []): SocialAccount
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);
    $sa = SocialAccount::factory()->tiktok()->create(['workspace_id' => $workspace->id]);
    AutoAccount::create(array_merge(['social_account_id' => $sa->id, 'enabled' => true, 'daily_cap' => 8], $auto));

    return $sa;
}

/** Cho kênh `$sa` chọn được sản phẩm `$code` (có link giỏ hàng hợp lệ), để GuDemand coi là sản phẩm planner cho phép. */
function guLink(SocialAccount $sa, string $code): void
{
    $pid = '17293847560'.random_int(10000000, 99999999);
    ShopProduct::create(['social_account_id' => $sa->id, 'product_id' => $pid, 'source' => 'my_shop', 'title' => $code, 'stock_num' => 5, 'synced_at' => now()]);
    ProductLink::create(['social_account_id' => $sa->id, 'auto_product_id' => $code, 'shop_product_id' => $pid, 'display_name' => $code]);
}

it('ingest lưu gu của video, thiếu thì null', function (): void {
    $item = fn (string $id, array $over = []) => $over + [
        'id' => $id, 'file' => "ra/2026-12-01/{$id}.mp4", 'sha256' => hash('sha256', $id), 'ma' => 'tc01', 'quy_cach' => null,
        'caption' => 'x', 'hashtag' => ['#a'], 'ngay_lam' => '2026-12-01', 'url_file' => "/trypost/file/{$id}",
    ];
    guFake(['hub.test/trypost/videos*' => Http::response(['videos' => [$item('a', ['gu' => 'kid']), $item('b')]])]);
    $this->lib->ingest();

    expect(AutoVideo::where('hub_id', 'a')->value('gu'))->toBe('kid')->and(AutoVideo::where('hub_id', 'b')->value('gu'))->toBeNull();
});

it('gu mặc định: lấy từ hub, hub tắt thì dùng giá trị lần trước, chưa có thì khoi-dau', function (): void {
    guFake(fn () => throw new ConnectionException('down'));
    expect(app(HubGu::class)->default())->toBe('khoi-dau');

    Cache::flush();
    guFake(guHub('kid'));
    expect(app(HubGu::class)->default())->toBe('kid');

    Cache::forget('fork-hub:gu:fresh');
    guFake(fn () => throw new ConnectionException('down'));
    expect(app(HubGu::class)->default())->toBe('kid');
});

it('reserveNext: kênh không đặt gu chỉ lấy gu mặc định (kể cả video gu null)', function (): void {
    guFake(guHub());
    $sa = guChannel();
    guVideo('k', 'kid');
    $old = guVideo('o', null);

    expect($this->lib->reserveNext($sa)?->id)->toBe($old->id)
        ->and($this->lib->reserveNext($sa))->toBeNull()
        ->and($this->lib->guShortage)->toBe(['khoi-dau'])
        ->and(AutoVideo::where('hub_id', 'k')->value('status'))->toBe('new');
});

it('reserveNext: kênh gu kid chỉ lấy kid, hết hàng thì để trống chứ không mượn gu khác', function (): void {
    guFake(guHub());
    $sa = guChannel(['gu_codes' => ['kid']]);
    guVideo('d', 'khoi-dau');
    guVideo('n', null);

    expect($this->lib->reserveNext($sa))->toBeNull()->and($this->lib->guShortage)->toBe(['kid']);

    $kid = guVideo('k', 'kid');
    expect($this->lib->reserveNext($sa)?->id)->toBe($kid->id)->and($this->lib->guShortage)->toBeNull();
});

it('reserveNext: kênh nhiều gu ưu tiên gu đăng ít nhất trong 7 ngày', function (): void {
    guFake(guHub());
    $sa = guChannel(['gu_codes' => ['kid', 'khoi-dau']]);
    guVideo('p1', 'kid', ['status' => 'posted', 'social_account_id' => $sa->id, 'posted_at' => now()->subDay()]);
    guVideo('p2', 'kid', ['status' => 'posted', 'social_account_id' => $sa->id, 'posted_at' => now()->subDays(2)]);
    guVideo('p3', null, ['status' => 'posted', 'social_account_id' => $sa->id, 'posted_at' => now()->subDays(3)]);
    // Bài cũ hơn 7 ngày không tính.
    guVideo('p4', 'khoi-dau', ['status' => 'posted', 'social_account_id' => $sa->id, 'posted_at' => now()->subDays(10)]);
    $kid = guVideo('k', 'kid');
    $std = guVideo('d', 'khoi-dau');

    expect($this->lib->reserveNext($sa)?->id)->toBe($std->id)
        ->and($this->lib->reserveNext($sa)?->id)->toBe($kid->id);
});

it('reserveNext: gu ít đăng nhất hết hàng thì dùng gu còn lại trong bộ gu của kênh', function (): void {
    guFake(guHub());
    $sa = guChannel(['gu_codes' => ['kid', 'khoi-dau']]);
    guVideo('p1', 'kid', ['status' => 'posted', 'social_account_id' => $sa->id, 'posted_at' => now()->subDay()]);
    $kid = guVideo('k', 'kid');

    expect($this->lib->reserveNext($sa)?->id)->toBe($kid->id);
});

it('nhu cầu: chia daily_cap theo |sản phẩm| x |gu|, cộng qua kênh, tồn tính new + reserved, moi_chon chỉ gu mới chọn mà tồn 0', function (): void {
    guFake(guHub());
    // Kênh A: mọi sản phẩm (tc01, tc02), gu mặc định, cap 8 => mỗi cặp 4.
    $a = guChannel(['daily_cap' => 8]);
    guLink($a, 'tc01');
    guLink($a, 'tc02');
    // Kênh B: chỉ tc01, gu kid + khoi-dau, cap 6 => mỗi cặp 3; vừa đổi gu.
    $b = guChannel(['daily_cap' => 6, 'product_codes' => ['tc01'], 'gu_codes' => ['kid', 'khoi-dau'], 'gu_changed_at' => now()->subHour()]);
    guLink($b, 'tc01');
    // Kênh C: tắt, không tính. Kênh D: đổi gu cách đây 3 ngày, không phải mới chọn.
    $c = guChannel(['enabled' => false, 'daily_cap' => 50]);
    guLink($c, 'tc01');
    $d = guChannel(['daily_cap' => 2, 'product_codes' => ['tc02'], 'gu_codes' => ['kid'], 'gu_changed_at' => now()->subDays(3)]);
    guLink($d, 'tc02');

    guVideo('1', null);
    guVideo('2', 'khoi-dau', ['status' => 'reserved', 'social_account_id' => $a->id]);
    guVideo('3', 'khoi-dau', ['status' => 'posted']);
    guVideo('4', 'kid', ['product_code' => 'tc02']);

    $r = app(GuDemand::class)->compute();

    expect($r['nhu_cau'])->toBe([
        'tc01' => ['khoi-dau' => 7.0, 'kid' => 3.0],
        'tc02' => ['khoi-dau' => 4.0, 'kid' => 2.0],
    ])
        ->and($r['ton'])->toBe(['tc01' => ['khoi-dau' => 2], 'tc02' => ['kid' => 1]])
        ->and($r['moi_chon'])->toBe([['ma' => 'tc01', 'gu' => 'kid']]);
});

it('gửi nhu cầu sang hub; hub tắt thì không ném lỗi', function (): void {
    guFake(guHub() + ['hub.test/trypost/nhu-cau' => Http::response(['ok' => true])]);
    $a = guChannel(['daily_cap' => 4]);
    guLink($a, 'tc01');
    app(GuDemand::class)->send();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/trypost/nhu-cau') && $r['nhu_cau'] === ['tc01' => ['khoi-dau' => 4.0]]
        && $r['ton'] === [] && $r['moi_chon'] === [] && isset($r['luc']) && $r->hasHeader('X-Key', 'k'));

    guFake(fn () => throw new ConnectionException('down'));
    app(GuDemand::class)->send();
    expect(true)->toBeTrue();
});

it('đổi gu kênh: ghi gu_changed_at, giữ nguyên video đã giữ chỗ; lưu cùng gu thì không đổi mốc', function (): void {
    guFake(guHub());
    $account = Account::factory()->create();
    $owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $owner->id]);
    $workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $owner->id]);
    $owner->update(['current_workspace_id' => $workspace->id]);
    $sa = SocialAccount::factory()->tiktok()->create(['workspace_id' => $workspace->id]);
    AutoAccount::create(['social_account_id' => $sa->id, 'enabled' => true]);
    $held = guVideo('h', 'khoi-dau', ['status' => 'reserved', 'social_account_id' => $sa->id]);

    $this->actingAs($owner)->patch("/auto/accounts/{$sa->id}", ['gu_codes' => ['kid']])->assertSessionHas('flash.success');
    $auto = AutoAccount::find($sa->id);
    $stamp = $auto->gu_changed_at;
    expect($auto->gu_codes)->toBe(['kid'])->and($stamp)->not->toBeNull()
        ->and($held->fresh()->status)->toBe('reserved')->and($held->fresh()->social_account_id)->toBe($sa->id);

    $this->travel(5)->minutes();
    $this->actingAs($owner)->patch("/auto/accounts/{$sa->id}", ['gu_codes' => ['kid']]);
    expect(AutoAccount::find($sa->id)->gu_changed_at->equalTo($stamp))->toBeTrue();

    $this->actingAs($owner)->patch("/auto/accounts/{$sa->id}", ['gu_codes' => []]);
    expect(AutoAccount::find($sa->id)->gu_codes)->toBeNull();

    $this->actingAs($owner)->get('/auto')->assertInertia(fn ($p) => $p
        ->where('accounts.0.gu_default', 'khoi-dau')->where('accounts.0.gu_options.1.id', 'kid')->has('stock.by_gu'));
});

it('PlanPreview: kênh chỉ ghép video đúng gu (gu null = mặc định), không mượn gu khác, báo thiếu gu', function (): void {
    guFake(guHub());
    $std = guChannel(['daily_cap' => 2, 'window_start' => 0, 'window_end' => 24]);
    $kid = guChannel(['daily_cap' => 3, 'window_start' => 0, 'window_end' => 24, 'gu_codes' => ['kid']]);
    guLink($std, 'tc01');
    guLink($kid, 'tc01');
    $old = guVideo('o', null);
    $k1 = guVideo('k1', 'kid');
    guVideo('d', 'khoi-dau', ['batch_date' => '2026-12-02']);
    guVideo('e', 'khoi-dau', ['batch_date' => '2026-12-03']);

    $preview = app(PlanPreview::class);
    $ids = fn (array $r) => collect($r['slots'])->pluck('video.id')->all();
    $taken = [];
    $s = $preview->forAccount(AutoAccount::find($std->id), CarbonImmutable::now(), 1, $taken);
    $k = $preview->forAccount(AutoAccount::find($kid->id), CarbonImmutable::now(), 1, $taken);

    expect(array_filter($ids($s)))->toContain($old->id)->not->toContain($k1->id)
        ->and(count(array_filter($ids($s))))->toBe(2)
        ->and(array_filter($ids($k)))->toBe([$k1->id])
        ->and($k)->toHaveKey('gu_shortage')->and($k['gu_shortage'])->toBe(['kid'])
        ->and(collect($k['slots'])->whereNull('video')->first()['reason'])->toBe('thiếu video gu kid')
        ->and($s)->not->toHaveKey('gu_shortage')
        ->and(AutoVideo::where('status', 'new')->count())->toBe(4);
});

it('PlanPreview: video "chờ giỏ" chỉ tính trong gu của kênh', function (): void {
    guFake(guHub());
    $kid = guChannel(['gu_codes' => ['kid'], 'window_start' => 0, 'window_end' => 24]);
    guLink($kid, 'tc01');
    guVideo('a', 'kid', ['product_code' => 'tc02']);
    guVideo('b', 'khoi-dau', ['product_code' => 'tc02']);

    $r = app(PlanPreview::class)->forAccount(AutoAccount::find($kid->id), CarbonImmutable::now(), 1);

    expect(collect($r['blocked'])->sum('count'))->toBeLessThanOrEqual(1);
});

it('kho theo gu: đếm new đủ điều kiện (gu null = mặc định)', function (): void {
    guFake(guHub());
    guVideo('1', null);
    guVideo('2', 'khoi-dau');
    guVideo('3', 'kid');
    guVideo('4', 'kid', ['status' => 'reserved']);
    guVideo('5', 'kid', ['caption' => null]);

    expect(app(GuDemand::class)->newByGu('khoi-dau'))->toBe(['khoi-dau' => 2, 'kid' => 1]);
});

it('trang Tự động đăng: new theo gu, đếm video gu đã xoá, báo kênh thiếu gu', function (): void {
    guFake(guHub());
    $account = Account::factory()->create();
    $owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $owner->id]);
    $workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $owner->id]);
    $owner->update(['current_workspace_id' => $workspace->id]);
    $sa = SocialAccount::factory()->tiktok()->create(['workspace_id' => $workspace->id]);
    AutoAccount::create(['social_account_id' => $sa->id, 'enabled' => true, 'daily_cap' => 4, 'gu_codes' => ['kid']]);
    guLink($sa, 'tc01');
    guVideo('d', 'khoi-dau');
    guVideo('x', 'da-xoa');
    guVideo('y', 'da-xoa');

    $this->actingAs($owner)->get('/auto')->assertInertia(fn ($p) => $p
        ->where('stock.gu_orphans', 2)
        ->where('stock.by_gu', fn ($g) => collect($g)->firstWhere('gu', 'khoi-dau')['new'] === 1)
        ->where("lich.channels.{$sa->id}.gu_shortage", ['Kid']));
});
