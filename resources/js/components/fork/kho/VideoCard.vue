<script setup lang="ts">
// Thẻ video trong kho: rê chuột để xem trước (tự phát, tắt tiếng), có thao tác nhanh mở TikTok.
import { router } from '@inertiajs/vue3';
import {
    IconCheck,
    IconCircleCheck,
    IconExternalLink,
    IconMovie,
    IconPlayerPlayFilled,
    IconRefresh,
    IconTrash,
} from '@tabler/icons-vue';
import { computed, onBeforeUnmount, ref } from 'vue';

import {
    cardLine,
    coverUrl,
    fmtDuration,
    type KhoVideo,
    videoUrl,
} from '@/components/fork/kho/kho';
import OpenFolderButton from '@/components/fork/shared/OpenFolderButton.vue';
import ProductThumb from '@/components/fork/shared/ProductThumb.vue';
import { toneClasses } from '@/components/fork/shared/status';
import StatusChip from '@/components/fork/shared/StatusChip.vue';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

const props = defineProps<{
    video: KhoVideo;
    /** Dùng trong popup "Bàn làm việc": "Thử lại" giữ nguyên trang đang mở và báo `retried`. */
    inPlace?: boolean;
    /** Trang Kho Xưởng: thẻ có ô chọn (luôn thấy), kéo chọn, và nút "Đánh dấu đã đăng" / "Xoá". */
    pickable?: boolean;
    /** Đang ở chế độ "Chọn": bấm vào thẻ là chọn / bỏ chọn (giữ Shift / Ctrl cũng vậy). */
    selectMode?: boolean;
    selected?: boolean;
    /** Đang nhấn giữ (cảm ứng) chờ vào chế độ kéo chọn: thẻ thu nhẹ + viền nháy. */
    holding?: boolean;
}>();
const emit = defineEmits<{
    open: [];
    retried: [];
    toggle: [shift: boolean];
    markPosted: [];
    unmarkPosted: [];
    remove: [];
}>();

const selectable = computed(() => !!props.pickable && !!props.video.selectable);

// "Đánh dấu đã đăng" cho video còn chờ / lỗi; "Xoá" cho video chưa đăng thật (kể cả đã hẹn: đi đường xoá bài hẹn).
const canMark = computed(
    () =>
        !!props.pickable && ['new', 'failed'].includes(props.video.status),
);
const canRemove = computed(
    () =>
        !!props.pickable &&
        (!!props.video.marked_posted ||
            ['new', 'failed', 'reserved', 'scheduled'].includes(
                props.video.status,
            )),
);

const onCardClick = (e: MouseEvent) => {
    if (selectable.value && (props.selectMode || e.shiftKey || e.ctrlKey || e.metaKey)) {
        emit('toggle', e.shiftKey);

        return;
    }

    emit('open');
};

const onCardKey = () =>
    selectable.value && props.selectMode ? emit('toggle', false) : emit('open');

const coverFailed = ref(false);
const coverLoaded = ref(false);
const line = computed(() => cardLine(props.video));

// Xem trước khi rê chuột: chỉ trên thiết bị có chuột, chờ một nhịp để lướt qua không tải video.
const previewing = ref(false);
const previewReady = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;

const enter = () => {
    if (
        !props.video.can_preview ||
        !window.matchMedia('(hover: hover)').matches
    ) {
        return;
    }

    timer = setTimeout(() => {
        previewing.value = true;
    }, 320);
};

const leave = () => {
    clearTimeout(timer);
    previewing.value = false;
    previewReady.value = false;
};

onBeforeUnmount(() => clearTimeout(timer));

// "Thử lại" bài lỗi: máy chủ kiểm lại (chưa có gì lên TikTok) rồi đưa video về kho.
const retrying = ref(false);
const retry = () => {
    retrying.value = true;
    router.post(
        `/auto/videos/${props.video.id}/thu-lai`,
        {},
        {
            preserveScroll: true,
            ...(props.inPlace ? { preserveState: true } : {}),
            onSuccess: () => emit('retried'),
            onFinish: () => {
                retrying.value = false;
            },
        },
    );
};
</script>

<template>
    <div
        role="button"
        tabindex="0"
        :class="
            cn(
                'group flex cursor-pointer flex-col overflow-hidden rounded-xl border bg-card text-left shadow-sm transition duration-200 hover:border-border-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
                selected && 'ring-2 ring-primary',
                holding && 'scale-[0.97] ring-2 ring-primary/60',
            )
        "
        :data-card-id="video.id"
        :data-testid="`fork-kho-card-${video.id}`"
        @click="onCardClick"
        @keydown.enter.self.prevent="onCardKey"
        @keydown.space.self.prevent="onCardKey"
        @mouseenter="enter"
        @mouseleave="leave"
    >
        <div
            :class="
                cn(
                    'relative aspect-[9/16] w-full overflow-hidden bg-muted',
                    video.has_cover &&
                        !coverFailed &&
                        !coverLoaded &&
                        'animate-pulse',
                )
            "
        >
            <img
                v-if="video.has_cover && !coverFailed"
                :src="coverUrl(video.id)"
                :alt="video.file_name"
                draggable="false"
                loading="lazy"
                decoding="async"
                :class="
                    cn(
                        'size-full object-cover transition-opacity duration-300',
                        coverLoaded ? 'opacity-100' : 'opacity-0',
                    )
                "
                @load="coverLoaded = true"
                @error="coverFailed = true"
            />
            <div
                v-else
                class="flex size-full flex-col items-center justify-center gap-2 text-muted-foreground"
            >
                <IconMovie class="size-10 opacity-50" />
                <span class="text-xs">Chưa có ảnh bìa</span>
            </div>

            <video
                v-if="previewing"
                :src="videoUrl(video.id)"
                autoplay
                muted
                loop
                playsinline
                preload="metadata"
                :class="
                    cn(
                        'absolute inset-0 size-full bg-black object-cover transition-opacity duration-300',
                        previewReady ? 'opacity-100' : 'opacity-0',
                    )
                "
                @loadeddata="previewReady = true"
            />

            <StatusChip
                :status="video.status"
                class="absolute top-2 left-2 bg-background/90 shadow-sm"
            />

            <OpenFolderButton
                :id="video.id"
                :path="video.path"
                icon
                class="absolute bottom-2 left-2"
            />

            <span
                v-if="video.duration"
                class="absolute right-2 bottom-2 rounded bg-black/65 px-1.5 py-0.5 text-xs font-medium text-white tabular-nums"
            >
                {{ fmtDuration(video.duration) }}
            </span>

            <span
                v-if="!previewing"
                class="pointer-events-none absolute inset-0 flex items-center justify-center bg-black/0 opacity-0 transition group-hover:bg-black/20 group-hover:opacity-100 max-sm:hidden"
            >
                <IconPlayerPlayFilled class="size-10 text-white drop-shadow" />
            </span>

            <!-- Ô chọn to, luôn thấy -->
            <button
                v-if="selectable"
                type="button"
                role="checkbox"
                :aria-checked="!!selected"
                :aria-label="`Chọn video ${video.file_name}`"
                :data-testid="`fork-kho-check-${video.id}`"
                :class="
                    cn(
                        'absolute top-2 right-2 flex size-8 items-center justify-center rounded-full border shadow-sm transition',
                        selected
                            ? 'border-primary bg-primary text-primary-foreground'
                            : 'border-white/90 bg-black/35 text-transparent hover:bg-black/55',
                    )
                "
                @click.stop="emit('toggle', $event.shiftKey)"
                @keydown.enter.stop
                @keydown.space.stop
            >
                <IconCheck class="size-5" stroke-width="3" />
            </button>

            <!-- Thao tác nhanh -->
            <div
                :class="
                    cn(
                        'absolute right-2 flex flex-col gap-1.5 opacity-0 transition group-focus-within:opacity-100 group-hover:opacity-100 max-sm:opacity-100',
                        selectable ? 'top-12' : 'top-2',
                    )
                "
            >
                <a
                    v-if="video.tiktok_link"
                    :href="video.tiktok_link"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="flex size-8 items-center justify-center rounded-full bg-background/90 text-foreground shadow-sm transition hover:bg-background"
                    title="Mở trên TikTok"
                    aria-label="Mở trên TikTok"
                    @click.stop
                    @keydown.enter.stop
                >
                    <IconExternalLink class="size-4" />
                </a>
            </div>
        </div>

        <div class="flex flex-1 flex-col gap-1 p-3">
            <div class="flex items-center gap-2">
                <ProductThumb :src="video.product_image" class="size-6" />
                <div class="min-w-0 flex-1">
                    <div class="truncate text-sm font-semibold">
                        {{ video.product ?? 'Chưa rõ sản phẩm' }}
                    </div>
                </div>
            </div>
            <div
                v-if="video.quy_cach"
                class="truncate text-xs text-muted-foreground"
            >
                {{ video.quy_cach }}
            </div>
            <p
                class="line-clamp-2 text-xs leading-snug"
                :class="
                    ['success', 'danger', 'warn'].includes(line.tone)
                        ? toneClasses[line.tone].text
                        : 'text-muted-foreground'
                "
            >
                {{ line.text }}
                <template v-if="line.channel">
                    ·
                    <Avatar
                        :src="video.channel_avatar ?? null"
                        :name="line.channel.replace(/^@+/, '') || '?'"
                        class="mx-0.5 inline-flex size-4 rounded-full align-text-bottom"
                        fallback-class="bg-secondary text-[0.5rem] font-medium"
                    />{{ line.channel }}
                </template>
            </p>
            <div v-if="canMark || canRemove || video.marked_posted" class="mt-1 flex flex-wrap gap-1.5">
                <Button
                    v-if="canMark"
                    size="sm"
                    variant="ghost"
                    class="h-8 px-2 text-xs text-muted-foreground"
                    title="Video anh đã đăng tay ở chỗ khác: app sẽ không đăng nữa (file ở yên trong thư mục Xưởng)"
                    :data-testid="`fork-kho-mark-${video.id}`"
                    @click.stop="emit('markPosted')"
                    @keydown.enter.stop
                    @keydown.space.stop
                >
                    <IconCircleCheck class="size-4" /> Đánh dấu đã đăng
                </Button>
                <Button
                    v-if="pickable && video.marked_posted"
                    size="sm"
                    variant="ghost"
                    class="h-8 px-2 text-xs text-muted-foreground"
                    :data-testid="`fork-kho-unmark-${video.id}`"
                    @click.stop="emit('unmarkPosted')"
                    @keydown.enter.stop
                    @keydown.space.stop
                >
                    Bỏ đánh dấu đã đăng
                </Button>
                <Button
                    v-if="canRemove"
                    size="sm"
                    variant="ghost"
                    class="h-8 px-2 text-xs text-muted-foreground hover:text-destructive-text"
                    title="Xoá video (vào thùng rác của app, khôi phục được)"
                    :data-testid="`fork-kho-remove-${video.id}`"
                    @click.stop="emit('remove')"
                    @keydown.enter.stop
                    @keydown.space.stop
                >
                    <IconTrash class="size-4" /> Xoá
                </Button>
            </div>
            <button
                v-if="video.status === 'failed' && video.can_retry"
                type="button"
                class="mt-1 inline-flex items-center justify-center gap-1.5 self-start rounded-md border bg-background px-3 py-1 text-xs font-medium shadow-xs transition hover:bg-muted disabled:opacity-60"
                :disabled="retrying"
                :data-testid="`fork-kho-retry-${video.id}`"
                @click.stop="retry"
                @keydown.enter.stop
                @keydown.space.stop
            >
                <IconRefresh
                    :class="cn('size-3.5', retrying && 'animate-spin')"
                />
                Thử lại
            </button>
        </div>
    </div>
</template>
