<script setup lang="ts">
// Thẻ kênh gọn cho cột phải: ai, có bật không, hôm nay tới đâu, Chrome có nối không.
// Mọi chỉnh sửa (hạn mức, khung giờ, hẹn trước, chế độ) nằm trong hộp "Chỉnh".
import { Link, router } from '@inertiajs/vue3';
import {
    IconAdjustmentsHorizontal,
    IconDots,
    IconPhotoDown,
    IconPlayerPause,
    IconShoppingCart,
    IconTrash,
} from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';

import ChannelSettingsDialog from '@/components/fork/auto/ChannelSettingsDialog.vue';
import type {
    AccountRow,
    HealthChannel,
    Lich,
    LichChannel,
} from '@/components/fork/auto/types';
import {
    cardCls,
    toneClasses,
    type Tone,
} from '@/components/fork/shared/status';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { Switch } from '@/components/ui/switch';
import { confirm } from '@/composables/useConfirm';
import dayjs from '@/dayjs';
import { atHandle } from '@/lib/handle';
import { cn } from '@/lib/utils';

const props = defineProps<{
    account: AccountRow;
    today: LichChannel['today'] | undefined;
    chrome?: HealthChannel;
    blockedCount: number;
    /** Lịch đăng, để đếm bài đã hẹn sẵn trước khi tắt kênh (không có thì tắt luôn như cũ). */
    lich?: Lich;
    /** Dùng trong popup "Bàn làm việc": giữ nguyên trang đang mở (preserveState) và báo `changed`. */
    inPlace?: boolean;
}>();

const emit = defineEmits<{ changed: [] }>();

const busy = ref(false);
const editing = ref(false);
const opts = {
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
};

const name = computed(
    () => atHandle(props.account.username ?? props.account.display_name) || '—',
);

// Bài sắp đăng của kênh (đã hẹn sẵn trên TikTok + đang chờ trong app): tắt kênh không huỷ được chúng.
const UPCOMING = [
    'tiktok_scheduled',
    'scheduled',
    'direct',
    'reserved',
    'uploading',
    'publishing',
];
const upcoming = computed(
    () =>
        (props.lich?.channels[props.account.id]?.items ?? []).filter(
            (i) =>
                !!i.id &&
                UPCOMING.includes(i.state) &&
                dayjs(i.at).isAfter(dayjs()),
        ).length,
);

// Còn bài đã hẹn thì hỏi lại trước khi tắt: các bài đó vẫn tự đăng.
const okToTurnOff = async () => {
    if (upcoming.value === 0) {
        return true;
    }

    return confirm({
        title: `Tắt tự động đăng cho ${name.value}?`,
        description: `Còn ${upcoming.value} bài đã hẹn sẵn trên TikTok vẫn sẽ tự đăng. Muốn huỷ thì xoá từng bài ở Lịch đăng.`,
        confirmText: 'Tắt kênh',
        cancelText: 'Thôi',
    });
};

const toggle = async (enabled: boolean) => {
    if (!enabled && !(await okToTurnOff())) {
        return;
    }

    busy.value = true;
    router.patch(`/auto/accounts/${props.account.id}`, { enabled }, opts);
};

const pause = async () => {
    if (!(await okToTurnOff())) {
        return;
    }

    busy.value = true;
    router.post(`/auto/accounts/${props.account.id}/pause`, {}, opts);
};

// "Lấy lại avatar": xoá ảnh đã lưu + đánh dấu kênh cần ảnh; Chrome (đang mở, đã ghép) tự lấy ảnh công khai của kênh rồi gửi về app.
const menuOpen = ref(false);
const resetAvatar = () => {
    menuOpen.value = false;
    busy.value = true;
    router.post(`/auto/accounts/${props.account.id}/lay-lai-avatar`, {}, opts);
};

// "Xoá kênh khỏi app": hỏi server trước xem bao nhiêu video về kho / còn trên TikTok rồi mới xác nhận.
const removeChannel = async () => {
    menuOpen.value = false;
    busy.value = true;

    let info = { release: 0, on_tiktok: 0, posted: 0 };

    try {
        const r = await fetch(
            `/auto/accounts/${encodeURIComponent(props.account.id)}/xoa-kenh`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );

        if (!r.ok) {
            throw new Error();
        }

        info = await r.json();
    } catch {
        busy.value = false;
        toast.error('Chưa kiểm được số bài của kênh, hãy thử lại.');

        return;
    }

    const lines = [
        `${info.release} video đang giữ chỗ / xếp lịch trong app sẽ về lại kho.`,
        info.on_tiktok > 0
            ? `${info.on_tiktok} bài đã hẹn sẵn trên TikTok vẫn nằm trên TikTok — app không gỡ được; muốn bỏ thì xoá từng bài trong TikTok Studio trước.`
            : 'Không có bài nào đã hẹn sẵn trên TikTok.',
        `Lịch sử ${info.posted} bài đã đăng được giữ, xem ở trang "Kênh đã xoá".`,
        'Kênh biến mất khỏi lịch, giỏ hàng và Chrome; các kênh khác không bị ảnh hưởng.',
    ];

    const ok = await confirm({
        title: `Xoá ${name.value} khỏi app?`,
        description: lines.join('\n'),
        confirmText: 'Xoá kênh',
        cancelText: 'Thôi',
        destructive: true,
    });

    if (!ok) {
        busy.value = false;

        return;
    }

    router.delete(`/auto/accounts/${props.account.id}`, {
        ...opts,
        preserveScroll: false,
    });
};

const cap = computed(() => props.today?.cap ?? props.account.daily_cap);
const planned = computed(() => props.today?.planned ?? 0);
const posted = computed(() => props.today?.posted ?? 0);
const pct = (n: number) => `${Math.min(100, (n / (cap.value || 1)) * 100)}%`;

const chrome = computed<{ text: string; tone: Tone }>(() => {
    const c = props.chrome;

    if (!c || !c.chrome_enabled) {
        return { text: 'Chrome chưa bật', tone: 'danger' };
    }

    if (c.chrome_online) {
        return { text: 'Chrome đang kết nối', tone: 'success' };
    }

    return {
        text: c.chrome_last_seen
            ? `Chrome mất kết nối từ ${dayjs(c.chrome_last_seen).format('HH:mm DD/MM')}`
            : 'Chưa thấy tiện ích Chrome',
        tone: 'warn',
    };
});

// Nhãn trạng thái: màu chỉ để báo trạng thái (ổn / cần để ý / lỗi).
const pillCls: Partial<Record<Tone, string>> = {
    success: 'bg-success-subtle text-success-text',
    warn: 'bg-warning/15 text-warning',
    danger: 'bg-critical-subtle text-destructive-text',
};

const hh = (h: number) => `${String(h).padStart(2, '0')}h`;
const summary = computed(() => {
    const a = props.account;

    return `${a.daily_cap} bài/ngày · ${hh(a.window_start)}–${hh(a.window_end)} · hẹn trước ${a.schedule_ahead_days ?? 3} ngày`;
});
</script>

<template>
    <div
        :class="
            cn(
                cardCls,
                'flex flex-col gap-4 p-4',
                !account.enabled && 'bg-muted/30',
            )
        "
        :data-testid="`fork-auto-account-${account.id}`"
    >
        <div class="flex items-center gap-3">
            <div class="relative shrink-0">
                <Avatar class="size-11">
                    <AvatarImage
                        v-if="account.avatar_url"
                        :src="account.avatar_url"
                        alt=""
                    />
                    <AvatarFallback class="font-semibold">{{
                        (account.username ?? '?').slice(0, 1).toUpperCase()
                    }}</AvatarFallback>
                </Avatar>
                <span
                    :class="
                        cn(
                            'absolute -right-0.5 -bottom-0.5 size-3.5 rounded-full border-2 border-card',
                            toneClasses[chrome.tone].dot,
                        )
                    "
                    :title="chrome.text"
                />
            </div>
            <div class="min-w-0 flex-1">
                <div class="truncate text-[0.9375rem] font-semibold">
                    {{ name }}
                </div>
                <div class="truncate text-[0.7812rem] text-muted-foreground">
                    {{ account.display_name ?? summary }}
                </div>
            </div>
            <Switch
                :model-value="account.enabled"
                :disabled="busy"
                :aria-label="`${account.enabled ? 'Tắt' : 'Bật'} tự động đăng cho ${name}`"
                @update:model-value="(v: boolean) => toggle(v)"
            />
        </div>

        <div>
            <div
                class="mb-1.5 flex items-baseline justify-between text-[0.8125rem]"
            >
                <span class="text-muted-foreground">Hôm nay</span>
                <span class="tabular-nums"
                    ><b class="font-semibold">{{ posted }}</b
                    ><span class="text-muted-foreground">
                        đã đăng · {{ planned }}/{{ cap }} đã hẹn</span
                    ></span
                >
            </div>
            <div class="relative h-1.5 overflow-hidden rounded-full bg-muted">
                <span
                    class="absolute inset-y-0 left-0 rounded-full bg-primary/30 transition-[width] duration-500"
                    :style="{ width: pct(planned) }"
                />
                <span
                    class="absolute inset-y-0 left-0 rounded-full bg-primary transition-[width] duration-500"
                    :style="{ width: pct(posted) }"
                />
            </div>
        </div>

        <div class="flex flex-wrap gap-1.5 text-[0.7812rem] empty:hidden">
            <Link
                v-if="chrome.tone !== 'success'"
                href="/settings#chrome"
                :class="
                    cn(
                        'rounded-md px-3 py-1 font-medium hover:underline',
                        pillCls[chrome.tone],
                    )
                "
                >{{ chrome.text }}</Link
            >
            <span
                v-if="account.paused_reason"
                :class="cn('rounded-md px-3 py-1 font-medium', pillCls.warn)"
                >Tạm dừng: {{ account.paused_reason }}</span
            >
            <Link
                v-if="blockedCount > 0"
                :href="`/auto/gio-hang?kenh=${account.id}`"
                :class="
                    cn(
                        'rounded-md px-3 py-1 font-medium hover:underline',
                        pillCls.warn,
                    )
                "
                >{{ blockedCount }} video chờ giỏ dùng được</Link
            >
        </div>

        <div class="flex items-center gap-1.5 border-t pt-3">
            <Button
                size="sm"
                variant="outline"
                class="h-8"
                :data-testid="`fork-auto-edit-${account.id}`"
                @click="editing = true"
            >
                <IconAdjustmentsHorizontal class="size-4" />
                Chỉnh
            </Button>
            <Button
                v-if="account.enabled"
                size="sm"
                variant="ghost"
                class="h-8"
                title="Tắt tự động đăng; bật lại bằng công tắc"
                :disabled="busy"
                @click="pause"
            >
                <IconPlayerPause class="size-4" />
                Tạm dừng
            </Button>
            <Link
                :href="`/auto/gio-hang?kenh=${account.id}`"
                class="ml-auto inline-flex items-center gap-1 text-[0.8125rem] font-medium text-primary-text hover:underline"
                :data-testid="`fork-auto-cart-${account.id}`"
            >
                <IconShoppingCart class="size-4" />
                {{ account.cart.linked_count }} giỏ
            </Link>
            <Popover v-model:open="menuOpen">
                <PopoverTrigger as-child>
                    <Button
                        size="icon"
                        variant="ghost"
                        class="size-8"
                        aria-label="Thêm thao tác cho kênh"
                        :data-testid="`fork-auto-more-${account.id}`"
                    >
                        <IconDots class="size-4" />
                    </Button>
                </PopoverTrigger>
                <PopoverContent align="end" class="w-56 p-1">
                    <button
                        type="button"
                        class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-muted"
                        :disabled="busy"
                        :data-testid="`fork-auto-avatar-reset-${account.id}`"
                        @click="resetAvatar"
                    >
                        <IconPhotoDown class="size-4" />
                        Lấy lại avatar
                    </button>
                    <button
                        type="button"
                        class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm text-destructive-text hover:bg-muted"
                        :disabled="busy"
                        :data-testid="`fork-auto-delete-${account.id}`"
                        @click="removeChannel"
                    >
                        <IconTrash class="size-4" />
                        Xoá kênh khỏi app
                    </button>
                </PopoverContent>
            </Popover>
        </div>

        <ChannelSettingsDialog
            v-model:open="editing"
            :account="account"
            :in-place="inPlace"
            @changed="emit('changed')"
        />
    </div>
</template>
