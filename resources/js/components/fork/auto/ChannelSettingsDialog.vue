<script setup lang="ts">
// Hộp "Chỉnh kênh": hạn mức, khung giờ, hẹn trước, chế độ giờ đăng và giờ đề xuất — gom vào một chỗ
// để thẻ kênh ngoài trang chỉ còn những gì cần nhìn hằng ngày.
import { Link, router } from '@inertiajs/vue3';
import {
    IconArrowsShuffle,
    IconCalendarClock,
    IconClock,
    IconPackage,
} from '@tabler/icons-vue';
import { computed, reactive, ref, watch } from 'vue';

import MixDialog from '@/components/fork/auto/MixDialog.vue';
import type { AccountRow } from '@/components/fork/auto/types';
import { fmtNum } from '@/components/fork/shared/status';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';

const props = defineProps<{ account: AccountRow; inPlace?: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const open = defineModel<boolean>('open', { default: false });

interface Draft {
    daily_cap: number;
    window_start: number;
    window_end: number;
    schedule_ahead_days: number;
    mode: 'explore' | 'optimized';
    video_source: 'both' | 'rieng' | 'hub';
    mix_products: boolean;
    product_codes: string[] | null;
    gu_codes: string[] | null;
}

const fromAccount = (): Draft => ({
    daily_cap: props.account.daily_cap,
    window_start: props.account.window_start,
    window_end: props.account.window_end,
    schedule_ahead_days: props.account.schedule_ahead_days ?? 3,
    mode: props.account.mode,
    video_source: props.account.video_source ?? 'both',
    mix_products: props.account.mix_products ?? false,
    product_codes: props.account.product_codes ?? null,
    gu_codes: props.account.gu_codes ?? null,
});

const draft = reactive<Draft>(fromAccount());

// Mỗi lần mở lại hộp thì lấy số mới nhất từ máy chủ (bỏ phần sửa dở lần trước).
watch(open, (v) => {
    if (v) {
        Object.assign(draft, fromAccount());
    }
});

const dirty = computed(() => {
    const a = fromAccount();

    return (Object.keys(a) as (keyof Draft)[]).some(
        (k) => JSON.stringify(a[k]) !== JSON.stringify(draft[k]),
    );
});

// Sản phẩm được đăng: null = tất cả. Bỏ tích hết thì không còn gì để đăng nên chặn lưu.
const options = computed(() => props.account.product_options ?? []);
const chosen = computed(() =>
    draft.product_codes === null
        ? options.value.map((o) => o.code)
        : draft.product_codes,
);
const toggleProduct = (code: string) => {
    const now = new Set(chosen.value);

    if (now.has(code)) {
        now.delete(code);
    } else {
        now.add(code);
    }

    const next = options.value.map((o) => o.code).filter((c) => now.has(c));
    draft.product_codes = next.length === options.value.length ? null : next;
};
const productsBad = computed(
    () => options.value.length > 0 && chosen.value.length === 0,
);

// Gu của kênh: rỗng = gu mặc định của hub; chọn nhiều gu thì kênh đăng xen kẽ.
const guOptions = computed(() => props.account.gu_options ?? []);
const toggleGu = (id: string) => {
    const now = new Set(draft.gu_codes ?? []);

    if (now.has(id)) {
        now.delete(id);
    } else {
        now.add(id);
    }

    draft.gu_codes = now.size ? [...now] : null;
};

const windowBad = computed(() => draft.window_end <= draft.window_start);
const capBad = computed(
    () =>
        !Number.isFinite(draft.daily_cap) ||
        draft.daily_cap < 1 ||
        draft.daily_cap > 100,
);

const hours = Array.from({ length: 24 }, (_, i) => i);
const ends = hours.slice(1).concat(24);
const aheads = Array.from({ length: 9 }, (_, i) => i + 1);

const busy = ref(false);
const mixOpen = ref(false);

const save = () => {
    if (windowBad.value || capBad.value || productsBad.value) {
        return;
    }

    const a = fromAccount();
    const changed = Object.fromEntries(
        (Object.keys(a) as (keyof Draft)[])
            .filter((k) => JSON.stringify(a[k]) !== JSON.stringify(draft[k]))
            .map((k) => [k, draft[k]]),
    );
    busy.value = true;
    router.patch(`/auto/accounts/${props.account.id}`, changed, {
        preserveScroll: true,
        ...(props.inPlace ? { preserveState: true } : {}),
        onSuccess: () => {
            open.value = false;

            if (props.inPlace) {
                emit('changed');
            }
        },
        onFinish: () => {
            busy.value = false;
        },
    });
};

const applyHours = () => {
    busy.value = true;
    router.post(
        `/auto/accounts/${props.account.id}/apply-hours`,
        {},
        {
            preserveScroll: true,
            ...(props.inPlace ? { preserveState: true } : {}),
            onSuccess: () => {
                if (props.inPlace) {
                    emit('changed');
                }
            },
            onFinish: () => {
                busy.value = false;
            },
        },
    );
};

const sourceHint = computed(() =>
    draft.video_source === 'rieng'
        ? `Cả ${draft.daily_cap || 0} bài/ngày dành cho video Kho riêng; app không lấy video Xưởng cho kênh này. Bài Xưởng đã hẹn trước đó vẫn giữ.`
        : draft.video_source === 'hub'
          ? 'Chỉ đăng video Xưởng tự tạo; Kho riêng tự đăng bỏ qua kênh này (vẫn tự rải lịch Kho riêng bằng tay được).'
          : 'Video Kho riêng sẵn sàng được đăng trước, chỗ còn lại lấy video Xưởng.',
);

const rec = computed(() => props.account.recommendation);
const fieldCls = 'flex flex-col gap-1.5 text-sm';
const labelCls = 'font-medium text-foreground';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="sm:max-w-[560px]"
            :data-testid="`fork-auto-settings-${account.id}`"
        >
            <DialogHeader>
                <DialogTitle
                    >Chỉnh kênh @{{
                        account.username ?? account.display_name ?? '—'
                    }}</DialogTitle
                >
                <DialogDescription
                    >Thay đổi áp dụng cho các lần xếp lịch tiếp theo; bài đã hẹn
                    giữ nguyên giờ.</DialogDescription
                >
            </DialogHeader>

            <div class="grid gap-5">
                <div class="grid grid-cols-2 gap-4">
                    <label :class="fieldCls">
                        <span :class="labelCls">Số bài mỗi ngày</span>
                        <Input
                            v-model.number="draft.daily_cap"
                            type="number"
                            min="1"
                            max="100"
                            inputmode="numeric"
                            :aria-invalid="capBad || undefined"
                        />
                        <span
                            v-if="capBad"
                            class="text-xs text-destructive-text"
                            >Từ 1 đến 100 bài</span
                        >
                    </label>
                    <label :class="fieldCls">
                        <span :class="cn(labelCls, 'flex items-center gap-1.5')"
                            ><IconCalendarClock
                                class="size-4 text-muted-foreground"
                            />Hẹn trước</span
                        >
                        <NativeSelect
                            v-model.number="draft.schedule_ahead_days"
                            class="w-full"
                            :data-testid="`fork-auto-ahead-${account.id}`"
                        >
                            <option v-for="d in aheads" :key="d" :value="d">
                                {{ d }} ngày
                            </option>
                        </NativeSelect>
                    </label>
                    <label :class="fieldCls">
                        <span :class="labelCls">Đăng từ</span>
                        <NativeSelect
                            v-model.number="draft.window_start"
                            class="w-full"
                        >
                            <option v-for="h in hours" :key="h" :value="h">
                                {{ String(h).padStart(2, '0') }}:00
                            </option>
                        </NativeSelect>
                    </label>
                    <label :class="fieldCls">
                        <span :class="labelCls">Đến</span>
                        <NativeSelect
                            v-model.number="draft.window_end"
                            class="w-full"
                            :aria-invalid="windowBad || undefined"
                        >
                            <option v-for="h in ends" :key="h" :value="h">
                                {{
                                    h === 24
                                        ? '24:00'
                                        : `${String(h).padStart(2, '0')}:00`
                                }}
                            </option>
                        </NativeSelect>
                    </label>
                    <p
                        v-if="windowBad"
                        class="col-span-2 -mt-2 text-xs text-destructive-text"
                    >
                        Giờ kết thúc phải sau giờ bắt đầu
                    </p>
                </div>

                <label :class="fieldCls">
                    <span :class="labelCls">Nguồn video</span>
                    <NativeSelect
                        v-model="draft.video_source"
                        class="w-full"
                        :data-testid="`fork-auto-source-${account.id}`"
                    >
                        <option value="both">
                            Xưởng + Kho riêng (Kho riêng ưu tiên trước)
                        </option>
                        <option value="rieng">Chỉ Kho riêng</option>
                        <option value="hub">Chỉ Xưởng (video tự tạo)</option>
                    </NativeSelect>
                    <span class="text-xs text-muted-foreground">{{
                        sourceHint
                    }}</span>
                </label>

                <div
                    v-if="options.length"
                    class="grid min-w-0 gap-2 rounded-xl border p-4 [&>*]:min-w-0"
                    :data-testid="`fork-auto-products-${account.id}`"
                >
                    <span :class="labelCls"
                        >Sản phẩm được đăng trên kênh này</span
                    >
                    <span class="text-xs text-muted-foreground">
                        Chỉ video của các sản phẩm được tích mới được xếp lịch
                        lên kênh này. Bỏ tích sản phẩm nào thì kênh không đăng
                        video của sản phẩm đó nữa (bài đã hẹn rồi vẫn giữ
                        nguyên).
                    </span>
                    <div class="grid gap-1">
                        <label
                            v-for="o in options"
                            :key="o.code"
                            class="flex min-w-0 cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-accent/50"
                        >
                            <input
                                type="checkbox"
                                class="size-4 accent-[var(--primary)]"
                                :checked="chosen.includes(o.code)"
                                :data-testid="`fork-auto-product-${account.id}-${o.code}`"
                                @change="toggleProduct(o.code)"
                            />
                            <span
                                class="grid size-9 shrink-0 place-items-center overflow-hidden rounded-md border bg-muted"
                            >
                                <img
                                    v-if="o.image"
                                    :src="o.image"
                                    alt=""
                                    class="size-full object-cover"
                                />
                                <IconPackage
                                    v-else
                                    class="size-4 text-muted-foreground"
                                />
                            </span>
                            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                <span class="truncate">{{
                                    o.linked && o.cart_name
                                        ? o.cart_name
                                        : o.name
                                }}</span>
                                <span
                                    v-if="o.linked"
                                    class="flex items-center gap-1.5 text-xs text-muted-foreground"
                                >
                                    <span class="truncate">{{
                                        o.cart_title ?? o.name
                                    }}</span>
                                    <span
                                        v-if="o.auto_attached"
                                        class="shrink-0 rounded bg-muted px-1.5 py-0.5 text-[0.6875rem] font-medium text-foreground"
                                        title="Giỏ này do máy tự gắn theo lựa chọn trong hub"
                                        >Máy tự gắn</span
                                    >
                                </span>
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                >
                                    Chưa gắn giỏ trên kênh này ·
                                    <Link
                                        :href="
                                            o.cart_href ??
                                            `/auto/gio-hang?kenh=${account.id}`
                                        "
                                        class="font-medium text-primary-text underline-offset-4 hover:underline"
                                        @click.stop
                                        >Giỏ hàng</Link
                                    >
                                </span>
                            </span>
                        </label>
                    </div>
                    <span
                        v-if="productsBad"
                        class="text-xs text-destructive-text"
                    >
                        Phải tích ít nhất một sản phẩm.
                    </span>
                    <button
                        v-else-if="draft.product_codes !== null"
                        type="button"
                        class="justify-self-start text-xs font-medium text-primary-text underline-offset-4 hover:underline"
                        @click="draft.product_codes = null"
                    >
                        Đăng tất cả sản phẩm
                    </button>
                </div>

                <div
                    v-if="guOptions.length"
                    class="grid gap-2 rounded-xl border p-4"
                    :data-testid="`fork-auto-gu-${account.id}`"
                >
                    <span :class="labelCls">Gu dựng video của kênh</span>
                    <span class="text-xs text-muted-foreground">
                        Kênh chỉ đăng video đúng gu được tích. Không tích gu nào
                        thì dùng gu mặc định{{
                            account.gu_default
                                ? ` (${account.gu_default})`
                                : ''
                        }}; tích nhiều gu thì kênh đăng xen kẽ, ưu tiên gu đăng
                        ít nhất 7 ngày qua. Hết video đúng gu thì kênh để trống
                        ô, không lấy gu khác. Bài đã giữ chỗ hoặc hẹn giờ vẫn
                        đăng như cũ.
                    </span>
                    <div class="grid gap-1 sm:grid-cols-2">
                        <label
                            v-for="g in guOptions"
                            :key="g.id"
                            class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-accent/50"
                        >
                            <input
                                type="checkbox"
                                class="size-4 accent-[var(--primary)]"
                                :checked="(draft.gu_codes ?? []).includes(g.id)"
                                :data-testid="`fork-auto-gu-${account.id}-${g.id}`"
                                @change="toggleGu(g.id)"
                            />
                            <span class="truncate">{{ g.name }}</span>
                        </label>
                    </div>
                </div>

                <div
                    class="grid gap-2 rounded-xl border p-4"
                    data-testid="fork-auto-mix-setting"
                >
                    <label class="flex items-start justify-between gap-3">
                        <span class="grid gap-0.5">
                            <span
                                :class="
                                    cn(labelCls, 'flex items-center gap-1.5')
                                "
                                ><IconArrowsShuffle
                                    class="size-4 text-muted-foreground"
                                />Tự trộn xen kẽ sản phẩm</span
                            >
                            <span class="text-xs text-muted-foreground">
                                Bài đã xếp lịch mà chưa gửi lên TikTok được đổi
                                chỗ giờ cho nhau để hai bài liền nhau khác sản
                                phẩm (vd. A, B, C, A, B…). Bài anh tự chỉnh giờ
                                và bài đã lên TikTok giữ nguyên.
                            </span>
                        </span>
                        <Switch
                            v-model="draft.mix_products"
                            :data-testid="`fork-auto-mix-${account.id}`"
                        />
                    </label>
                    <button
                        type="button"
                        class="justify-self-start text-xs font-medium text-primary-text underline-offset-4 hover:underline"
                        @click="mixOpen = true"
                    >
                        Xem trước và trộn ngay một lần…
                    </button>
                </div>

                <p
                    class="rounded-xl border bg-muted/50 px-4 py-3 text-[0.8125rem] leading-relaxed text-foreground"
                    data-testid="fork-auto-ahead-hint"
                >
                    Có video là app hẹn sẵn lên TikTok cho
                    <b>{{ draft.schedule_ahead_days }} ngày tới</b> — tắt máy
                    vẫn đăng đúng giờ.
                </p>

                <div
                    class="grid gap-3 rounded-xl border bg-muted/40 p-4"
                    data-testid="fork-auto-recommend"
                >
                    <label :class="fieldCls">
                        <span :class="cn(labelCls, 'flex items-center gap-1.5')"
                            ><IconClock
                                class="size-4 text-muted-foreground"
                            />Chọn giờ đăng</span
                        >
                        <NativeSelect v-model="draft.mode" class="w-full">
                            <option value="explore">
                                Thăm dò — rải đều, thử nhiều giờ khác nhau
                            </option>
                            <option value="optimized">
                                Tối ưu — ưu tiên giờ có nhiều lượt xem
                            </option>
                        </NativeSelect>
                    </label>
                    <template v-if="rec?.hours?.length">
                        <div class="text-[0.8125rem] text-muted-foreground">
                            Giờ có lượt xem cao ({{ rec.videos }} bài,
                            {{ rec.days }} ngày):
                        </div>
                        <ul class="flex flex-wrap gap-2">
                            <li
                                v-for="h in rec.hours"
                                :key="h.hour"
                                class="inline-flex items-baseline gap-1.5 rounded-lg border bg-background px-3 py-1 text-[0.8125rem] tabular-nums"
                                :title="`${fmtNum(h.avg_views)} lượt xem trung bình, ${h.samples} bài`"
                            >
                                <b class="font-medium">{{ h.hour }}h</b>
                                <span
                                    :class="
                                        h.delta_pct >= 0
                                            ? 'text-success-text'
                                            : 'text-destructive-text'
                                    "
                                >
                                    {{ h.delta_pct > 0 ? '+' : ''
                                    }}{{
                                        Number(h.delta_pct).toLocaleString(
                                            'vi-VN',
                                        )
                                    }}%</span
                                >
                            </li>
                        </ul>
                        <div>
                            <Button
                                size="sm"
                                variant="outline"
                                :disabled="busy"
                                @click="applyHours"
                                >Dùng các giờ này</Button
                            >
                        </div>
                    </template>
                    <p v-else class="text-[0.8125rem] text-muted-foreground">
                        {{
                            rec?.reason ??
                            'Chưa đủ số liệu — app sẽ đề xuất giờ sau vài ngày đăng.'
                        }}
                    </p>
                    <p
                        v-if="
                            account.mode === 'optimized' &&
                            account.preferred_hours.length
                        "
                        class="text-[0.8125rem] text-muted-foreground"
                    >
                        Đang ưu tiên:
                        {{
                            account.preferred_hours
                                .map((h) => `${h}h`)
                                .join(', ')
                        }}
                    </p>
                </div>
            </div>

            <DialogFooter class="gap-2">
                <Button variant="ghost" :disabled="busy" @click="open = false"
                    >Huỷ</Button
                >
                <Button
                    :disabled="busy || !dirty || windowBad || capBad"
                    @click="save"
                >
                    <Spinner v-if="busy" class="size-4" />
                    Lưu
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
    <MixDialog
        v-model:open="mixOpen"
        :accounts="[account]"
        :account-id="account.id"
    />
</template>
