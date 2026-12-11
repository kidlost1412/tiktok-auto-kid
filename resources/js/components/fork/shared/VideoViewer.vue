<script setup lang="ts">
// Khung xem video dùng chung cho mọi trang: phát video, caption + hashtag, sản phẩm, giỏ hàng, kênh, giờ đăng, số liệu.
// ←/→ chuyển video trong danh sách đang xem, Esc đóng. File đã dọn thì hiện ảnh bìa + "Mở trên TikTok".
import { Link, router } from '@inertiajs/vue3';
import {
    IconAlertTriangle,
    IconCalendarEvent,
    IconCalendarPlus,
    IconCheck,
    IconChevronLeft,
    IconChevronRight,
    IconCopy,
    IconExternalLink,
    IconEye,
    IconFolderShare,
    IconHeart,
    IconMessageCircle,
    IconBookmark,
    IconMovieOff,
    IconPencil,
    IconPlaylistAdd,
    IconRefresh,
    IconShare3,
    IconShoppingCart,
} from '@tabler/icons-vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { toast } from 'vue-sonner';

import {
    copyCaption,
    coverUrl,
    fmtDate,
    fmtTime,
    severityTone,
    videoUrl,
} from '@/components/fork/kho/kho';
import MoveToRiengDialog from '@/components/fork/kho/MoveToRiengDialog.vue';
import PostEditPanel from '@/components/fork/shared/PostEditPanel.vue';
import ProductThumb from '@/components/fork/shared/ProductThumb.vue';
import SourceBadge from '@/components/fork/shared/SourceBadge.vue';
import { fmtNum, toneClasses } from '@/components/fork/shared/status';
import StatusChip from '@/components/fork/shared/StatusChip.vue';
import {
    loadVideo,
    stepVideo,
    viewer,
    viewerActions,
} from '@/components/fork/viewer';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import OpenFolderButton from '@/components/fork/shared/OpenFolderButton.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

const entry = computed(() => viewer.cache[viewer.ids[viewer.index]]);
const video = computed(() =>
    entry.value && entry.value !== 'error' ? entry.value : null,
);
const total = computed(() => viewer.ids.length);
const hasPrev = computed(() => viewer.index > 0);
const hasNext = computed(() => viewer.index < total.value - 1);

const onKey = (e: KeyboardEvent) => {
    const t = e.target as HTMLElement | null;

    if (
        e.altKey ||
        e.ctrlKey ||
        e.metaKey ||
        (t && ['INPUT', 'TEXTAREA', 'SELECT', 'VIDEO'].includes(t.tagName))
    ) {
        return;
    }

    if (e.key === 'ArrowLeft' && hasPrev.value) {
        e.preventDefault();
        stepVideo(-1);
    } else if (e.key === 'ArrowRight' && hasNext.value) {
        e.preventDefault();
        stepVideo(1);
    }
};

watch(
    () => viewer.open,
    (open) => {
        if (open) {
            window.addEventListener('keydown', onKey);
        } else {
            window.removeEventListener('keydown', onKey);
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => window.removeEventListener('keydown', onKey));

// Tên hiển thị: video riêng chưa gắn sản phẩm thì dùng tên file (không có "sản phẩm hub").
const title = computed(() => {
    const v = video.value;

    if (!v) {
        return 'Video';
    }

    return v.rieng
        ? (v.rieng_product?.name ?? v.file_name)
        : (v.product ?? 'Video');
});

// Nút "Đăng / hẹn giờ" và "Thêm vào giỏ chờ" chỉ có ở video riêng chưa hẹn giờ, khi trang Kho riêng đang mở.
const canAct = computed(
    () =>
        !!video.value?.rieng &&
        !!video.value.rieng_selectable &&
        !!viewerActions.post,
);

// Video Xưởng làm: dời sang Kho riêng (hộp thoại tự kiểm tra tình trạng và hỏi các việc cần làm thêm).
const moveOpen = ref(false);
const moved = () => {
    viewer.open = false;
    router.reload();
};

const postThis = () => {
    const id = video.value?.id;

    if (id !== undefined && viewerActions.post) {
        viewer.open = false;
        viewerActions.post(id);
    }
};

// Sửa bài / bỏ xếp lịch: bài đã xếp mà chưa đăng, hoặc video AI vừa bỏ xếp lịch.
const player = ref<HTMLVideoElement | null>(null);
const playerTime = () => player.value?.currentTime ?? null;
const canEditPost = computed(() => {
    const v = video.value;

    return (
        !!v &&
        (v.status === 'scheduled' ||
            v.status === 'reserved' ||
            (v.status === 'new' && !!v.held))
    );
});

// Bài không đăng được: "Đăng lại" (bài hẹn giờ có lượt Chrome lỗi: giao lại Chrome) hoặc "Thử lại" (bài đã chốt lỗi: về kho).
const failure = computed(() => video.value?.failure ?? null);
const editPanel = ref<{ openEdit: () => void } | null>(null);
const retrying = ref(false);
const cartFix = computed(() => /^(product-|anchor-)/.test(failure.value?.code ?? ''));

const retryPost = () => {
    const v = video.value;
    const f = failure.value;

    if (!v || !f || retrying.value) {
        return;
    }

    retrying.value = true;
    router.post(
        f.kind === 'job'
            ? `/auto/videos/${v.id}/dang-lai`
            : `/auto/videos/${v.id}/thu-lai`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                retrying.value = false;
                void loadVideo(v.id, true);
            },
        },
    );
};

// "Đã giải quyết": ẩn bài lỗi khỏi khối ở Tổng quan; server không trả lỗi này nữa nên khung đỏ biến mất.
const resolveFailure = () => {
    const v = video.value;

    if (!v || retrying.value) {
        return;
    }

    retrying.value = true;
    router.post(
        `/auto/videos/${v.id}/da-giai-quyet`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                retrying.value = false;
                void loadVideo(v.id, true);
            },
        },
    );
};

const timeRow = computed<[string, string] | null>(() => {
    const v = video.value;

    if (!v) {
        return null;
    }

    if (v.status === 'posted' && v.posted_at) {
        return ['Đã đăng lúc', fmtTime(v.posted_at)];
    }

    if (v.scheduled_for) {
        return [
            v.on_tiktok_schedule || v.schedule_state === 'tiktok'
                ? 'Hẹn trên TikTok lúc'
                : v.schedule_state === 'uploading'
                  ? 'Đang gửi lên TikTok, hẹn lúc'
                  : v.schedule_state === 'direct'
                    ? 'Chưa lên TikTok · đăng thẳng lúc'
                    : v.schedule_state === 'in_app'
                      ? 'Chưa lên TikTok · giờ đăng'
                      : 'Giờ đăng dự kiến',
            fmtTime(v.scheduled_for),
        ];
    }

    return null;
});

// Video chờ đăng chưa có caption (hub chưa gửi): chủ app tự nhập caption + hashtag, hub không ghi đè lại.
const xsrf = () =>
    decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
const canWriteCaption = computed(() => {
    const v = video.value;

    return (
        !!v &&
        !v.rieng &&
        v.status === 'new' &&
        (!v.caption || !!v.caption_owner)
    );
});
const editingCaption = ref(false);
const capText = ref('');
const capTags = ref('');
const capError = ref('');
const capSaving = ref(false);
const showCaptionEditor = computed(
    () => canWriteCaption.value && (!video.value?.caption || editingCaption.value),
);

watch(
    () => [video.value?.id, editingCaption.value] as const,
    () => {
        capText.value = video.value?.caption ?? '';
        capTags.value = (video.value?.hashtags ?? []).join(' ');
        capError.value = '';
    },
    { immediate: true },
);

const saveCaption = async () => {
    const v = video.value;

    if (!v || capSaving.value) {
        return;
    }

    if (!capText.value.trim()) {
        capError.value = 'Hãy nhập caption.';

        return;
    }

    capSaving.value = true;
    capError.value = '';

    try {
        const r = await fetch(`/auto/kho/video/${v.id}/caption`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            body: JSON.stringify({
                caption: capText.value,
                hashtags: capTags.value.split(/[\s,]+/).filter(Boolean),
            }),
        });

        if (!r.ok) {
            const j = await r.json().catch(() => null);
            capError.value =
                j?.errors?.caption?.[0] ??
                j?.message ??
                'Không lưu được caption.';

            return;
        }

        editingCaption.value = false;
        toast.success('Đã lưu caption. Video sẽ được xếp lịch khi đủ điều kiện.');
        await loadVideo(v.id, true);
        router.reload({
            only: ['videos', 'blockers', 'counts', 'products', 'matrix'],
        });
    } catch {
        capError.value = 'Không lưu được caption, thử lại sau.';
    } finally {
        capSaving.value = false;
    }
};

// Sản phẩm đang tắt: bật lại ngay trong khung xem.
const enablingProduct = ref(false);
const enableProduct = () => {
    const v = video.value;

    if (!v?.product_code || enablingProduct.value) {
        return;
    }

    enablingProduct.value = true;
    router.patch(
        `/auto/products/${v.product_code}`,
        { enabled: true },
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                enablingProduct.value = false;
                void loadVideo(v.id, true);
            },
        },
    );
};

const statLine = computed(() => {
    const s = video.value?.stats;

    return s
        ? [
              { icon: IconHeart, label: 'Thích', value: s.likes },
              {
                  icon: IconMessageCircle,
                  label: 'Bình luận',
                  value: s.comments,
              },
              { icon: IconShare3, label: 'Chia sẻ', value: s.shares },
              { icon: IconBookmark, label: 'Lưu', value: s.saves ?? null },
              { icon: IconEye, label: '72h', value: s.views_72h ?? null },
          ].filter((x) => x.value !== null)
        : [];
});
</script>

<template>
    <Dialog :open="viewer.open" @update:open="viewer.open = $event">
        <DialogContent
            class="max-w-[calc(100vw-1.5rem)] gap-0 overflow-hidden p-0 sm:max-w-[1150px]"
            data-testid="fork-kho-dialog"
        >
            <DialogHeader class="sr-only">
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>Chi tiết video</DialogDescription>
            </DialogHeader>

            <div
                v-if="!video"
                class="flex h-72 items-center justify-center p-8 text-sm text-muted-foreground"
            >
                {{
                    entry === 'error'
                        ? 'Không tải được thông tin video này.'
                        : 'Đang tải…'
                }}
            </div>

            <div
                v-else
                class="grid max-h-[92vh] overflow-y-auto sm:grid-cols-[auto_minmax(0,1fr)] sm:overflow-hidden"
            >
                <!-- Trình phát: cao tới ~85% màn hình, giữ tỉ lệ 9:16 -->
                <div
                    class="relative flex items-center justify-center bg-black p-2 sm:max-h-[92vh]"
                >
                    <video
                        v-if="viewer.open && video.can_preview"
                        ref="player"
                        :key="video.id"
                        :src="videoUrl(video.id)"
                        :poster="
                            video.has_cover ? coverUrl(video.id) : undefined
                        "
                        controls
                        autoplay
                        playsinline
                        preload="metadata"
                        class="mx-auto aspect-[9/16] max-h-[60vh] w-auto max-w-full rounded-lg bg-black object-contain sm:h-[min(85vh,860px)] sm:max-h-none"
                    />
                    <div
                        v-else
                        class="relative mx-auto aspect-[9/16] max-h-[60vh] w-auto max-w-full overflow-hidden rounded-lg bg-zinc-900 sm:h-[min(85vh,860px)] sm:max-h-none"
                    >
                        <img
                            v-if="video.has_cover"
                            :src="coverUrl(video.id)"
                            alt=""
                            class="size-full object-cover opacity-60"
                        />
                        <div
                            class="absolute inset-0 flex flex-col items-center justify-center gap-3 p-5 text-center text-sm text-white"
                        >
                            <IconMovieOff class="size-9 opacity-80" />
                            <span class="opacity-90"
                                >File video đã được dọn khỏi máy.</span
                            >
                            <Button
                                v-if="video.tiktok_link"
                                as-child
                                size="sm"
                                variant="secondary"
                            >
                                <a
                                    :href="video.tiktok_link"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    ><IconExternalLink class="size-4" /> Mở trên
                                    TikTok</a
                                >
                            </Button>
                        </div>
                    </div>
                </div>

                <!-- Thông tin -->
                <div
                    class="flex min-w-0 flex-col gap-4 p-5 text-[0.9375rem] sm:max-h-[92vh] sm:overflow-y-auto sm:p-6 [&_dl]:text-[0.9375rem]"
                >
                    <div class="flex items-start gap-3 pr-8">
                        <ProductThumb
                            :src="
                                video.rieng
                                    ? video.rieng_product?.image
                                    : video.product_image
                            "
                            class="size-12 rounded-lg"
                        />
                        <div class="min-w-0 flex-1">
                            <div class="flex min-w-0 items-center gap-2">
                                <h2
                                    class="truncate text-lg font-semibold"
                                    :title="title"
                                >
                                    {{ title }}
                                </h2>
                                <SourceBadge :source="video.source" />
                            </div>
                            <p
                                v-if="video.quy_cach"
                                class="truncate text-sm text-muted-foreground"
                            >
                                {{ video.quy_cach }}
                            </p>
                        </div>
                        <StatusChip :status="video.status" class="mt-0.5" />
                    </div>

                    <!-- Mở thư mục chứa file (File Explorer) -->
                    <div class="flex min-w-0 items-center gap-2">
                        <OpenFolderButton :id="video.id" :path="video.path" />
                        <span
                            v-if="video.path"
                            class="min-w-0 truncate text-xs text-muted-foreground"
                            :title="video.path"
                            >{{ video.path }}</span
                        >
                    </div>

                    <!-- Việc chính của video riêng -->
                    <div
                        v-if="canAct"
                        class="flex flex-wrap gap-2"
                        data-testid="fork-viewer-rieng-actions"
                    >
                        <Button
                            data-testid="fork-viewer-post"
                            @click="postThis"
                        >
                            <IconCalendarPlus class="size-4" />
                            Đăng / hẹn giờ video này
                        </Button>
                        <Button
                            variant="outline"
                            data-testid="fork-viewer-queue"
                            @click="viewerActions.toggleQueue?.(video.id)"
                        >
                            <IconCheck
                                v-if="viewerActions.isQueued?.(video.id)"
                                class="size-4"
                            />
                            <IconPlaylistAdd v-else class="size-4" />
                            {{
                                viewerActions.isQueued?.(video.id)
                                    ? 'Đã trong giỏ chờ đăng (bấm để bỏ)'
                                    : 'Thêm vào giỏ chờ đăng'
                            }}
                        </Button>
                    </div>

                    <div
                        v-if="video.source === 'hub'"
                        class="flex flex-wrap gap-2"
                        data-testid="fork-viewer-hub-actions"
                    >
                        <Button
                            variant="outline"
                            data-testid="fork-viewer-move"
                            @click="moveOpen = true"
                        >
                            <IconFolderShare class="size-4" />
                            Chuyển sang Kho riêng
                        </Button>
                    </div>

                    <div
                        v-if="video.duplicate"
                        class="flex items-start gap-2 rounded-lg border border-l-2 border-l-amber-500 bg-muted/50 p-3 text-sm text-foreground"
                        data-testid="fork-viewer-duplicate"
                    >
                        <IconAlertTriangle
                            class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400"
                        />
                        <span>
                            {{ video.duplicate.text }}
                            <a
                                v-if="video.duplicate.link"
                                :href="video.duplicate.link"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-medium underline"
                                >(mở link)</a
                            >
                        </span>
                    </div>

                    <div
                        v-if="total > 1"
                        class="flex items-center gap-1 text-sm text-muted-foreground"
                    >
                        <Button
                            size="icon"
                            variant="outline"
                            class="size-8"
                            :disabled="!hasPrev"
                            aria-label="Video trước (phím ←)"
                            title="Video trước (←)"
                            @click="stepVideo(-1)"
                        >
                            <IconChevronLeft class="size-4" />
                        </Button>
                        <span class="min-w-14 text-center tabular-nums"
                            >{{ viewer.index + 1 }} / {{ total }}</span
                        >
                        <Button
                            size="icon"
                            variant="outline"
                            class="size-8"
                            :disabled="!hasNext"
                            aria-label="Video sau (phím →)"
                            title="Video sau (→)"
                            @click="stepVideo(1)"
                        >
                            <IconChevronRight class="size-4" />
                        </Button>
                        <span class="ml-2 hidden text-xs sm:inline"
                            >Phím ← → chuyển video · Esc đóng</span
                        >
                    </div>

                    <!-- Bài không đăng được: lý do + việc làm được -->
                    <div
                        v-if="failure"
                        :class="cn('flex flex-col gap-2 rounded-lg border p-3 text-sm', toneClasses.danger.box)"
                        data-testid="fork-viewer-failure"
                    >
                        <div class="flex items-start gap-2">
                            <IconAlertTriangle class="mt-0.5 size-4 shrink-0" />
                            <div class="min-w-0">
                                <p class="font-semibold">
                                    {{ failure.state === 'uncertain' ? 'Chưa rõ bài đã lên chưa' : 'Bài không đăng được' }}
                                </p>
                                <p data-testid="fork-viewer-failure-reason">{{ failure.title }}</p>
                                <p class="mt-0.5 opacity-90">{{ failure.fix }}</p>
                                <p v-if="!failure.can_retry && failure.retry_note" class="mt-1 text-xs opacity-80">
                                    {{ failure.retry_note }}
                                </p>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2 pl-6">
                            <Button
                                v-if="failure.can_retry"
                                size="sm"
                                :disabled="retrying"
                                data-testid="fork-viewer-failure-retry"
                                @click="retryPost"
                            >
                                <Spinner v-if="retrying" class="size-4" />
                                <IconRefresh v-else class="size-4" />
                                {{ failure.kind === 'job' ? 'Đăng lại' : 'Thử lại' }}
                            </Button>
                            <Button
                                v-if="canEditPost"
                                size="sm"
                                variant="outline"
                                class="bg-background text-foreground"
                                data-testid="fork-viewer-failure-edit"
                                @click="editPanel?.openEdit()"
                            >
                                <IconPencil class="size-4" /> Sửa bài
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                class="bg-background text-foreground"
                                :disabled="retrying"
                                data-testid="fork-viewer-failure-resolve"
                                @click="resolveFailure"
                            >
                                <IconCheck class="size-4" /> Đã giải quyết
                            </Button>
                            <Button v-if="cartFix" as-child size="sm" variant="outline" class="bg-background text-foreground">
                                <Link href="/auto/gio-hang" @click="viewer.open = false">
                                    <IconShoppingCart class="size-4" /> Đổi giỏ hàng
                                </Link>
                            </Button>
                        </div>
                    </div>

                    <div
                        v-if="video.readiness"
                        :class="
                            cn(
                                'rounded-lg border p-3 text-sm',
                                toneClasses[
                                    severityTone[video.readiness.severity] ??
                                        'neutral'
                                ].box,
                            )
                        "
                        data-testid="fork-kho-dialog-readiness"
                    >
                        {{ video.readiness.reason }}
                        <Button
                            v-if="
                                video.readiness.code === 'product_off' &&
                                video.product_code
                            "
                            size="sm"
                            variant="outline"
                            class="mt-2 bg-background text-foreground"
                            :disabled="enablingProduct"
                            data-testid="fork-viewer-enable-product"
                            @click="enableProduct"
                        >
                            <Spinner v-if="enablingProduct" class="size-4" />
                            Bật lại sản phẩm
                        </Button>
                    </div>
                    <div
                        v-else-if="video.reason && !failure"
                        :class="
                            cn(
                                'rounded-lg border p-3 text-sm',
                                toneClasses[
                                    video.status === 'failed'
                                        ? 'danger'
                                        : 'warn'
                                ].box,
                            )
                        "
                    >
                        {{ video.reason }}
                    </div>

                    <PostEditPanel
                        v-if="canEditPost"
                        ref="editPanel"
                        :key="`edit-${video.id}`"
                        :video-id="video.id"
                        :current-time="video.can_preview ? playerTime : undefined"
                    />

                    <dl
                        class="grid grid-cols-[auto_1fr] items-center gap-x-4 gap-y-2 text-sm"
                    >
                        <template v-if="video.rieng">
                            <dt class="text-muted-foreground">Sản phẩm</dt>
                            <dd
                                class="flex min-w-0 items-center gap-1.5 font-medium"
                            >
                                <Link
                                    v-if="video.rieng_product"
                                    href="/auto/gio-hang"
                                    class="truncate text-primary-text underline-offset-4 hover:underline"
                                    title="Xem sản phẩm trong Giỏ hàng"
                                    @click="viewer.open = false"
                                    >{{ video.rieng_product.name }}</Link
                                >
                                <span v-else class="text-muted-foreground"
                                    >Chưa gắn sản phẩm — chọn khi đăng</span
                                >
                            </dd>
                        </template>
                        <dt class="text-muted-foreground">Giỏ hàng</dt>
                        <dd
                            class="flex min-w-0 items-center gap-1.5 font-medium"
                        >
                            <IconShoppingCart
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="truncate">{{
                                video.cart_name ?? '—'
                            }}</span>
                        </dd>
                        <template v-if="video.music">
                            <dt class="text-muted-foreground">Nhạc</dt>
                            <dd
                                class="min-w-0 truncate font-medium"
                                :title="video.music"
                                data-testid="fork-viewer-music"
                            >
                                ♪ {{ video.music }}
                            </dd>
                        </template>
                        <dt class="text-muted-foreground">Kênh</dt>
                        <dd
                            class="flex min-w-0 items-center gap-1.5 font-medium"
                        >
                            <Avatar
                                v-if="video.channel"
                                :src="video.channel_avatar ?? null"
                                :name="video.channel.replace(/^@+/, '')"
                                class="size-5 rounded-full"
                                fallback-class="bg-secondary text-xs font-medium"
                            />
                            <span
                                :class="
                                    cn(
                                        'truncate',
                                        !video.channel &&
                                            'font-normal text-muted-foreground',
                                    )
                                "
                                >{{ video.channel ?? 'Chưa xếp kênh' }}</span
                            >
                        </dd>
                        <template v-if="timeRow">
                            <dt class="text-muted-foreground">
                                {{ timeRow[0] }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                {{ timeRow[1] }}
                            </dd>
                        </template>
                        <dt class="text-muted-foreground">
                            {{
                                video.rieng
                                    ? 'Thư mục / ngày làm'
                                    : 'Góc / ngày làm'
                            }}
                        </dt>
                        <dd class="font-medium">
                            {{
                                (video.rieng ? video.folder : video.goc) ??
                                (video.rieng ? '—' : 'Không rõ góc')
                            }}
                            · {{ fmtDate(video.ngay_lam) ?? '—' }}
                        </dd>
                    </dl>

                    <!-- Số liệu -->
                    <div
                        v-if="video.status === 'posted'"
                        class="grid grid-cols-2 gap-2 rounded-xl border bg-muted/30 p-3 sm:grid-cols-4"
                    >
                        <template v-if="video.stats">
                            <div class="flex flex-col">
                                <span class="text-xs text-muted-foreground"
                                    >Lượt xem</span
                                >
                                <span
                                    class="text-base font-semibold tabular-nums"
                                    >{{ fmtNum(video.stats.views) }}</span
                                >
                            </div>
                            <div
                                v-for="s in statLine"
                                :key="s.label"
                                class="flex flex-col"
                            >
                                <span class="text-xs text-muted-foreground">{{
                                    s.label
                                }}</span>
                                <span
                                    class="text-base font-semibold tabular-nums"
                                    >{{ fmtNum(s.value) }}</span
                                >
                            </div>
                        </template>
                        <span
                            v-else
                            class="col-span-full text-xs text-muted-foreground"
                            >Chưa có số liệu (tiện ích sẽ cập nhật sau).</span
                        >
                    </div>

                    <div
                        v-if="
                            video.stats &&
                            (video.stats.avg_watch_s != null ||
                                video.stats.finish_rate != null ||
                                video.stats.traffic?.length)
                        "
                        class="flex flex-col gap-1 rounded-xl border p-3 text-xs text-muted-foreground"
                        data-testid="fork-viewer-insight"
                    >
                        <div class="flex flex-wrap gap-x-4 gap-y-1">
                            <span v-if="video.stats.avg_watch_s != null"
                                >Xem TB:
                                <b class="text-foreground"
                                    >{{ video.stats.avg_watch_s }} giây</b
                                ></span
                            >
                            <span v-if="video.stats.finish_rate != null"
                                >Xem hết:
                                <b class="text-foreground"
                                    >{{ video.stats.finish_rate }}%</b
                                ></span
                            >
                            <span v-if="video.stats.new_followers != null"
                                >Người theo dõi mới:
                                <b class="text-foreground">{{
                                    video.stats.new_followers
                                }}</b></span
                            >
                        </div>
                        <div
                            v-if="video.stats.traffic?.length"
                            class="flex flex-wrap gap-x-4 gap-y-1"
                        >
                            <span v-for="t in video.stats.traffic" :key="t.key"
                                >{{ t.key }}:
                                <b class="text-foreground"
                                    >{{ Math.round(t.value * 100) }}%</b
                                ></span
                            >
                        </div>
                        <span v-if="video.stats.collected_at"
                            >Cập nhật lúc
                            {{ fmtTime(video.stats.collected_at) }}</span
                        >
                    </div>

                    <div
                        v-if="video.comments && video.comments.total > 0"
                        class="flex flex-col gap-2"
                        data-testid="fork-viewer-comments"
                    >
                        <span class="text-sm font-semibold"
                            >Bình luận ({{ video.comments.total
                            }}<template v-if="video.comments.buy"
                                >, {{ video.comments.buy }} hỏi mua</template
                            >)</span
                        >
                        <ul
                            class="flex max-h-48 flex-col gap-1.5 overflow-y-auto"
                        >
                            <li
                                v-for="c in video.comments.rows"
                                :key="c.id"
                                class="rounded-lg bg-muted p-2 text-sm"
                            >
                                <span class="font-medium">{{
                                    c.author || 'Ẩn danh'
                                }}</span>
                                <Badge
                                    v-if="c.buy"
                                    variant="outline"
                                    class="ml-1.5"
                                    >Hỏi mua</Badge
                                >
                                <span
                                    class="ml-1.5 text-xs text-muted-foreground"
                                    >{{ fmtTime(c.at) }}</span
                                >
                                <p class="break-words whitespace-pre-line">
                                    {{ c.text }}
                                </p>
                            </li>
                        </ul>
                    </div>

                    <Link
                        v-if="
                            video.rieng &&
                            (video.status === 'scheduled' ||
                                video.status === 'reserved')
                        "
                        href="/auto"
                        class="inline-flex w-fit items-center gap-1.5 text-sm font-medium text-primary-text underline-offset-4 hover:underline"
                        data-testid="fork-viewer-schedule-link"
                        @click="viewer.open = false"
                    >
                        <IconCalendarEvent class="size-4" /> Xem trong Tổng quan
                        & Lịch
                    </Link>

                    <a
                        v-if="video.tiktok_link"
                        :href="video.tiktok_link"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex w-fit items-center gap-1.5 text-sm font-medium text-primary-text underline-offset-4 hover:underline"
                    >
                        <IconExternalLink class="size-4" /> Mở trên TikTok
                    </a>

                    <div class="flex flex-col gap-2">
                        <div class="flex items-center justify-between">
                            <span class="text-sm font-semibold"
                                >Caption và hashtag</span
                            >
                            <Button
                                v-if="
                                    !showCaptionEditor &&
                                    canWriteCaption &&
                                    video.caption
                                "
                                size="sm"
                                variant="outline"
                                data-testid="fork-viewer-caption-edit"
                                @click="editingCaption = true"
                            >
                                <IconPencil class="size-4" />
                                Sửa
                            </Button>
                            <Button
                                v-if="video.caption || video.hashtags.length"
                                size="sm"
                                variant="outline"
                                @click="copyCaption(video)"
                            >
                                <IconCopy class="size-4" />
                                Chép
                            </Button>
                        </div>
                        <div
                            v-if="showCaptionEditor"
                            class="flex flex-col gap-2"
                            data-testid="fork-viewer-caption-form"
                        >
                            <p class="text-xs text-muted-foreground">
                                Hub chưa gửi caption. Anh nhập tay ở đây: video
                                sẽ tự được xếp lịch, và hub không ghi đè lại
                                caption anh đã nhập.
                            </p>
                            <textarea
                                v-model="capText"
                                rows="4"
                                maxlength="2200"
                                class="min-h-24 w-full resize-y rounded-md border bg-background px-3 py-2 text-sm leading-relaxed shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                placeholder="Caption cho video này"
                                data-testid="fork-viewer-caption-input"
                            />
                            <Input
                                v-model="capTags"
                                placeholder="Hashtag, cách nhau bằng dấu cách: #nongnghiep #raucu"
                                data-testid="fork-viewer-hashtags-input"
                            />
                            <p
                                v-if="capError"
                                class="text-sm text-destructive"
                                role="alert"
                            >
                                {{ capError }}
                            </p>
                            <div class="flex gap-2">
                                <Button
                                    size="sm"
                                    :disabled="capSaving"
                                    data-testid="fork-viewer-caption-save"
                                    @click="saveCaption"
                                >
                                    <Spinner v-if="capSaving" class="size-4" />
                                    Lưu caption
                                </Button>
                                <Button
                                    v-if="editingCaption"
                                    size="sm"
                                    variant="outline"
                                    @click="editingCaption = false"
                                >
                                    Huỷ
                                </Button>
                            </div>
                        </div>
                        <p
                            v-else-if="video.caption"
                            class="max-h-40 overflow-y-auto rounded-lg bg-muted p-3 text-sm leading-relaxed whitespace-pre-wrap"
                        >
                            {{ video.caption }}
                        </p>
                        <p
                            v-else
                            class="rounded-lg bg-muted p-3 text-sm text-muted-foreground"
                        >
                            Chưa có caption.
                        </p>
                        <div
                            v-if="video.hashtags.length"
                            class="flex flex-wrap gap-1.5"
                        >
                            <Badge
                                v-for="t in video.hashtags"
                                :key="t"
                                variant="outline"
                                >{{ t }}</Badge
                            >
                        </div>
                    </div>

                    <p class="truncate text-xs text-muted-foreground">
                        {{ video.file_name }}
                    </p>

                    <MoveToRiengDialog
                        v-if="video.source === 'hub'"
                        v-model:open="moveOpen"
                        :ids="[video.id]"
                        @done="moved"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
