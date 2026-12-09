<?php

declare(strict_types=1);

use App\Enums\SocialAccount\Status as AccountStatus;
use App\Fork\AutoPost\Media\ProductImages;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\AutoPost\Scheduling\Readiness;
use App\Fork\AutoPost\Shop\HubCartAttach;
use App\Fork\AutoPost\VideoLibrary;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Models\Account;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\File;

const PPC_SHOP = '1729384756001234567';

beforeEach(function (): void {
    $this->hub = str_replace('\\', '/', sys_get_temp_dir()).'/hub-ppc-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->hub.'/san-pham/nano-dong');
    File::ensureDirectoryExists($this->hub.'/ra');
    file_put_contents($this->hub.'/san-pham/nano-dong/san-pham.json', json_encode(['ma' => 'nano-dong', 'ten_goi' => 'Nano Đồng', 'ten_ngan' => 'Nano Đồng']));
    config(['fork.auto.hub_path' => $this->hub, 'trypost.self_hosted' => true, 'fork.auto.hub_api.key' => null, 'fork.auto.settle_seconds' => 0]);

    $account = Account::factory()->create();
    $owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $owner->id]);
    $owner->update(['current_workspace_id' => $this->workspace->id]);

    $this->channel = function (?array $codes = null): SocialAccount {
        $sa = SocialAccount::factory()->tiktok()->create(['workspace_id' => $this->workspace->id, 'status' => AccountStatus::Connected, 'timezone' => 'Asia/Ho_Chi_Minh']);
        AutoAccount::create(['social_account_id' => $sa->id, 'enabled' => true, 'daily_cap' => 8, 'window_start' => 0, 'window_end' => 24, 'product_codes' => $codes]);
        ChromeAccount::create(['social_account_id' => $sa->id, 'enabled' => true, 'tiktok_user_id' => (string) random_int(1000, 999999)]);

        return $sa;
    };

    $this->cart = function (SocialAccount $sa, string $cover = 'https://p16.tiktokcdn.com/obj/a~tplv-x-origin-image.image'): ShopProduct {
        $p = ShopProduct::create(['social_account_id' => $sa->id, 'product_id' => PPC_SHOP, 'source' => 'my_shop', 'title' => 'Nano '.$sa->id, 'stock_num' => 5, 'cover_url' => $cover, 'synced_at' => now()]);
        ProductLink::create(['social_account_id' => $sa->id, 'auto_product_id' => 'nano-dong', 'shop_product_id' => PPC_SHOP, 'display_name' => 'Nano']);

        return $p;
    };

    $this->video = fn (): AutoVideo => AutoVideo::create([
        'hash' => hash('sha256', random_bytes(8)), 'path' => $this->hub.'/x.mp4', 'batch_date' => '2026-11-10', 'file_name' => 'x.mp4',
        'product_code' => 'nano-dong', 'quy_cach' => null, 'source' => 'hub', 'status' => 'new', 'caption' => 'Caption', 'hashtags' => ['#a'],
    ]);
});

afterEach(fn () => File::deleteDirectory($this->hub));

it('chỉ báo chưa có giỏ khi không kênh nào đăng sản phẩm này có giỏ', function (): void {
    app(VideoLibrary::class)->syncProducts();
    $withCart = ($this->channel)();
    ($this->channel)();   // kênh thứ hai không bán sản phẩm này (không có giỏ)
    ($this->cart)($withCart);

    expect(app(Readiness::class)->assess(collect([$v = ($this->video)()]))[$v->id]['code'])->toBe(Readiness::READY);
});

it('kênh có giỏ nhưng không được tích sản phẩm thì vẫn là chưa có giỏ cho kênh được đăng', function (): void {
    app(VideoLibrary::class)->syncProducts();
    $noCart = ($this->channel)(['nano-dong']);
    $other = ($this->channel)(['khac']);
    ($this->cart)($other);

    $v = ($this->video)();
    $r = app(Readiness::class)->assess(collect([$v]))[$v->id];

    expect($noCart->id)->not->toBe($other->id)
        ->and($r['code'])->toBe(Readiness::NO_CART)
        ->and($r['product_code'])->toBe('nano-dong');
});

it('tóm tắt có đường dẫn lọc Kho theo ly_do và sản phẩm', function (): void {
    app(VideoLibrary::class)->syncProducts();
    ($this->channel)();
    $v = ($this->video)();
    $readiness = app(Readiness::class);
    $out = $readiness->summarize($readiness->assess(collect([$v])), collect([$v]));

    expect($out)->toHaveCount(1)
        ->and($out[0]['code'])->toBe(Readiness::NO_CART)
        ->and($out[0]['product_code'])->toBe('nano-dong')
        ->and($out[0]['filter_href'])->toContain('tab=cho')->toContain('ly_do=no_cart')->toContain('product=nano-dong');
});

it('không lặp lý do thiếu caption và nói rõ sản phẩm bị tắt trong app', function (): void {
    app(VideoLibrary::class)->syncProducts();
    ($this->channel)();
    $v = ($this->video)();
    $v->update(['caption' => null, 'skip_reason' => 'thiếu caption từ hub']);

    expect(app(Readiness::class)->assess(collect([$v]))[$v->id]['reason'])->toBe('Thiếu caption từ hub');

    AutoProduct::query()->find('nano-dong')->update(['enabled' => false, 'disabled_reason' => AutoProduct::OFF_USER]);
    $r = app(Readiness::class)->assess(collect([$v->refresh()]))[$v->id];

    expect($r['code'])->toBe(Readiness::PRODUCT_OFF)
        ->and($r['reason'])->toContain('đang bị tắt trong app')->toContain('anh đã tắt')
        ->and($r['product_code'])->toBe('nano-dong');
});

it('đồng bộ tắt sản phẩm mất thư mục rồi tự bật lại khi thư mục quay về, nhưng không đụng sản phẩm anh tắt', function (): void {
    File::ensureDirectoryExists($this->hub.'/san-pham/kali-bo');
    file_put_contents($this->hub.'/san-pham/kali-bo/san-pham.json', json_encode(['ma' => 'kali-bo', 'ten_goi' => 'Kali', 'ten_ngan' => 'Kali']));
    $lib = app(VideoLibrary::class);
    $lib->syncProducts();

    File::deleteDirectory($this->hub.'/san-pham/kali-bo');
    $lib->syncProducts();
    $kali = AutoProduct::query()->find('kali-bo');
    expect($kali->enabled)->toBeFalse()->and($kali->disabled_reason)->toBe(AutoProduct::OFF_MISSING_FOLDER);


    File::ensureDirectoryExists($this->hub.'/san-pham/kali-bo');
    file_put_contents($this->hub.'/san-pham/kali-bo/san-pham.json', json_encode(['ma' => 'kali-bo', 'ten_goi' => 'Kali', 'ten_ngan' => 'Kali']));
    AutoProduct::query()->find('nano-dong')->update(['enabled' => false, 'disabled_reason' => AutoProduct::OFF_USER]);
    $lib->syncProducts();

    expect(AutoProduct::query()->find('kali-bo')->enabled)->toBeTrue()
        ->and(AutoProduct::query()->find('kali-bo')->disabled_reason)->toBeNull()
        ->and(AutoProduct::query()->find('nano-dong')->enabled)->toBeFalse();
});

it('sản phẩm mất thư mục vẫn bị tắt ngay khi còn video chờ (video ở lại Kho)', function (): void {
    File::ensureDirectoryExists($this->hub.'/san-pham/kali-bo');
    file_put_contents($this->hub.'/san-pham/kali-bo/san-pham.json', json_encode(['ma' => 'kali-bo', 'ten_goi' => 'Kali', 'ten_ngan' => 'Kali']));
    $lib = app(VideoLibrary::class);
    $lib->syncProducts();
    AutoVideo::create([
        'hash' => hash('sha256', 'k'), 'path' => $this->hub.'/k.mp4', 'batch_date' => '2026-11-10', 'file_name' => 'k.mp4',
        'product_code' => 'kali-bo', 'source' => 'hub', 'status' => 'new', 'caption' => 'c', 'hashtags' => [],
    ]);

    File::deleteDirectory($this->hub.'/san-pham/kali-bo');
    $lib->syncProducts();

    expect(AutoProduct::query()->find('kali-bo')->enabled)->toBeFalse()
        ->and(AutoProduct::query()->find('kali-bo')->disabled_reason)->toBe(AutoProduct::OFF_MISSING_FOLDER);
});

it('ảnh giỏ chỉ lấy theo đúng kênh, không mượn kênh khác', function (): void {
    $a = ($this->channel)();
    $b = ($this->channel)();
    $shopA = ($this->cart)($a);

    $lookup = ProductImages::lookup();

    expect($lookup->forSlot($a->id, 'nano-dong', null))->toBe(ProductImages::url($shopA))
        ->and($lookup->forSlot($b->id, 'nano-dong', null))->toBeNull()
        // Ảnh chung (chưa biết kênh): Xưởng chưa chọn listing thì dùng giỏ gắn sớm nhất.
        ->and($lookup->forSlot(null, 'nano-dong', null))->toBe(ProductImages::url($shopA))
        ->and($lookup->byCode())->toBe(['nano-dong' => ProductImages::url($shopA)])
        ->and($lookup->byCodeFor($a->id))->toHaveKey('nano-dong');

    // Sản phẩm đã chọn listing Shop ở Xưởng: chip / video chưa có kênh dùng đúng ảnh listing đó; kênh chưa có giỏ vẫn trống.
    AutoProduct::updateOrCreate(['code' => 'nano-dong'], ['name' => 'Nano Đồng', 'short_name' => 'Nano Đồng', 'enabled' => true, 'facts' => ['shop_product_id' => (string) $shopA->product_id]]);
    $lookup = ProductImages::lookup();

    expect($lookup->forCode('nano-dong'))->toBe(ProductImages::url($shopA))
        ->and($lookup->forSlot(null, 'nano-dong', null))->toBe(ProductImages::url($shopA))
        ->and($lookup->forSlot($b->id, 'nano-dong', null))->toBeNull();
});

it('tự gắn giỏ đánh dấu Máy tự gắn và tắt được bằng cài đặt', function (): void {
    $sa = ($this->channel)();
    ShopProduct::create(['social_account_id' => $sa->id, 'product_id' => PPC_SHOP, 'source' => 'my_shop', 'title' => 'Nano Đồng 500ml', 'stock_num' => 5, 'synced_at' => now()]);
    AutoProduct::create(['code' => 'nano-dong', 'name' => 'Nano', 'short_name' => 'Nano', 'enabled' => true, 'facts' => ['ma' => 'nano-dong', 'shop_product_id' => PPC_SHOP, 'ten_gio' => 'NANO']]);

    HubCartAttach::setEnabled(false);
    expect(app(HubCartAttach::class)->run())->toBe(0)->and(ProductLink::query()->count())->toBe(0);

    HubCartAttach::setEnabled(true);
    expect(app(HubCartAttach::class)->run())->toBe(1)->and(ProductLink::query()->sole()->auto_attached)->toBeTrue();
});
