<script setup lang="ts">
// "Tổng quan & Lịch": dải Hôm nay ở trên; giữa là Lịch đăng (màn rộng: 3 ngày cạnh nhau) + cột phải Kênh · Vừa đăng,
// hai bên cao bằng nhau và cuộn bên trong; dưới cùng là Kho theo sản phẩm trải ngang.
// Chữ trên trang viết thẳng bằng tiếng Việt.
import { Link, router } from '@inertiajs/vue3';
import {
    IconBolt,
    IconBrandTiktok,
    IconChevronRight,
    IconRefresh,
} from '@tabler/icons-vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

import ChannelPanel from '@/components/fork/auto/ChannelPanel.vue';
import { dragging } from '@/components/fork/auto/dragMove';
import FailedPostsBlock from '@/components/fork/auto/FailedPostsBlock.vue';
import OnboardingCard from '@/components/fork/auto/OnboardingCard.vue';
import RecentList from '@/components/fork/auto/RecentList.vue';
import ScheduleBoard from '@/components/fork/auto/ScheduleBoard.vue';
import TodayHero from '@/components/fork/auto/TodayHero.vue';
import TrashDialog from '@/components/fork/auto/TrashDialog.vue';
import type {
    AccountRow,
    DirectWindow,
    FailedPostRow,
    FailedRow,
    Health,
    HubStatus,
    Lich,
    Onboarding,
    ProductRow,
    RecentRow,
    TrendDay,
} from '@/components/fork/auto/types';
import AutoShell from '@/components/fork/shared/AutoShell.vue';
import Callout from '@/components/fork/shared/Callout.vue';
import EmptyState from '@/components/fork/shared/EmptyState.vue';
import ProductThumb from '@/components/fork/shared/ProductThumb.vue';
import { cardCls, fmtNum } from '@/components/fork/shared/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import dayjs from '@/dayjs';
import { cn } from '@/lib/utils';

const props = defineProps<{
    products: ProductRow[];
    stock: {
        new_total: number;
        scheduled_total?: number;
        waiting_total?: number;
        blocked_total?: number;
        /** Video chờ có gu không còn trong danh sách gói của hub. */
        gu_orphans?: number;
        daily_cap: number;
        days_left: number | null;
        low: boolean;
        updated_at: string;
        last_ingest_at: string | null;
    };
    accounts: AccountRow[];
    health: Health;
    hub?: HubStatus;
    lich: Lich;
    /** Khung giờ đăng thẳng (tuỳ chọn). */
    direct_window?: DirectWindow;
    recent: RecentRow[];
    failed_recent?: FailedRow[];
    /** Bài không đăng được trong 3 ngày gần đây (Chrome báo lỗi hoặc đã chốt lỗi), kèm lý do tiếng Việt. */
    failed_posts?: FailedPostRow[];
    /** 7 ngày gần nhất: số bài + lượt xem (biểu đồ nhỏ ở dải Hôm nay). */
    trend?: TrendDay[];
    /** Tải sau (hỏi hub); null = đã xong hoặc đã ẩn. */
    onboarding?: Onboarding | null;
}>();

const planning = ref(false);

// Bài lỗi đã có trong khối đỏ thì khỏi lặp lại ở danh sách "Vừa đăng".
const failedElsewhere = computed(() => {
    const ids = new Set((props.failed_posts ?? []).map((r) => r.id));

    return (props.failed_recent ?? []).filter((r) => !ids.has(r.id));
});

// "Xếp lịch ngay": chạy cùng bộ xếp lịch của cron, chỉ cho các kênh của chủ tài khoản.
const planNow = () => {
    planning.value = true;
    router.post(
        '/auto/plan-now',
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                planning.value = false;
            },
        },
    );
};

const productName = (code: string | null) =>
    props.products.find((p) => p.code === code)?.short_name ?? code ?? '—';

// Video đã duyệt nhưng bị giữ vì chưa chọn giỏ: lấy kênh bị chặn nhiều nhất (cùng một kho nên không cộng dồn các kênh).
const blocked = computed(() => {
    let best: {
        id: string;
        total: number;
        groups: {
            code: string;
            quy_cach: string | null;
            label: string;
            count: number;
            image?: string | null;
        }[];
    } | null = null;

    for (const a of props.accounts) {
        const groups = props.lich.channels[a.id]?.blocked ?? [];
        const total = groups.reduce((s, g) => s + g.count, 0);

        if (total > 0 && (best === null || total > best.total)) {
            best = { id: a.id, total, groups };
        }
    }

    return best;
});

// Kênh đang bật mà kho hết video đúng gu của kênh (hub cần dựng thêm).
const guShort = computed(() =>
    channelsOn.value
        .map((a) => ({
            name: a.display_name || a.username || a.id,
            gu: props.lich.channels[a.id]?.gu_shortage ?? null,
        }))
        .filter((c) => c.gu?.length),
);

const blockedOf = (id: string) =>
    (props.lich.channels[id]?.blocked ?? []).reduce((s, g) => s + g.count, 0);
const channelsOn = computed(() => props.accounts.filter((a) => a.enabled));

const description = computed(() => {
    const on = channelsOn.value.length;

    if (!props.accounts.length) {
        return 'Kết nối kênh TikTok để bắt đầu tự động đăng';
    }

    return on
        ? `${on}/${props.accounts.length} kênh đang tự động đăng`
        : 'Chưa kênh nào bật tự động đăng';
});

// Kho theo sản phẩm: sản phẩm còn nhiều video chờ lên trước; sản phẩm đã hết hẳn video thì xuống cuối.
const stockRows = computed(() =>
    [...props.products]
        .filter((p) => p.counts.new + p.counts.scheduled + p.counts.posted > 0)
        .sort(
            (a, b) =>
                b.counts.new +
                b.counts.scheduled -
                (a.counts.new + a.counts.scheduled),
        ),
);
const stockMax = computed(() =>
    Math.max(
        1,
        ...stockRows.value.map((p) => p.counts.new + p.counts.scheduled),
    ),
);
const stockSum = computed(() =>
    stockRows.value.reduce(
        (s, p) => ({
            new: s.new + p.counts.new,
            scheduled: s.scheduled + p.counts.scheduled,
        }),
        { new: 0, scheduled: 0 },
    ),
);
const STOCK_FOLD = 15;
const showAllStock = ref(false);
const stockShown = computed(() =>
    showAllStock.value ? stockRows.value : stockRows.value.slice(0, STOCK_FOLD),
);

// Từ 1280px: Lịch và cột phải đặt cạnh nhau, cao bằng nhau, "Vừa đăng" cuộn bên trong nên hiện được nhiều bài hơn.
const sideBySide = useMediaQuery('(min-width: 1280px)');

// Số liệu đọc từ DB lúc tải trang; tự làm mới (chỉ khi đang xem trang) để không hiện số cũ.
// Nhóm nhanh (30 giây): lịch, vừa đăng, bài lỗi, sức khoẻ kênh. Nhóm chậm (5 phút): kho, số liệu, kênh, cài đặt.
const FAST_ONLY = ['lich', 'recent', 'failed_posts', 'failed_recent', 'health'];
const SLOW_ONLY = [
    'products',
    'stock',
    'trend',
    'accounts',
    'direct_window',
    'onboarding',
    'insights',
];
let fastTimer: ReturnType<typeof setInterval> | undefined;
let slowTimer: ReturnType<typeof setInterval> | undefined;

const trashOpen = ref(false);
const updatedAt = ref(Date.now());
const inflight = ref(0);
const reloading = computed(() => inflight.value > 0);

// Đang kéo thả hoặc đang mở hộp thoại thì khoan làm mới, kẻo làm mất thao tác của anh.
const busyUi = () =>
    dragging.value !== null || !!document.querySelector('[role="dialog"]');

const reloadOnly = (only: string[]) => {
    inflight.value++;
    router.reload({
        only,
        onFinish: () => {
            inflight.value--;
            updatedAt.value = Date.now();
        },
    });
};

const tick = (only: string[]) => {
    if (document.visibilityState === 'visible' && !busyUi()) {
        reloadOnly(only);
    }
};

// Nút "Làm mới ngay" / phím R: làm mới cả hai nhóm.
const refreshNow = () => reloadOnly([...FAST_ONLY, ...SLOW_ONLY]);

const onVisible = () => {
    if (document.visibilityState === 'visible' && !busyUi()) {
        reloadOnly(FAST_ONLY);
    }
};

// Phím tắt: R = làm mới, T = mở Thùng rác. Bỏ qua khi đang gõ chữ hoặc đang mở hộp thoại.
const onKey = (ev: KeyboardEvent) => {
    if (ev.ctrlKey || ev.metaKey || ev.altKey || ev.repeat) {
        return;
    }

    const el = ev.target as HTMLElement | null;

    if (
        el?.closest(
            'input, textarea, select, [contenteditable=""], [contenteditable="true"]',
        ) ||
        document.querySelector('[role="dialog"]')
    ) {
        return;
    }

    const k = ev.key.toLowerCase();

    if (k === 'r') {
        ev.preventDefault();
        refreshNow();
    } else if (k === 't') {
        ev.preventDefault();
        trashOpen.value = true;
    }
};

onMounted(() => {
    fastTimer = setInterval(() => tick(FAST_ONLY), 30000);
    slowTimer = setInterval(() => tick(SLOW_ONLY), 300000);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('keydown', onKey);
});

onBeforeUnmount(() => {
    clearInterval(fastTimer);
    clearInterval(slowTimer);
    document.removeEventListener('visibilitychange', onVisible);
    window.removeEventListener('keydown', onKey);
});
</script>

<template>
    <AutoShell
        title="Tổng quan & Lịch"
        :description="description"
        testid="fork-auto-page"
    >
        <template #actions>
            <span
                class="mr-1 hidden text-[0.75rem] text-muted-foreground tabular-nums sm:inline"
                data-testid="fork-auto-updated-at"
                >Cập nhật {{ dayjs(updatedAt).format('HH:mm') }}</span
            >
            <Button
                size="icon-sm"
                variant="ghost"
                title="Làm mới ngay (phím R; phím T mở Thùng rác)"
                aria-label="Làm mới ngay"
                :disabled="reloading"
                data-testid="fork-auto-refresh"
                @click="refreshNow"
            >
                <Spinner v-if="reloading" class="size-4" />
                <IconRefresh v-else class="size-4" />
            </Button>
            <span
                :title="
                    !channelsOn.length
                        ? 'Bật ít nhất một kênh để xếp lịch'
                        : undefined
                "
            >
                <Button
                    :disabled="planning || !channelsOn.length"
                    data-testid="fork-auto-plan-now"
                    @click="planNow"
                >
                    <Spinner v-if="planning" class="size-4" />
                    <IconBolt v-else class="size-4" />
                    {{ planning ? 'Đang xếp lịch…' : 'Xếp lịch ngay' }}
                </Button>
            </span>
        </template>

        <OnboardingCard v-if="onboarding" :onboarding="onboarding" />

        <FailedPostsBlock v-if="failed_posts?.length" :rows="failed_posts" />

        <TodayHero
            :accounts="accounts"
            :lich="lich"
            :health="health"
            :hub="hub"
            :stock="stock"
            :trend="trend"
            :failed-count="failed_recent?.length ?? 0"
        />

        <div class="flex flex-col gap-3 empty:hidden">
            <Callout v-if="blocked" tone="warn" data-testid="fork-auto-blocked">
                <b>{{ blocked.total }} video đã duyệt chưa được đăng</b> vì giỏ
                hàng chưa dùng được (bấm để xem video):
                <Link
                    v-for="g in blocked.groups"
                    :key="`${g.code}|${g.quy_cach}`"
                    :href="`/auto/kho?tab=cho&product=${g.code}`"
                    class="mx-0.5 inline-flex items-center gap-1 rounded-md bg-background/70 py-0.5 pr-2 pl-0.5 align-middle text-xs font-medium hover:bg-background"
                >
                    <ProductThumb :src="g.image" class="size-5 rounded" />
                    {{ g.label }} ({{ g.count }})
                </Link>
                <template #action>
                    <Button
                        as-child
                        size="sm"
                        variant="outline"
                        class="bg-background"
                    >
                        <Link :href="`/auto/gio-hang?kenh=${blocked.id}`"
                            >Chọn giỏ ngay →</Link
                        >
                    </Button>
                </template>
            </Callout>
            <Callout
                v-if="guShort.length"
                tone="warn"
                data-testid="fork-auto-gu-shortage"
            >
                <div v-for="c in guShort" :key="c.name">
                    Kênh <b>{{ c.name }}</b> thiếu video gu
                    <b>{{ c.gu?.join(', ') }}</b> — hub đang dựng thêm.
                </div>
            </Callout>
            <Callout
                v-if="(stock.gu_orphans ?? 0) > 0"
                tone="warn"
                data-testid="fork-auto-gu-orphans"
            >
                Còn {{ stock.gu_orphans }} video của gu đã xoá. Kênh nào còn
                chọn gu đó vẫn đăng bình thường; kênh dùng gu mặc định sẽ không
                lấy các video này.
            </Callout>
            <Callout
                v-if="stock.low"
                tone="warn"
                data-testid="fork-auto-low-stock"
            >
                Kho còn
                {{ stock.new_total + (stock.scheduled_total ?? 0) }} video đăng
                được (gồm cả bài đã hẹn) — chưa đủ một ngày đăng ({{
                    stock.daily_cap
                }}
                bài).
                <template v-if="(stock.blocked_total ?? 0) > 0">
                    Kho đang có {{ stock.waiting_total }} video chờ nhưng
                    {{ stock.blocked_total }} video đang bị chặn (thiếu giỏ,
                    caption, file...) —
                    <Link href="/auto/kho?tab=cho" class="font-medium underline"
                        >xem lý do ở Kho</Link
                    >.
                </template>
                <template v-else> Hãy làm thêm video ở Xưởng Video. </template>
            </Callout>
            <Callout v-if="accounts.length && !channelsOn.length" tone="danger">
                Chưa kênh nào bật tự động đăng. Bật công tắc ở thẻ kênh bên phải
                để app bắt đầu xếp lịch.
            </Callout>
        </div>

        <EmptyState
            v-if="!accounts.length"
            :icon="IconBrandTiktok"
            title="Chưa có tài khoản TikTok nào"
            description="Kết nối tài khoản TikTok và bật đăng qua Chrome để app bắt đầu tự động đăng."
        >
            <Button as-child size="sm">
                <Link href="/settings#chrome">Kết nối Chrome →</Link>
            </Button>
        </EmptyState>

        <template v-else>
            <div
                class="grid gap-6 xl:h-[max(620px,calc(100dvh-230px))] xl:grid-cols-[minmax(0,1fr)_360px] 2xl:grid-cols-[minmax(0,1fr)_400px]"
                data-testid="fork-auto-main"
            >
                <ScheduleBoard
                    :lich="lich"
                    :accounts="accounts"
                    :direct-window="direct_window"
                    class="max-xl:max-h-[760px]"
                />

                <aside class="flex min-h-0 flex-col gap-4">
                    <section
                        id="kenh"
                        class="flex shrink-0 scroll-mt-24 flex-col gap-3 xl:max-h-[62%] xl:overflow-y-auto"
                        aria-label="Kênh TikTok"
                    >
                        <div class="flex items-baseline justify-between px-1">
                            <h2 class="text-[0.9375rem] font-semibold">
                                Kênh TikTok
                            </h2>
                            <span class="text-[0.7812rem] text-muted-foreground"
                                >{{ channelsOn.length }}/{{
                                    accounts.length
                                }}
                                đang bật</span
                            >
                        </div>
                        <ChannelPanel
                            v-for="a in accounts"
                            :key="a.id"
                            :account="a"
                            :today="lich.channels[a.id]?.today"
                            :chrome="health.channels.find((c) => c.id === a.id)"
                            :blocked-count="blockedOf(a.id)"
                            :lich="lich"
                        />
                        <Link
                            href="/auto/kenh-da-xoa"
                            class="px-1 text-[0.7812rem] text-muted-foreground hover:text-foreground hover:underline"
                            data-testid="fork-auto-deleted-link"
                            >Kênh đã xoá →</Link
                        >
                    </section>

                    <RecentList
                        :recent="recent"
                        :failed="failedElsewhere"
                        :product-name="productName"
                        :limit="sideBySide ? 20 : 6"
                        class="xl:flex-1"
                    />
                </aside>
            </div>

            <section
                :class="cn(cardCls, 'overflow-hidden')"
                data-testid="fork-auto-stock"
            >
                <header
                    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 border-b px-5 py-3"
                >
                    <div class="flex flex-wrap items-baseline gap-x-3">
                        <h2 class="text-[0.9375rem] font-semibold">
                            Kho theo sản phẩm
                        </h2>
                        <span
                            v-if="stockRows.length"
                            class="text-[0.7812rem] text-muted-foreground tabular-nums"
                        >
                            {{ stockRows.length }} sản phẩm ·
                            {{ fmtNum(stockSum.new) }} chờ xếp ·
                            {{ fmtNum(stockSum.scheduled) }} đã hẹn
                        </span>
                    </div>
                    <div
                        class="flex items-center gap-4 text-[0.75rem] text-muted-foreground"
                    >
                        <span class="hidden items-center gap-1.5 sm:inline-flex"
                            ><i class="h-1.5 w-3 rounded-full bg-primary" />Chờ
                            xếp</span
                        >
                        <span class="hidden items-center gap-1.5 sm:inline-flex"
                            ><i
                                class="h-1.5 w-3 rounded-full bg-primary/35"
                            />Đã hẹn</span
                        >
                        <Link
                            href="/auto/kho"
                            class="text-[0.7812rem] font-medium text-primary-text hover:underline"
                            >Kho video →</Link
                        >
                    </div>
                </header>
                <ul
                    v-if="stockRows.length"
                    class="grid gap-x-2 gap-y-0.5 p-2 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-5"
                >
                    <li v-for="p in stockShown" :key="p.code">
                        <Link
                            :href="`/auto/kho?product=${encodeURIComponent(p.code)}&tab=${p.counts.new > 0 ? 'cho' : p.counts.scheduled > 0 ? 'xep' : 'all'}`"
                            class="group flex items-center gap-3 rounded-lg px-2.5 py-2 transition-colors hover:bg-accent/60 focus-visible:bg-accent/60 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
                            :class="!p.enabled && 'opacity-60'"
                            :title="
                                p.enabled
                                    ? `${p.name} — xem kho`
                                    : `${p.name} (đang tắt) — xem kho`
                            "
                            :data-testid="`fork-auto-product-${p.code}`"
                        >
                            <ProductThumb :src="p.image" class="size-9" />
                            <div class="min-w-0 flex-1">
                                <div
                                    class="flex items-baseline justify-between gap-2 text-[0.8125rem]"
                                >
                                    <span
                                        class="line-clamp-2 leading-snug font-medium break-words"
                                        >{{ p.short_name }}</span
                                    >
                                    <span
                                        class="shrink-0 text-muted-foreground tabular-nums"
                                        ><b
                                            class="font-semibold text-foreground"
                                            >{{ fmtNum(p.counts.new) }}</b
                                        >
                                        · {{ fmtNum(p.counts.scheduled) }}</span
                                    >
                                </div>
                                <div
                                    class="mt-1 flex h-1 overflow-hidden rounded-full bg-muted"
                                >
                                    <span
                                        class="bg-primary"
                                        :style="{
                                            width: `${(p.counts.new / stockMax) * 100}%`,
                                        }"
                                    />
                                    <span
                                        class="bg-primary/35"
                                        :style="{
                                            width: `${(p.counts.scheduled / stockMax) * 100}%`,
                                        }"
                                    />
                                </div>
                                <div
                                    class="mt-0.5 truncate text-[0.7188rem] text-muted-foreground/90 tabular-nums"
                                >
                                    {{ fmtNum(p.counts.posted) }} đã
                                    đăng<template v-if="p.counts.failed">
                                        ·
                                        {{ fmtNum(p.counts.failed) }}
                                        lỗi</template
                                    ><template v-if="!p.enabled">
                                        · đang tắt</template
                                    >
                                </div>
                            </div>
                            <span
                                class="flex shrink-0 items-center gap-0.5 text-[0.7188rem] font-medium text-primary-text opacity-60 transition group-hover:opacity-100 group-focus-visible:opacity-100"
                                aria-hidden="true"
                                >Xem kho<IconChevronRight
                                    class="size-3.5 transition-transform group-hover:translate-x-0.5"
                            /></span>
                        </Link>
                    </li>
                </ul>
                <p
                    v-else
                    class="px-4 py-5 text-center text-[0.8125rem] text-muted-foreground"
                >
                    Chưa có sản phẩm nào. App sẽ đọc từ Xưởng Video ở lần quét
                    tới.
                </p>
                <div
                    v-if="stockRows.length > STOCK_FOLD"
                    class="border-t px-5 py-2 text-center"
                >
                    <button
                        type="button"
                        class="text-[0.7812rem] font-medium text-primary-text hover:underline"
                        @click="showAllStock = !showAllStock"
                    >
                        {{
                            showAllStock
                                ? 'Thu gọn'
                                : `Xem tất cả ${stockRows.length} sản phẩm`
                        }}
                    </button>
                </div>
            </section>
        </template>

        <!-- Phím T: mở Thùng rác (cùng hộp với nút Thùng rác ở Lịch đăng) -->
        <TrashDialog v-model:open="trashOpen" />
    </AutoShell>
</template>
