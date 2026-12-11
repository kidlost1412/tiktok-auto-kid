<script setup lang="ts">
// Một dòng của bảng Giỏ hàng: sản phẩm hub (theo quy cách) → sản phẩm TikTok Shop → tên giỏ trên video → bìa & hashtag.
// Sửa ngay trên dòng; nút "Lưu" chỉ hiện khi có thay đổi.
import {
    IconAlertTriangle,
    IconChevronRight,
    IconDots,
    IconGitMerge,
    IconHash,
    IconPencil,
    IconPhoto,
    IconShoppingCartPlus,
    IconTrash,
    IconX,
} from '@tabler/icons-vue';
import { computed, ref } from 'vue';

import type { Persona, Row, ShopCard } from '@/components/fork/gio-hang/types';
import ProductThumb from '@/components/fork/shared/ProductThumb.vue';
import { toneClasses } from '@/components/fork/shared/status';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

const props = defineProps<{
    row: Row;
    card: ShopCard | null;
    name: string;
    nameMax: number;
    dirty: boolean;
    hasDraft: boolean;
    busy: boolean;
    persona?: Persona | null;
    /** Bố cục hẹp cho popup "Bàn làm việc" (~980px): cột co giãn, không có độ rộng tối thiểu. */
    compact?: boolean;
    /** Có ô tick để chọn dòng cho "Bỏ giỏ đã chọn" (chỉ dòng đang có giỏ). */
    selectable?: boolean;
    selected?: boolean;
}>();

const emit = defineEmits<{
    pick: [];
    'update:name': [value: string];
    save: [];
    clear: [];
    personalise: [];
    rename: [];
    remove: [];
    merge: [];
    select: [value: boolean];
}>();

type State = 'need' | 'bad' | 'ok' | 'idle';

const state = computed<State>(() => {
    if (!props.row.link && props.row.new_videos > 0) {
        return 'need';
    }

    if (
        props.row.link &&
        (props.row.link.paused_reason || props.row.link.problem)
    ) {
        return 'bad';
    }

    return props.row.link ? 'ok' : 'idle';
});

const dot: Record<State, string> = {
    need: 'bg-warning',
    bad: 'bg-destructive',
    ok: 'bg-success',
    idle: 'bg-muted-foreground/40',
};

const stateText = computed(() => {
    switch (state.value) {
        case 'need':
            return 'Chưa chọn giỏ';
        case 'bad':
            return props.row.link?.paused_reason ? 'Tạm dừng' : 'Đang bị giữ';
        case 'ok':
            return props.row.link?.auto_attached
                ? 'Sẵn sàng · Máy tự gắn'
                : 'Sẵn sàng';
        default:
            return 'Chưa chọn giỏ';
    }
});

const chipCls = computed(() => {
    switch (state.value) {
        case 'need':
            return toneClasses.warn.chip;
        case 'bad':
            return toneClasses.danger.chip;
        case 'ok':
            return toneClasses.success.chip;
        default:
            return toneClasses.neutral.chip;
    }
});

const persona = computed(() => {
    const p = props.persona;
    const cover =
        p && p.cover_mode !== 'default' && p.covers.length
            ? p.cover_mode === 'random'
                ? `${p.covers.length} bìa ngẫu nhiên`
                : '1 bìa cố định'
            : null;
    const tags = p && p.hashtags.length ? `${p.hashtags.length} hashtag` : null;

    return {
        cover,
        tags,
        thumb:
            p?.covers.find((c) => c.file === p.cover_fixed)?.url ??
            p?.covers[0]?.url ??
            null,
    };
});

const menuOpen = ref(false);
const nameLen = computed(() => [...props.name].length);
</script>

<template>
    <div
        :class="
            cn(
                'group/row grid gap-y-2 py-2.5 transition-colors lg:items-center',
                compact
                    ? 'gap-x-3 px-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,0.75fr)_76px]'
                    : 'gap-x-3 px-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)_minmax(0,1.5fr)_44px_84px] xl:grid-cols-[minmax(200px,1fr)_minmax(240px,1.3fr)_minmax(260px,1.4fr)_minmax(170px,0.8fr)_84px] xl:gap-x-5',
                state === 'need' && 'bg-warning/5',
                state === 'bad' && 'bg-destructive/5',
            )
        "
        :data-testid="`fork-gio-hang-row-${row.code}-${row.quy_cach ?? ''}`"
    >
        <!-- Sản phẩm hub -->
        <div class="flex min-w-0 items-center gap-3">
            <input
                v-if="selectable && row.link"
                type="checkbox"
                class="size-4 shrink-0 accent-primary"
                :checked="selected"
                :aria-label="`Chọn ${row.label} để bỏ giỏ`"
                :data-testid="`fork-gio-hang-select-${row.code}-${row.quy_cach ?? ''}`"
                @change="
                    emit('select', ($event.target as HTMLInputElement).checked)
                "
            />
            <span
                :class="cn('size-2 shrink-0 rounded-full', dot[state])"
                :title="stateText"
            />
            <div class="min-w-0">
                <div
                    class="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-0.5"
                >
                    <span
                        class="line-clamp-2 min-w-0 text-[0.875rem] leading-snug font-semibold break-words"
                        :title="row.hub_name"
                        >{{ row.hub_name }}</span
                    >
                    <span
                        v-if="row.is_sample"
                        class="shrink-0 rounded-md bg-muted px-1.5 text-[0.6875rem] text-muted-foreground"
                        data-testid="fork-gio-hang-sample-note"
                        >ví dụ</span
                    >
                    <span
                        v-if="!row.enabled"
                        class="shrink-0 rounded-md bg-muted px-1.5 text-[0.6875rem] text-muted-foreground"
                        >{{ row.gone ? 'đã xoá ở Xưởng' : 'đã tắt' }}</span
                    >
                    <button
                        v-if="row.similar?.length"
                        type="button"
                        :class="
                            cn(
                                'max-w-full truncate rounded-md px-1.5 text-[0.6875rem] font-medium hover:underline',
                                toneClasses.warn.chip,
                            )
                        "
                        :title="`Tên gần giống: ${row.similar.join(', ')}. Nếu là một sản phẩm thì bấm để gộp.`"
                        :data-testid="`fork-gio-hang-similar-${row.code}`"
                        @click="emit('merge')"
                    >
                        Có thể trùng với {{ row.similar[0]
                        }}<template v-if="row.similar.length > 1"
                            >, +{{ row.similar.length - 1 }}</template
                        >
                        · bấm để gộp
                    </button>
                </div>
                <div
                    v-if="row.off_note"
                    class="mt-0.5 text-[0.7812rem] text-muted-foreground"
                    data-testid="fork-gio-hang-off-note"
                >
                    {{ row.off_note }}
                </div>
                <div
                    class="mt-0.5 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5 text-[0.7812rem] text-muted-foreground"
                >
                    <span
                        :class="
                            cn(
                                'inline-flex h-5 shrink-0 items-center rounded-md px-2 text-[0.7188rem] font-medium',
                                chipCls,
                            )
                        "
                        data-testid="fork-gio-hang-state"
                        >{{ stateText }}</span
                    >
                    <span class="min-w-0">
                        <template v-if="row.quy_cach_name"
                            >{{ row.quy_cach_name }} ·
                        </template>
                        <span
                            v-if="state === 'need'"
                            :class="cn('font-semibold', toneClasses.warn.text)"
                            data-testid="fork-gio-hang-need"
                            >{{ row.new_videos }} video đang chờ giỏ</span
                        >
                        <template v-else
                            >{{ row.new_videos }} video chờ đăng</template
                        >
                    </span>
                </div>
            </div>
        </div>

        <!-- Sản phẩm shop -->
        <button
            v-if="card"
            type="button"
            class="flex min-w-0 items-center gap-3 rounded-lg border border-transparent p-1 text-left transition-colors hover:border-border hover:bg-background/60 focus-visible:outline-2 focus-visible:outline-ring"
            title="Đổi sản phẩm shop"
            @click="emit('pick')"
        >
            <ProductThumb :src="card.image" class="size-10 rounded-lg" />
            <div class="min-w-0 flex-1">
                <div
                    class="line-clamp-2 text-[0.8438rem] leading-snug font-medium break-words"
                    :title="card.title"
                >
                    {{ card.title }}
                </div>
                <div
                    class="mt-0.5 flex flex-wrap items-center gap-x-2 text-[0.75rem] tabular-nums"
                >
                    <span class="font-semibold">{{ card.price ?? '—' }}</span>
                    <span v-if="card.missing" :class="toneClasses.danger.text"
                        >không còn trong shop</span
                    >
                    <span
                        v-else-if="card.stock_num <= 0"
                        :class="toneClasses.danger.text"
                        >hết hàng</span
                    >
                    <span v-else class="text-muted-foreground"
                        >còn {{ card.stock_num.toLocaleString('vi-VN') }}</span
                    >
                    <span v-if="card.hidden" class="text-muted-foreground"
                        >· đang ẩn</span
                    >
                </div>
            </div>
            <IconChevronRight
                class="size-4 shrink-0 text-muted-foreground opacity-0 transition group-hover/row:opacity-100"
            />
        </button>
        <div
            v-else-if="!row.enabled"
            class="flex h-12 items-center text-[0.7812rem] text-muted-foreground"
        >
            Không còn giỏ cho sản phẩm này
        </div>
        <button
            v-else
            type="button"
            :class="
                cn(
                    'flex h-12 items-center justify-center gap-2 rounded-lg border border-dashed text-[0.8438rem] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-ring',
                    state === 'need'
                        ? 'border-warning/50 bg-background/70 text-foreground hover:bg-warning/10'
                        : 'text-muted-foreground hover:bg-accent/50 hover:text-foreground',
                )
            "
            @click="emit('pick')"
        >
            <IconShoppingCartPlus class="size-4" />
            Chọn sản phẩm shop
        </button>

        <!-- Tên giỏ trên video -->
        <label v-if="card" class="relative block min-w-0">
            <span class="sr-only">Tên giỏ hiện trên video</span>
            <input
                class="pl-2.5text-[0.8438rem] h-9 w-full rounded-lg border bg-background pr-12 font-medium uppercase shadow-xs transition outline-none placeholder:font-normal placeholder:normal-case focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/30"
                :maxlength="nameMax"
                placeholder="Tên giỏ hiện trên video"
                :value="name"
                :title="name"
                @input="
                    emit(
                        'update:name',
                        ($event.target as HTMLInputElement).value,
                    )
                "
                @keydown.enter="dirty && name.trim() && !busy && emit('save')"
            />
            <span
                :class="
                    cn(
                        'pointer-events-none absolute top-1/2 right-2.5 -translate-y-1/2 text-[0.7188rem] tabular-nums',
                        nameLen >= nameMax
                            ? cn('font-semibold', toneClasses.warn.text)
                            : 'text-muted-foreground',
                    )
                "
                >{{ nameLen }}/{{ nameMax }}</span
            >
        </label>
        <div
            v-else
            class="hidden text-[0.7812rem] text-muted-foreground lg:block"
        >
            Chọn sản phẩm trước
        </div>

        <!-- Bìa & hashtag -->
        <button
            type="button"
            class="flex min-w-0 items-center gap-3 rounded-lg p-1.5 text-left transition-colors hover:bg-accent/50 focus-visible:outline-2 focus-visible:outline-ring"
            :title="`${persona.cover ?? 'Bìa mặc định'} · ${persona.tags ?? 'hashtag chung'}`"
            :data-testid="`fork-personalise-open-${row.code}-${row.quy_cach ?? ''}`"
            @click="emit('personalise')"
        >
            <span
                class="flex h-9 w-7 shrink-0 items-center justify-center overflow-hidden rounded-md bg-muted text-muted-foreground ring-1 ring-border"
            >
                <img
                    v-if="persona.thumb"
                    :src="persona.thumb"
                    alt=""
                    class="size-full object-cover"
                    loading="lazy"
                />
                <IconPhoto v-else class="size-4" />
            </span>
            <span
                :class="
                    cn(
                        'min-w-0 text-[0.7812rem] leading-snug',
                        !compact && 'hidden xl:block',
                    )
                "
            >
                <span
                    class="block truncate"
                    :class="
                        persona.cover ? 'font-medium' : 'text-muted-foreground'
                    "
                    >{{ persona.cover ?? 'Bìa mặc định' }}</span
                >
                <span
                    class="flex items-center gap-1 truncate text-muted-foreground"
                    ><IconHash class="size-3" />{{
                        persona.tags ?? 'hashtag chung'
                    }}</span
                >
            </span>
        </button>

        <!-- Hành động -->
        <div class="flex items-center justify-end gap-1">
            <Button
                v-if="card && (dirty || hasDraft)"
                size="sm"
                class="h-8"
                :disabled="!dirty || !name.trim() || busy"
                @click="emit('save')"
            >
                <Spinner v-if="busy" class="size-3.5" />
                Lưu
            </Button>
            <Popover v-model:open="menuOpen">
                <PopoverTrigger as-child>
                    <Button
                        size="icon-sm"
                        variant="ghost"
                        aria-label="Thêm thao tác"
                        :data-testid="`fork-gio-hang-menu-${row.code}`"
                    >
                        <IconDots class="size-4" />
                    </Button>
                </PopoverTrigger>
                <PopoverContent align="end" class="w-64 p-1">
                    <button
                        type="button"
                        class="flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-sm hover:bg-accent"
                        :data-testid="`fork-gio-hang-rename-${row.code}`"
                        @click="((menuOpen = false), emit('rename'))"
                    >
                        <IconPencil class="size-4 text-muted-foreground" /> Đổi
                        tên sản phẩm
                    </button>
                    <button
                        v-if="row.link || hasDraft"
                        type="button"
                        class="flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-sm hover:bg-accent"
                        :disabled="busy"
                        :data-testid="`fork-gio-hang-clear-${row.code}-${row.quy_cach ?? ''}`"
                        @click="((menuOpen = false), emit('clear'))"
                    >
                        <IconX class="size-4 text-muted-foreground" /> Bỏ giỏ
                        (giữ hồ sơ Xưởng)
                    </button>
                    <button
                        v-if="
                            !row.is_sample &&
                            (!row.enabled || row.similar?.length)
                        "
                        type="button"
                        class="flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-sm hover:bg-accent"
                        :data-testid="`fork-gio-hang-merge-${row.code}`"
                        @click="((menuOpen = false), emit('merge'))"
                    >
                        <IconGitMerge class="size-4 text-muted-foreground" />
                        Gộp vào sản phẩm…
                    </button>
                    <button
                        type="button"
                        :class="
                            cn(
                                'flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-sm hover:bg-accent',
                                toneClasses.danger.text,
                            )
                        "
                        :data-testid="`fork-gio-hang-delete-${row.code}`"
                        @click="((menuOpen = false), emit('remove'))"
                    >
                        <IconTrash class="size-4" /> Xoá hồ sơ khỏi Xưởng…
                    </button>
                </PopoverContent>
            </Popover>
        </div>

        <!-- Cảnh báo của dòng -->
        <div
            v-if="row.link?.paused_reason || row.link?.problem"
            :class="
                cn(
                    'flex items-start gap-2 rounded-lg border px-3 py-2 text-[0.7812rem] lg:col-span-5',
                    row.link?.paused_reason
                        ? toneClasses.danger.box
                        : toneClasses.warn.box,
                )
            "
        >
            <IconAlertTriangle class="mt-px size-4 shrink-0" />
            <span v-if="row.link?.paused_reason"
                >Đã tạm dừng: {{ row.link.paused_reason }} — bấm Lưu để chạy
                tiếp.</span
            >
            <span v-else
                >Video của dòng này đang được giữ trong kho:
                {{ row.link?.problem }}.</span
            >
        </div>
    </div>
</template>
