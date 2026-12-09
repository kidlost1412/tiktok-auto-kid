<?php

declare(strict_types=1);

use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\AutoPost\Shop\HubCartAttach;
use App\Fork\AutoPost\Shop\ShopSync;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Models\Account;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

const GC_A = '1729384756000000011';
const GC_B = '1729384756000000022';
const GC_C = '1729384756000000033';

beforeEach(function (): void {
    config()->set('trypost.self_hosted', true);

    $this->account = Account::factory()->create();
    $this->owner = User::factory()->create(['account_id' => $this->account->id]);
    $this->account->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create(['account_id' => $this->account->id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->sa = SocialAccount::factory()->tiktok()->create(['workspace_id' => $this->workspace->id, 'username' => 'kenh_a']);
    ChromeAccount::query()->create(['social_account_id' => $this->sa->id, 'enabled' => true, 'tiktok_user_id' => '777']);

    $this->hub = fn (string $code, array $o = []): AutoProduct => AutoProduct::query()->create(array_merge([
        'code' => $code, 'name' => $code, 'short_name' => $code, 'facts' => ['ma' => $code], 'enabled' => true,
    ], $o));
    $this->shop = fn (string $id, string $title = 'Sản phẩm'): ShopProduct => ShopProduct::query()->create([
        'social_account_id' => $this->sa->id, 'product_id' => $id, 'source' => 'my_shop', 'title' => $title,
        'price' => '99.000đ', 'stock_num' => 7, 'synced_at' => now(),
    ]);
    $this->link = fn (string $code, string $id): ProductLink => ProductLink::query()->create([
        'social_account_id' => $this->sa->id, 'auto_product_id' => $code, 'quy_cach' => null, 'shop_product_id' => $id, 'display_name' => strtoupper($code),
    ]);
    $this->clear = fn (array $codes, bool $wipe = false) => $this->actingAs($this->owner)->post("/auto/accounts/{$this->sa->id}/links/bo", [
        'items' => array_map(fn (string $c): array => ['code' => $c, 'quy_cach' => null], $codes),
        'wipe_shop' => $wipe,
    ]);
});

test('bulk clear drops only the links: hub profile and waiting videos stay and do not block it', function (): void {
    ($this->hub)('nano-dong');
    ($this->hub)('kali-bo');
    ($this->shop)(GC_A);
    ($this->shop)(GC_B);
    ($this->link)('nano-dong', GC_A);
    ($this->link)('kali-bo', GC_B);
    AutoVideo::query()->create(['hash' => 'h1', 'path' => '/x.mp4', 'batch_date' => '2026-01-05', 'file_name' => 'x.mp4', 'product_code' => 'nano-dong', 'status' => 'new']);
    AutoVideo::query()->create(['hash' => 'h2', 'path' => '/y.mp4', 'batch_date' => '2026-01-05', 'file_name' => 'y.mp4', 'product_code' => 'nano-dong', 'status' => 'scheduled']);

    ($this->clear)(['nano-dong'])->assertRedirect()->assertSessionHas('flash.success', fn (string $m): bool => str_contains($m, 'Đã bỏ giỏ 1 dòng'));

    expect(ProductLink::query()->pluck('auto_product_id')->all())->toBe(['kali-bo'])
        ->and(AutoProduct::query()->find('nano-dong')->enabled)->toBeTrue()
        ->and(AutoVideo::query()->where('product_code', 'nano-dong')->count())->toBe(2)
        ->and(ShopProduct::query()->count())->toBe(2)
        ->and(AutoAccount::query()->find($this->sa->id)?->products_sync_request)->toBeNull();
});

test('a link removed by hand is not re-created from the stale shop list', function (): void {
    ($this->hub)('nano-dong', ['facts' => ['ma' => 'nano-dong', 'shop_product_id' => GC_A]]);
    ($this->shop)(GC_A);

    expect(app(HubCartAttach::class)->run())->toBe(1);

    ($this->clear)(['nano-dong'])->assertRedirect();

    expect(ProductLink::query()->count())->toBe(0)
        ->and(app(HubCartAttach::class)->run())->toBe(0)
        ->and(ProductLink::query()->count())->toBe(0);
});

test('wipe option deletes unlinked shop products, asks for a refetch and the fresh list re-attaches the hub choice', function (): void {
    ($this->hub)('nano-dong', ['facts' => ['ma' => 'nano-dong', 'shop_product_id' => GC_A]]);
    ($this->hub)('kali-bo');
    ($this->shop)(GC_A);
    ($this->shop)(GC_B);
    ($this->shop)(GC_C);
    app(HubCartAttach::class)->run();
    ($this->link)('kali-bo', GC_C);

    ($this->clear)(['nano-dong'], true)->assertRedirect()->assertSessionHas('flash.error');   // Chrome chưa chạy: kèm lý do nhưng vẫn gửi yêu cầu

    // GC_C còn được dòng kali-bo dùng nên giữ; GC_A, GC_B không ai dùng nên xoá.
    expect(ShopProduct::query()->pluck('product_id')->all())->toBe([GC_C])
        ->and(app(ShopSync::class)->pendingRequest($this->sa->id))->not->toBeNull()
        ->and(ProductLink::query()->where('auto_product_id', 'nano-dong')->exists())->toBeFalse()
        ->and(app(HubCartAttach::class)->run())->toBe(0);   // chưa có danh sách mới thì không gắn lại

    $p = fn (string $id): array => ['product_id' => $id, 'title' => 'x', 'price' => null, 'cover_url' => null, 'stock_num' => 5, 'stock_status' => null];
    app(ShopSync::class)->ingestProducts($this->sa->id, (string) app(ShopSync::class)->pendingRequest($this->sa->id), 'my_shop', [$p(GC_A), $p(GC_C)], true);

    expect(ProductLink::slot($this->sa->id, 'nano-dong', null)->value('shop_product_id'))->toBe(GC_A);
});

test('clear-many validates input and the channel owner', function (): void {
    $this->actingAs($this->owner)->post("/auto/accounts/{$this->sa->id}/links/bo", ['items' => []])->assertSessionHasErrors('items');

    $member = User::factory()->create(['account_id' => $this->account->id]);
    $this->actingAs($member)->post("/auto/accounts/{$this->sa->id}/links/bo", ['items' => [['code' => 'x', 'quy_cach' => null]]])->assertForbidden();
});

test('disabled hub products keep their row only while they still hold a cart (for the separate group)', function (): void {
    ($this->hub)('con-song');
    ($this->hub)('cu-tat', ['enabled' => false, 'disabled_reason' => AutoProduct::OFF_MISSING_FOLDER]);
    ($this->hub)('cu-sach', ['enabled' => false, 'disabled_reason' => AutoProduct::OFF_MISSING_FOLDER]);
    ($this->shop)(GC_A);
    ($this->link)('cu-tat', GC_A);

    $this->actingAs($this->owner)->get('/auto/gio-hang')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('rows', function ($rows): bool {
            $by = collect($rows)->keyBy('code');

            return $by->keys()->sort()->values()->all() === ['con-song', 'cu-tat']
                && $by['con-song']['enabled'] === true
                && $by['cu-tat']['enabled'] === false
                && $by['cu-tat']['link'] !== null;
        }));

    // "Bỏ giỏ tất cả" của nhóm này dùng đúng endpoint hàng loạt: xong thì dòng biến mất khỏi trang.
    ($this->clear)(['cu-tat'])->assertRedirect();

    $this->actingAs($this->owner)->get('/auto/gio-hang')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('rows', fn ($rows): bool => collect($rows)->pluck('code')->all() === ['con-song']));
});

test('two live listings with the same title are flagged so the picker can tell them apart', function (): void {
    ($this->hub)('nano-dong');
    ($this->shop)(GC_A, 'Nano Đồng 500ml');
    ($this->shop)(GC_B, 'nano đồng  500ml');
    ($this->shop)(GC_C, 'Kali Bo');

    $this->actingAs($this->owner)->get('/auto/gio-hang')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('products', fn ($products): bool => collect($products)->map(fn (array $p): string => $p['product_id'].':'.$p['same_title'])->sort()->values()->all() === [GC_A.':2', GC_B.':2', GC_C.':0']));
});

test('attach log table stays untouched for rows that were not cleared', function (): void {
    ($this->hub)('nano-dong', ['facts' => ['ma' => 'nano-dong', 'shop_product_id' => GC_A]]);
    ($this->hub)('kali-bo', ['facts' => ['ma' => 'kali-bo', 'shop_product_id' => GC_B]]);
    ($this->shop)(GC_A);
    ($this->shop)(GC_B);
    app(HubCartAttach::class)->run();

    ($this->clear)(['nano-dong'], true);

    expect(DB::table(HubCartAttach::TABLE)->where('auto_product_id', 'kali-bo')->exists())->toBeTrue()
        ->and(DB::table(HubCartAttach::TABLE)->where('auto_product_id', 'nano-dong')->exists())->toBeFalse();
});
