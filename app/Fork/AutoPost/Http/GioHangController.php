<?php

declare(strict_types=1);

namespace App\Fork\AutoPost\Http;

use App\Fork\AutoPost\Hub\HubProducts;
use App\Fork\AutoPost\Media\ProductImages;
use App\Fork\AutoPost\Models\AutoAccount;
use App\Fork\AutoPost\Models\AutoProduct;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Models\ProductLink;
use App\Fork\AutoPost\Models\ShopProduct;
use App\Fork\AutoPost\Rieng\RiengProductGone;
use App\Fork\AutoPost\Persona\Hashtags;
use App\Fork\AutoPost\Shop\CartRefresh;
use App\Fork\AutoPost\Shop\CartRules;
use App\Fork\AutoPost\Shop\HubCartAttach;
use App\Fork\AutoPost\Shop\ProductMerge;
use App\Fork\AutoPost\Shop\ProductNaming;
use App\Fork\AutoPost\Shop\ShopSync;
use App\Fork\AutoPost\VideoLibrary;
use App\Fork\Chrome\Models\ChromeAccount;
use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Trang "Giỏ hàng" (/auto/gio-hang): chủ app chọn, cho từng kênh, sản phẩm TikTok Shop đúng với từng
 * sản phẩm của hub và từng quy cách (vd "Đạm cá – Chai 1L"). Không bao giờ tự chọn, không bao giờ ghép theo tên.
 */
final class GioHangController extends Controller
{
    use ScopesToOwner;

    public function index(Request $request): Response
    {
        $accountId = $this->authorizeOwner($request);
        $enabled = ChromeAccount::query()->where('enabled', true)->pluck('social_account_id')->all();
        $channels = $this->tiktokAccounts($accountId)->filter(fn (SocialAccount $a): bool => in_array($a->id, $enabled, true))->values();

        $selected = $channels->first(fn (SocialAccount $a): bool => $a->id === (string) $request->query('kenh')) ?? $channels->first();

        // Dữ liệu của kênh đang chọn (sync, products, rows, sample_hidden) tính chung một lần, và chỉ khi có prop nào cần
        // (partial reload của bàn Chủ quầy / các prop không được xin thì không chạy).
        $channelData = null;
        $channel = function () use (&$channelData, $selected): array {
            return $channelData ??= $selected !== null ? $this->channelData($selected) : [];
        };

        return Inertia::render('fork/GioHang', [
            'channels' => $channels->map(fn (SocialAccount $a): array => [
                'id' => $a->id,
                'username' => $a->username,
                'display_name' => $a->display_name,
                'avatar_url' => $a->avatar_url,
            ])->all(),
            'selected' => $selected?->id,
            'sync' => fn (): mixed => $channel()['sync'] ?? null,
            'products' => fn (): array => $channel()['products'] ?? [],
            'rows' => fn (): array => $channel()['rows'] ?? [],
            // Sản phẩm đang bật: các đích có thể chọn khi "Gộp vào sản phẩm…".
            'merge_targets' => fn (): array => AutoProduct::query()->where('enabled', true)->whereNotIn('code', ['video-vuon', HubProducts::SAMPLE_CODE])
                ->orderBy('short_name')->get()->map(fn (AutoProduct $p): array => ['code' => (string) $p->code, 'name' => (string) $p->short_name])->all(),
            'sample_hidden' => fn (): bool => $channel()['sample_hidden'] ?? false,
            'auto_attach' => HubCartAttach::enabled(),
            'name_short_max' => ProductNaming::SHORT_MAX,
            'name_max' => CartRules::NAME_MAX,
            // Cá nhân hoá theo mã sản phẩm hub: ảnh bìa của KÊNH đang chọn (mỗi kênh một bộ), hashtag riêng của sản phẩm; và hashtag mặc định chung.
            'personalise' => fn (): array => AutoProduct::query()->get()->mapWithKeys(fn (AutoProduct $p): array => [$p->code => PersonaliseController::stateFor($p, $selected?->id)])->all(),
            'personalise_default' => fn (): array => Hashtags::defaults(),
            'sync_ttl_minutes' => intdiv(ShopSync::REQUEST_TTL, 60),
        ]);
    }

    /** Bật/tắt việc máy tự gắn giỏ theo sản phẩm Shop đã chọn trong hub (liên kết đã có không bị đụng tới). */
    public function setAutoAttach(Request $request): RedirectResponse
    {
        $this->authorizeOwner($request);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        HubCartAttach::setEnabled((bool) $data['enabled']);

        return back()->with('flash.success', $data['enabled'] ? 'Đã bật tự gắn giỏ theo lựa chọn trong hub.' : 'Đã tắt tự gắn giỏ. Giỏ đã gắn rồi vẫn giữ nguyên.');
    }

    /** Bấm "Lấy sản phẩm từ shop": mỗi lần bấm cấp một yêu cầu MỚI; tiện ích Chrome của kênh sẽ thấy ở lần hỏi kế tiếp. */
    public function requestSync(Request $request, string $socialAccount): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);

        if (! ChromeAccount::query()->where('social_account_id', $account->id)->where('enabled', true)->exists()) {
            return back()->with('flash.error', 'Kênh chưa bật đăng qua Chrome nên không lấy được sản phẩm từ shop.');
        }

        $sync = app(ShopSync::class);
        $sync->requestSync($account->id);

        // Chrome của kênh chưa sẵn sàng: nói ngay lý do (yêu cầu vẫn chờ, Chrome mở lên là tự lấy).
        if (($problem = $sync->chromeProblem((string) $account->id)) !== null) {
            return back()->with('flash.error', 'Đã gửi yêu cầu, nhưng chưa lấy được ngay: '.$problem);
        }

        return back()->with('flash.success', 'Đã gửi yêu cầu. Tiện ích Chrome sẽ lấy sản phẩm từ shop @'.$account->username.' trong ít phút.');
    }

    /** Chủ app chọn sản phẩm shop cho (sản phẩm hub, quy cách) trên một kênh. Lưu lại thì liên kết hết bị tạm dừng. */
    public function saveLink(Request $request, string $socialAccount, string $code): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);
        $product = AutoProduct::query()->findOrFail($code);

        $data = $request->validate([
            'shop_product_id' => ['required', 'string', 'regex:'.ShopSync::ID_PATTERN],
            'display_name' => ['required', 'string', 'min:1', 'max:'.CartRules::NAME_MAX],
            'quy_cach' => ['nullable', 'string', 'max:100'],
        ]);

        $quyCach = filled($data['quy_cach'] ?? null) ? (string) $data['quy_cach'] : null;
        $moved = 0;
        $error = $this->persistLink($account, $product, $quyCach, $data['shop_product_id'], $data['display_name'], $moved);

        if ($error !== null) {
            return back()->with('flash.error', $error);
        }

        $note = $moved > 0 ? ' '.$moved.' bài đã xếp lịch cũng được đổi sang giỏ mới.' : '';

        return back()->with('flash.success', 'Đã chọn sản phẩm giỏ hàng cho '.CartRules::label($product, $product->code, $quyCach).' trên @'.$account->username.'.'.$note);
    }

    /**
     * "Lưu tất cả": lưu nhiều dòng giỏ của một kênh trong một giao dịch, cùng luật với lưu từng dòng.
     * Một dòng sai thì không lưu dòng nào (tránh lưu dở).
     */
    public function saveLinks(Request $request, string $socialAccount): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9-]+$/'],
            'items.*.quy_cach' => ['nullable', 'string', 'max:100'],
            'items.*.shop_product_id' => ['required', 'string', 'regex:'.ShopSync::ID_PATTERN],
            'items.*.display_name' => ['required', 'string', 'min:1', 'max:'.CartRules::NAME_MAX],
        ]);

        $moved = 0;
        $saved = 0;

        try {
            DB::transaction(function () use ($data, $account, &$moved, &$saved): void {
                foreach ($data['items'] as $item) {
                    $product = AutoProduct::query()->find($item['code']);

                    if ($product === null) {
                        throw new RuntimeException('Sản phẩm "'.$item['code'].'" không còn trong app.');
                    }

                    $quyCach = filled($item['quy_cach'] ?? null) ? (string) $item['quy_cach'] : null;
                    $error = $this->persistLink($account, $product, $quyCach, $item['shop_product_id'], $item['display_name'], $moved);

                    if ($error !== null) {
                        throw new RuntimeException(CartRules::label($product, $product->code, $quyCach).': '.$error);
                    }

                    $saved++;
                }
            });
        } catch (RuntimeException $e) {
            return back()->with('flash.error', 'Chưa lưu dòng nào. '.$e->getMessage());
        }

        $note = $moved > 0 ? ' '.$moved.' bài đã xếp lịch cũng được đổi sang giỏ mới.' : '';

        return back()->with('flash.success', 'Đã lưu '.$saved.' giỏ hàng.'.$note);
    }

    /**
     * "Sao chép giỏ sang kênh khác": chép các dòng đã có giỏ của kênh nguồn sang kênh đích. Khớp dòng theo (mã sản phẩm hub, quy cách);
     * kênh đích phải có đúng sản phẩm shop đó (cùng mã sản phẩm TikTok) trong danh sách đã lấy của chính nó, không thì bỏ qua dòng.
     * Dòng đã có giỏ ở kênh đích được giữ nguyên, trừ khi chọn ghi đè.
     */
    public function copyLinks(Request $request, string $socialAccount): RedirectResponse
    {
        $accountId = $this->authorizeOwner($request);
        $from = $this->findAccount($accountId, $socialAccount);

        $data = $request->validate([
            'to' => ['required', 'array', 'min:1', 'max:20'],
            'to.*' => ['required', 'string'],
            'overwrite' => ['nullable', 'boolean'],
        ]);

        $overwrite = (bool) ($data['overwrite'] ?? false);
        $targets = [];

        foreach (array_values(array_unique($data['to'])) as $id) {
            // Cùng kiểm tra chủ sở hữu như mọi thao tác khác: kênh không thuộc chủ app là 404, không bỏ qua im lặng.
            $target = $this->findAccount($accountId, $id);

            if ($target->id === $from->id) {
                return back()->with('flash.error', 'Không sao chép giỏ vào chính kênh nguồn.');
            }

            $targets[] = $target;
        }

        $links = ProductLink::query()->where('social_account_id', $from->id)->get();

        if ($links->isEmpty()) {
            return back()->with('flash.error', 'Kênh @'.$from->username.' chưa có dòng nào đã chọn giỏ để sao chép.');
        }

        $products = AutoProduct::query()->whereIn('code', $links->pluck('auto_product_id')->unique())->get()->keyBy('code');
        $copied = 0;
        $parts = [];

        DB::transaction(function () use ($targets, $links, $products, $overwrite, &$copied, &$parts): void {
            foreach ($targets as $target) {
                $done = 0;
                $skipped = 0;
                $kept = 0;

                foreach ($links as $link) {
                    $product = $products->get($link->auto_product_id);

                    if ($product === null) {
                        $skipped++;

                        continue;
                    }

                    $quyCach = filled($link->quy_cach) ? (string) $link->quy_cach : null;

                    if (! $overwrite && ProductLink::slot($target->id, $product->code, $quyCach)->exists()) {
                        $kept++;

                        continue;
                    }

                    $moved = 0;

                    if ($this->persistLink($target, $product, $quyCach, (string) $link->shop_product_id, (string) $link->display_name, $moved) !== null) {
                        $skipped++;

                        continue;
                    }

                    $done++;
                }

                $copied += $done;
                $text = 'Đã sao chép '.$done.' dòng sang @'.$target->username;
                $text .= $skipped > 0 ? ' · bỏ qua '.$skipped.' dòng (shop kênh đó chưa có sản phẩm)' : '';
                $text .= $kept > 0 ? ' · giữ nguyên '.$kept.' dòng đã có giỏ' : '';
                $parts[] = $text;
            }
        });

        return back()->with($copied > 0 ? 'flash.success' : 'flash.warning', implode('. ', $parts));
    }

    /**
     * Ghi một dòng giỏ (tạo hoặc cập nhật) và đổi các bài đã xếp lịch chưa chạy sang giỏ mới. Dùng chung cho lưu từng dòng,
     * lưu tất cả và sao chép giỏ. Trả về câu lỗi (tiếng Việt), hoặc null khi đã lưu; `$moved` cộng dồn số bài được đổi giỏ.
     */
    private function persistLink(SocialAccount $account, AutoProduct $product, ?string $quyCach, string $shopProductId, string $displayName, int &$moved): ?string
    {
        if (! in_array($quyCach, CartRules::quyCachCodes($product), true)) {
            return 'Quy cách này không có trong sản phẩm '.$product->short_name.'.';
        }

        $shop = ShopProduct::query()
            ->where('social_account_id', $account->id)
            ->where('product_id', $shopProductId)
            ->first();

        if ($shop === null) {
            return 'Sản phẩm này không thuộc shop của kênh @'.$account->username.'.';
        }

        if ($shop->missing) {
            return 'Sản phẩm này đã không còn trong shop, hãy lấy lại sản phẩm từ shop.';
        }

        if ($shop->hidden) {
            return 'Sản phẩm này đang bị ẩn, hãy hiện lại trước khi chọn.';
        }

        $values = ['shop_product_id' => $shop->product_id, 'display_name' => $displayName, 'paused_reason' => null, 'auto_attached' => false];
        $existing = ProductLink::slot($account->id, $product->code, $quyCach)->first();
        $oldName = $existing?->display_name;

        if ($existing !== null) {
            $existing->update($values);
            $link = $existing;
        } else {
            $link = ProductLink::query()->create([...$values, 'social_account_id' => $account->id, 'auto_product_id' => $product->code, 'quy_cach' => $quyCach]);
        }

        // Bài đã xếp lịch (chưa đăng) của sản phẩm này đổi sang giỏ mới luôn.
        $moved += CartRefresh::apply($account->id, $link, $oldName);

        return null;
    }

    public function clearLink(Request $request, string $socialAccount, string $code): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);
        $data = $request->validate(['quy_cach' => ['nullable', 'string', 'max:100']]);

        $link = ProductLink::slot($account->id, $code, $data['quy_cach'] ?? null)->first();
        $link?->delete();
        $still = $link !== null ? CartRefresh::scheduledUsing($account->id, (string) $link->shop_product_id) : 0;

        // Bài đã xếp lịch thì không tự huỷ (chủ app quyết): chỉ báo để chủ app biết còn bài đăng kèm giỏ cũ.
        return $still > 0
            ? back()->with('flash.warning', 'Đã bỏ chọn. Video mới của sản phẩm này sẽ được giữ trong kho. Lưu ý: '.$still.' bài đã xếp lịch vẫn đăng kèm giỏ cũ — muốn đổi thì chọn giỏ mới cho sản phẩm này.')
            : back()->with('flash.success', 'Đã bỏ chọn. Video của sản phẩm này sẽ được giữ lại trong kho, không đăng.');
    }

    /**
     * "Bỏ giỏ đã chọn": bỏ liên kết giỏ của nhiều dòng trên một kênh trong một lần. KHÔNG đụng hồ sơ Xưởng và không video nào,
     * không bị video đang chờ chặn (sản phẩm của video đã quyết; video mới chỉ nằm chờ trong kho tới khi có giỏ lại).
     * `wipe_shop`: xoá luôn các sản phẩm Shop cũ của kênh không còn liên kết nào dùng rồi yêu cầu lấy lại từ TikTok Shop;
     * khi đó máy tự gắn lại giỏ theo lựa chọn của Xưởng (HubCartAttach) ngay khi danh sách mới về.
     */
    public function clearLinks(Request $request, string $socialAccount): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9-]+$/'],
            'items.*.quy_cach' => ['nullable', 'string', 'max:100'],
            'wipe_shop' => ['nullable', 'boolean'],
        ]);

        $wipe = (bool) ($data['wipe_shop'] ?? false);
        $cleared = 0;
        $still = 0;
        $wiped = 0;

        DB::transaction(function () use ($data, $account, $wipe, &$cleared, &$still, &$wiped): void {
            foreach ($data['items'] as $item) {
                $quyCach = filled($item['quy_cach'] ?? null) ? (string) $item['quy_cach'] : null;
                $link = ProductLink::slot($account->id, $item['code'], $quyCach)->first();

                if ($link === null) {
                    continue;
                }

                $still += CartRefresh::scheduledUsing($account->id, (string) $link->shop_product_id);
                $link->delete();
                $cleared++;

                // Bỏ tay thì ô này KHÔNG tự gắn lại từ danh sách cũ (nhật ký "đã xét" của HubCartAttach vẫn giữ).
                // Chỉ khi chủ app chọn lấy lại danh sách mới thì xoá nhật ký của ô: danh sách mới về là máy gắn lại đúng theo Xưởng.
                if ($wipe) {
                    DB::table(HubCartAttach::TABLE)
                        ->where('social_account_id', $account->id)
                        ->where('auto_product_id', $item['code'])
                        ->where('quy_cach', $quyCach ?? '')
                        ->delete();
                }
            }

            if ($wipe) {
                $wiped = ShopProduct::query()
                    ->where('social_account_id', $account->id)
                    ->whereNotIn('product_id', ProductLink::query()->where('social_account_id', $account->id)->select('shop_product_id'))
                    ->delete();
            }
        });

        $msg = 'Đã bỏ giỏ '.$cleared.' dòng của @'.$account->username.'. Hồ sơ trong Xưởng và video không bị đụng tới; video mới của các dòng này được giữ trong kho tới khi có giỏ.';

        if ($wipe) {
            $sync = app(ShopSync::class);
            $sync->requestSync($account->id);
            $msg .= ' Đã xoá '.$wiped.' sản phẩm Shop cũ và gửi yêu cầu lấy lại từ TikTok Shop; giỏ sẽ tự gắn lại theo Xưởng khi danh sách mới về.';

            if (($problem = $sync->chromeProblem((string) $account->id)) !== null) {
                return back()->with('flash.error', $msg.' Chưa lấy được ngay: '.$problem);
            }
        }

        if ($still > 0) {
            return back()->with('flash.warning', $msg.' Lưu ý: '.$still.' bài đã xếp lịch vẫn đăng kèm giỏ cũ.');
        }

        return back()->with('flash.success', $msg);
    }

    /**
     * "+ Thêm sản phẩm": chọn một sản phẩm TikTok Shop của kênh -> tạo luôn sản phẩm hub tương ứng (qua API của Xưởng Video,
     * tên và mã suy ra từ sản phẩm shop, chủ app đổi tên được) và gắn giỏ hàng cho kênh này trong một lần.
     */
    public function addProduct(Request $request, string $socialAccount): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);

        $data = $request->validate([
            'shop_product_id' => ['required', 'string', 'regex:'.ShopSync::ID_PATTERN],
            'name' => ['nullable', 'string', 'max:'.ProductNaming::SHORT_MAX],
            'display_name' => ['nullable', 'string', 'max:'.CartRules::NAME_MAX],
        ]);

        $shop = ShopProduct::query()->where('social_account_id', $account->id)->where('product_id', $data['shop_product_id'])->first();

        if ($shop === null) {
            return back()->with('flash.error', 'Sản phẩm này không thuộc shop của kênh @'.$account->username.'.');
        }

        if ($shop->missing || $shop->hidden) {
            return back()->with('flash.error', $shop->missing
                ? 'Sản phẩm này đã không còn trong shop, hãy lấy lại sản phẩm từ shop.'
                : 'Sản phẩm này đang bị ẩn, hãy hiện lại trước khi chọn.');
        }

        $title = (string) $shop->title;
        $short = filled($data['name'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', (string) $data['name'])) : ProductNaming::shortName($title);
        $cartName = filled($data['display_name'] ?? null) ? CartRules::limitName((string) $data['display_name']) : CartRules::suggestName($title);
        $hubPath = app(VideoLibrary::class)->hubPath();
        $code = ProductNaming::code($short, fn (string $c): bool => AutoProduct::query()->whereKey($c)->exists() || is_dir($hubPath.'/san-pham/'.$c));

        $made = app(HubProducts::class)->create($code, ProductNaming::fullName($title), $short, (string) $shop->product_id);

        if (! $made['ok']) {
            return back()->with('flash.error', 'Chưa tạo được sản phẩm: '.$made['error']);
        }

        app(VideoLibrary::class)->syncProducts();
        $product = AutoProduct::query()->find($code);

        if ($product === null) {
            return back()->with('flash.error', 'Hub đã tạo sản phẩm nhưng app chưa thấy nó. Chờ vài phút hoặc mở trang Kho video rồi quay lại.');
        }

        $product->update(['enabled' => true]);
        ProductLink::query()->create([
            'social_account_id' => $account->id, 'auto_product_id' => $product->code, 'quy_cach' => null,
            'shop_product_id' => $shop->product_id, 'display_name' => $cartName,
        ]);

        $msg = 'Đã thêm sản phẩm "'.$product->short_name.'" và gắn giỏ hàng cho @'.$account->username.'. Anh có thể đổi tên ngay trên thẻ.';

        return back()->with(filled($made['warning']) ? 'flash.error' : 'flash.success', filled($made['warning']) ? $msg.' Lưu ý: '.$made['warning'] : $msg);
    }

    /** Đổi tên gọi ngắn của sản phẩm hub (tên hiện trên thẻ và đọc trong video). */
    public function renameProduct(Request $request, string $code): RedirectResponse
    {
        $this->authorizeOwner($request);
        $product = AutoProduct::query()->findOrFail($code);
        $data = $request->validate(['name' => ['required', 'string', 'min:1', 'max:'.ProductNaming::SHORT_MAX]]);
        $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));

        if ($name === '') {
            return back()->with('flash.error', 'Tên sản phẩm không được để trống.');
        }

        $done = app(HubProducts::class)->rename($product->code, $name);

        if (! $done['ok']) {
            return back()->with('flash.error', 'Chưa đổi được tên: '.$done['error']);
        }

        app(VideoLibrary::class)->syncProducts();

        return back()->with('flash.success', 'Đã đổi tên sản phẩm thành "'.$name.'".');
    }

    /**
     * Xoá sản phẩm hub (hồ sơ vào Thùng rác của Windows; video gốc và video đã làm không bị đụng).
     * Không bị video chặn: bài đã xếp lịch / đã giữ chỗ vẫn đăng nốt (giữ giỏ cho tới khi hết), video `new` ở lại Kho
     * với lý do "sản phẩm đã xoá ở Xưởng" (có thể "Gộp vào sản phẩm…" để đăng tiếp).
     */
    public function deleteProduct(Request $request, string $code): RedirectResponse
    {
        $this->authorizeOwner($request);
        $product = AutoProduct::query()->findOrFail($code);

        [$scheduled, $waiting] = self::unfinished($product->code);

        // Thư mục đã biến mất ở Xưởng (chủ app xoá bên đó) thì không cần nhờ Xưởng xoá nữa, chỉ dọn phía app.
        if (is_dir(app(VideoLibrary::class)->hubPath().'/san-pham/'.$product->code)) {
            $done = app(HubProducts::class)->delete($product->code);

            if (! $done['ok']) {
                return back()->with('flash.error', 'Chưa xoá được: '.$done['error']);
            }
        }

        // Còn bài đã xếp lịch thì giữ giỏ để chúng đăng nốt; hết bài mới bỏ giỏ.
        if ($scheduled === 0) {
            ProductLink::query()->where('auto_product_id', $product->code)->delete();
        }

        $product->update(['enabled' => false, 'disabled_reason' => AutoProduct::OFF_DELETED]);
        RiengProductGone::release($product->code);
        app(VideoLibrary::class)->syncProducts();

        $msg = 'Đã xoá sản phẩm "'.$product->short_name.'" (hồ sơ nằm trong Thùng rác của Windows nếu anh cần lấy lại).';
        $msg .= $scheduled > 0 ? ' '.$scheduled.' bài đã xếp lịch vẫn đăng nốt.' : '';
        $msg .= $waiting > 0 ? ' '.$waiting.' video chờ ở lại Kho (lý do: sản phẩm đã xoá ở Xưởng) — dùng "Gộp vào sản phẩm…" nếu muốn đăng tiếp.' : '';

        return back()->with('flash.success', $msg);
    }

    /**
     * "Gộp vào sản phẩm…": anh chọn sản phẩm đích; giỏ + video chờ của sản phẩm này chuyển sang đó, sản phẩm này tắt.
     * Không bao giờ tự gộp theo tên.
     */
    public function mergeProduct(Request $request, string $code): RedirectResponse
    {
        $this->authorizeOwner($request);
        $source = AutoProduct::query()->findOrFail($code);
        $data = $request->validate(['target' => ['required', 'string', 'max:100']]);
        $target = AutoProduct::query()->find($data['target']);

        if ($target === null || ! $target->enabled || $target->code === $source->code || in_array($target->code, ['video-vuon', HubProducts::SAMPLE_CODE], true)) {
            return back()->with('flash.error', 'Chọn một sản phẩm đang bật khác để gộp vào.');
        }

        $r = app(ProductMerge::class)->merge($source, $target);

        $msg = 'Đã gộp "'.$source->short_name.'" vào "'.$target->short_name.'": chuyển '.$r['links'].' giỏ, '.$r['videos'].' video chờ.';
        $msg .= $r['dropped'] > 0 ? ' '.$r['dropped'].' giỏ không chuyển (kênh đó đã có giỏ cho "'.$target->short_name.'" hoặc quy cách không khớp).' : '';

        return back()->with('flash.success', $msg.' "'.$source->short_name.'" đã tắt.');
    }

    /** @return array{0: int, 1: int} [số bài đã xếp lịch / đã giữ chỗ, số video `new` đang chờ] của sản phẩm */
    private static function unfinished(string $code): array
    {
        $count = fn (array $status): int => AutoVideo::query()->notRieng()->where('product_code', $code)->whereIn('status', $status)->count();

        return [$count([AutoVideo::RESERVED, AutoVideo::SCHEDULED]), $count([AutoVideo::NEW])];
    }

    /** Ẩn/hiện một sản phẩm trong danh sách chọn. Chỉ có tác dụng trong app, không đụng TikTok Shop. */
    public function setHidden(Request $request, string $socialAccount, string $productId): RedirectResponse
    {
        $account = $this->findAccount($this->authorizeOwner($request), $socialAccount);
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        $updated = ShopProduct::query()
            ->where('social_account_id', $account->id)
            ->where('product_id', $productId)
            ->update(['hidden' => (bool) $data['hidden']]);

        abort_if($updated === 0, SymfonyResponse::HTTP_NOT_FOUND);

        $inUse = $data['hidden'] && ProductLink::query()->where('social_account_id', $account->id)->where('shop_product_id', $productId)->exists();

        if ($inUse) {
            return back()->with('flash.error', 'Đã ẩn. Lưu ý sản phẩm này đang được chọn cho video: video đó sẽ được giữ trong kho cho tới khi anh chọn sản phẩm khác.');
        }

        // Ẩn thường: trang tự hiện thông báo "Đã ẩn …" kèm nút "Hiện lại", nên không thêm toast thứ hai.
        return $data['hidden'] ? back() : back()->with('flash.success', 'Đã hiện lại sản phẩm.');
    }

    /**
     * @return array<string, mixed>
     */
    private function channelData(SocialAccount $account): array
    {
        // Đồng bộ hồ sơ Xưởng ngay khi mở trang (rẻ: quét thư mục) để việc xoá ở Xưởng hiện liền, khỏi chờ lượt fork:auto-ingest (5 phút).
        try {
            app(VideoLibrary::class)->syncProducts();
        } catch (Throwable $e) {
            report($e);
        }

        $auto = AutoAccount::query()->find($account->id);
        $sync = app(ShopSync::class)->status($auto);
        // Đang chờ / lỗi / hết hạn: kèm lý do phía Chrome (tắt, chưa đăng nhập, 2 Chrome...) để chủ app biết sửa gì.
        $sync['chrome'] = in_array($sync['state'], ['waiting', 'error', 'expired'], true) ? app(ShopSync::class)->chromeProblem((string) $account->id) : null;
        $rules = app(CartRules::class);

        $shop = ShopProduct::query()->where('social_account_id', $account->id)->orderBy('title')->get();
        $byId = $shop->keyBy('product_id');
        $sameTitle = $shop->where('missing', false)->groupBy(fn (ShopProduct $p): string => self::titleKey($p))
            ->map(fn ($g): int => $g->count() > 1 ? $g->count() : 0)->all();
        $links = ProductLink::query()->where('social_account_id', $account->id)->get()
            ->keyBy(fn (ProductLink $l): string => $l->auto_product_id.'|'.($l->quy_cach ?? ''));

        $waiting = AutoVideo::query()
            ->notRieng()->where('status', AutoVideo::NEW)
            ->selectRaw('product_code, quy_cach, count(*) as total')
            ->groupBy('product_code', 'quy_cach')
            ->get()
            ->mapWithKeys(fn ($r): array => [$r->product_code.'|'.($r->quy_cach ?? '') => (int) $r->total]);

        // Bài đã xếp lịch / giữ chỗ chưa đăng xong: sản phẩm đã tắt mà còn bài thì vẫn hiện (nhóm riêng) cho tới khi đăng hết.
        $scheduled = AutoVideo::query()
            ->notRieng()->whereIn('status', [AutoVideo::RESERVED, AutoVideo::SCHEDULED])
            ->selectRaw('product_code, quy_cach, count(*) as total')
            ->groupBy('product_code', 'quy_cach')
            ->get()
            ->mapWithKeys(fn ($r): array => [$r->product_code.'|'.($r->quy_cach ?? '') => (int) $r->total]);
        $sumByCode = function ($counts): array {
            $out = [];

            foreach ($counts as $k => $n) {
                $c = explode('|', (string) $k)[0];
                $out[$c] = ($out[$c] ?? 0) + $n;
            }

            return $out;
        };
        $newByCode = $sumByCode($waiting);
        $schedByCode = $sumByCode($scheduled);

        $rows = [];
        $usedBy = [];
        $hubProducts = AutoProduct::query()->orderBy('short_name')->get();
        $linkedCodes = $links->map(fn (ProductLink $l): string => (string) $l->auto_product_id)->unique()->all();
        // Sản phẩm tắt chỉ còn hiện khi còn giỏ ở kênh này hoặc còn video chưa xong; tên giống nhau (tên này nằm trong tên kia) thì gợi ý trùng.
        $visible = $hubProducts->filter(fn (AutoProduct $p): bool => $p->enabled
            || in_array($p->code, $linkedCodes, true) || ($newByCode[$p->code] ?? 0) > 0 || ($schedByCode[$p->code] ?? 0) > 0);
        $similar = ProductMerge::similar($visible->reject(fn (AutoProduct $p): bool => $p->code === HubProducts::SAMPLE_CODE));
        $namesByCode = $hubProducts->mapWithKeys(fn (AutoProduct $p): array => [$p->code => (string) $p->short_name])->all();
        // Sản phẩm ví dụ chỉ để người mới thấy cách dùng: có sản phẩm thật rồi thì ẩn thẻ ví dụ chưa dùng (chưa có giỏ, chưa có video).
        $hasReal = $hubProducts->contains(fn (AutoProduct $p): bool => $p->enabled && $p->code !== HubProducts::SAMPLE_CODE
            && (is_array($p->facts) ? ($p->facts['loai'] ?? null) : null) !== 'kho-chung');
        $sampleHidden = false;

        foreach ($hubProducts as $hub) {
            $list = CartRules::quyCachList($hub);

            foreach ($list === [] ? [['ma' => null, 'ten' => null]] : $list as $qc) {
                $key = $hub->code.'|'.($qc['ma'] ?? '');
                $link = $links[$key] ?? null;

                $newN = (int) ($waiting[$key] ?? ($list === [] ? ($newByCode[$hub->code] ?? 0) : 0));
                $schedN = (int) ($scheduled[$key] ?? ($list === [] ? ($schedByCode[$hub->code] ?? 0) : 0));

                // Hub đã tắt / xoá mà không còn giỏ và không còn video chưa xong thì ẩn hẳn; còn thì vẫn trả về (enabled=false)
                // để trang xếp vào nhóm "Sản phẩm đã tắt / đã xoá trong Xưởng", tách khỏi danh sách chính.
                if (! $hub->enabled && $link === null && $newN === 0 && $schedN === 0) {
                    continue;
                }

                if ($hub->code === HubProducts::SAMPLE_CODE && $hasReal && $link === null && (int) ($waiting[$key] ?? 0) === 0) {
                    $sampleHidden = true;

                    continue;
                }

                $card = $link ? $byId->get($link->shop_product_id) : null;
                $label = CartRules::label($hub, $hub->code, $qc['ma']);

                if ($link) {
                    $usedBy[$link->shop_product_id][] = $label;
                }

                $rows[] = [
                    'key' => $key,
                    'code' => $hub->code,
                    'quy_cach' => $qc['ma'],
                    'label' => $label,
                    'hub_name' => $hub->short_name,
                    'quy_cach_name' => $qc['ten'],
                    'enabled' => (bool) $hub->enabled,
                    'is_sample' => $hub->code === HubProducts::SAMPLE_CODE,
                    'new_videos' => $newN,
                    'scheduled_videos' => $schedN,
                    'gone' => $hub->isGone(),
                    'off_note' => $hub->enabled ? null : self::offNote($hub, $schedN, $newN),
                    // Tên gần giống sản phẩm khác (chỉ gợi ý "Có thể trùng với …", không tự gộp).
                    'similar' => array_map(fn (string $c): string => $namesByCode[$c] ?? $c, $similar[$hub->code] ?? []),
                    'similar_codes' => $similar[$hub->code] ?? [],
                    'link' => $link ? [
                        'shop_product_id' => (string) $link->shop_product_id,
                        'display_name' => (string) $link->display_name,
                        'paused_reason' => $link->paused_reason,
                        'auto_attached' => (bool) $link->auto_attached,
                        'problem' => $rules->problem($card) ?? ($card?->hidden ? 'sản phẩm đang bị ẩn' : null),
                        'product' => $card ? $this->shopRow($card) : null,
                    ] : null,
                ];
            }
        }

        return [
            'sync' => $sync,
            'products' => $shop->map(fn (ShopProduct $p): array => [
                ...$this->shopRow($p),
                // Cùng tên được niêm yết 2 lần (2 mã Shop khác nhau): hộp chọn hiện đuôi mã để phân biệt.
                'same_title' => $sameTitle[self::titleKey($p)] ?? 0,
                'suggested_name' => CartRules::suggestName((string) $p->title),
                'used_by' => $usedBy[$p->product_id] ?? [],
            ])->values()->all(),
            'rows' => $rows,
            'sample_hidden' => $sampleHidden,
        ];
    }

    /** Dòng giải thích dưới tên của sản phẩm đã tắt / đã xoá: còn gì chờ và chuyện gì sẽ xảy ra với nó. */
    private static function offNote(AutoProduct $hub, int $scheduled, int $waiting): string
    {
        $parts = [$hub->isGone() ? 'Đã xoá trong Xưởng' : 'Đã tắt'];

        if ($scheduled > 0) {
            $parts[] = 'còn '.$scheduled.' bài đã xếp lịch sẽ đăng nốt';
        }

        if ($waiting > 0) {
            $parts[] = $waiting.' video chờ chưa có sản phẩm';
        }

        return implode(' · ', $parts);
    }

    private static function titleKey(ShopProduct $p): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $p->title)));
    }

    /**
     * @return array<string, mixed>
     */
    private function shopRow(ShopProduct $p): array
    {
        $cover = $p->cover_url;

        return [
            'product_id' => (string) $p->product_id,
            'title' => (string) $p->title,
            'price' => $p->price,
            'cover_url' => is_string($cover) && preg_match('#^https://#i', $cover) === 1 ? $cover : null,
            // Ảnh đã tải về máy, phục vụ qua route nội bộ (link CDN gốc hết hạn).
            'image' => ProductImages::url($p),
            'stock_num' => (int) $p->stock_num,
            'source' => $p->source,
            'hidden' => (bool) $p->hidden,
            'missing' => (bool) $p->missing,
        ];
    }
}
