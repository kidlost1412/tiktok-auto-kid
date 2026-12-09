<script setup lang="ts">
// Một dòng trong bảng "Video đã đăng": ảnh bìa · sản phẩm & giờ đăng · lượt xem · tim · bình luận · chia sẻ · tương tác · mốc 24h/72h.
// Cả dòng bấm được để xem video: nút phủ kín dòng nằm DƯỚI nội dung (Tab + Enter/Space dùng được), còn link "Mở trên TikTok"
// là phần tử anh em của nút (không lồng <a> trong <button>). Màn hẹp (< lg) có dòng thứ hai: ♥ tim · 💬 bình luận · ↗ chia sẻ · tương tác.
import {
    IconExternalLink,
    IconHeart,
    IconMessageCircle,
    IconShare3,
} from '@tabler/icons-vue';
import { computed } from 'vue';

import CoverThumb from '@/components/fork/shared/CoverThumb.vue';
import OpenFolderButton from '@/components/fork/shared/OpenFolderButton.vue';
import SourceBadge from '@/components/fork/shared/SourceBadge.vue';
import { fmtCompact, fmtNum } from '@/components/fork/shared/status';
import type { StatVideo } from '@/components/fork/so-lieu/types';
import { openVideo } from '@/components/fork/viewer';
import dayjs from '@/dayjs';
import { cn } from '@/lib/utils';

const props = defineProps<{
    video: StatVideo;
    productName: string;
    /** Danh sách id đang hiển thị, để ←/→ trong khung xem. */
    ids?: number[];
    /** Lượt xem lớn nhất trong bảng, để vẽ thanh so sánh. */
    maxViews?: number;
    /** Lớp lưới cho màn rộng (cùng với dòng tiêu đề). */
    gridCls?: string;
}>();

const open = () => openVideo(props.ids ?? [props.video.id], props.video.id);
const pct = (n: number) =>
    `${Math.max(2, Math.min(100, (n / Math.max(1, props.maxViews ?? n)) * 100))}%`;
const label = computed(() =>
    props.video.has_metrics
        ? `Xem video ${props.productName} (${fmtNum(props.video.views)} lượt xem)`
        : `Xem video ${props.productName}`,
);
const rate = computed(() =>
    props.video.engagement > 0
        ? `${props.video.engagement.toLocaleString('vi-VN')}%`
        : '—',
);
</script>

<template>
    <li
        :class="
            cn(
                'relative isolate grid cursor-pointer grid-cols-[28px_minmax(0,1fr)_auto] items-center gap-x-4 gap-y-2 px-5 py-2 transition-colors hover:bg-accent/40 lg:min-h-14 lg:gap-x-3 xl:gap-x-4',
                gridCls ??
                    'lg:grid-cols-[28px_minmax(180px,1.5fr)_minmax(100px,1fr)_110px_repeat(3,60px)_72px_72px_28px] xl:grid-cols-[28px_minmax(200px,1.5fr)_minmax(150px,1fr)_130px_repeat(3,64px)_76px_88px_28px]',
            )
        "
        :data-testid="`fork-so-lieu-video-${video.id}`"
        @click="open"
    >
        <!-- Nút phủ kín dòng, nằm dưới nội dung: bấm vào khoảng trống hay Tab + Enter/Space đều mở video -->
        <button
            type="button"
            class="absolute inset-0 -z-10 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
            :aria-label="label"
        />

        <CoverThumb
            :id="video.id"
            :fallback="video.product_image"
            class="h-10 w-7 rounded-md"
        />

        <div class="min-w-0">
            <div class="flex min-w-0 items-center gap-2">
                <span class="truncate text-[0.8438rem] font-medium">{{
                    productName
                }}</span>
                <span
                    v-if="video.quy_cach"
                    class="shrink-0 text-[0.75rem] text-muted-foreground"
                    >{{ video.quy_cach }}</span
                >
                <SourceBadge :source="video.source" />
                <OpenFolderButton
                    :id="video.id"
                    :path="video.path"
                    icon
                    class="size-6 bg-transparent text-muted-foreground shadow-none hover:bg-accent hover:text-foreground"
                />
            </div>
            <div class="truncate text-[0.75rem] text-muted-foreground">
                {{ dayjs(video.posted_at).format('HH:mm DD/MM')
                }}<template v-if="video.channel">
                    · {{ video.channel }}</template
                >
            </div>
            <div
                v-if="video.goc || video.giong"
                class="mt-1 flex min-w-0 gap-1 overflow-hidden lg:hidden"
            >
                <span
                    v-for="t in [video.goc, video.giong].filter(Boolean)"
                    :key="String(t)"
                    class="truncate rounded-md bg-muted px-1.5 text-[0.7188rem] leading-5 text-muted-foreground"
                    >{{ t }}</span
                >
            </div>
        </div>

        <!-- Dòng thứ hai (màn hẹp): tim · bình luận · chia sẻ · tỉ lệ tương tác -->
        <div
            v-if="video.has_metrics"
            class="col-start-2 row-start-2 flex min-w-0 flex-wrap items-center gap-x-1.5 text-[0.75rem] text-muted-foreground tabular-nums lg:hidden"
            data-testid="fork-so-lieu-video-line2"
        >
            <span
                ><IconHeart
                    class="inline size-3.5 align-text-bottom"
                    aria-hidden="true"
                /><span class="sr-only">Tim </span>
                {{ fmtCompact(video.likes) }}</span
            >
            <span aria-hidden="true">·</span>
            <span
                ><IconMessageCircle
                    class="inline size-3.5 align-text-bottom"
                    aria-hidden="true"
                /><span class="sr-only">Bình luận </span>
                {{ fmtCompact(video.comments) }}</span
            >
            <span aria-hidden="true">·</span>
            <span
                ><IconShare3
                    class="inline size-3.5 align-text-bottom"
                    aria-hidden="true"
                /><span class="sr-only">Chia sẻ </span>
                {{ fmtCompact(video.shares) }}</span
            >
            <span aria-hidden="true">·</span>
            <span><span class="sr-only">Tỉ lệ tương tác </span>{{ rate }}</span>
        </div>

        <!-- Góc · giọng (màn rộng) -->
        <div class="hidden min-w-0 flex-wrap gap-1 lg:flex">
            <span
                v-for="t in [video.goc, video.giong].filter(Boolean)"
                :key="String(t)"
                class="max-w-full truncate rounded-md bg-muted px-1.5 text-[0.7188rem] leading-5 text-muted-foreground"
                >{{ t }}</span
            >
            <span
                v-if="!video.goc && !video.giong"
                class="text-[0.75rem] text-muted-foreground"
                >—</span
            >
        </div>

        <!-- Lượt xem -->
        <div v-if="video.has_metrics" class="min-w-0 text-right lg:text-left">
            <div class="text-[0.875rem] font-semibold tabular-nums">
                {{ fmtNum(video.views) }}
            </div>
            <div
                class="mt-1 hidden h-1 w-full overflow-hidden rounded-full bg-muted lg:block"
            >
                <div
                    class="h-full rounded-full bg-primary/70"
                    :style="{ width: pct(video.views) }"
                />
            </div>
        </div>
        <div
            v-else
            class="text-right text-[0.75rem] text-muted-foreground lg:col-span-6 lg:text-left"
        >
            Chưa có số liệu (tiện ích thu mỗi giờ)
        </div>

        <template v-if="video.has_metrics">
            <span
                class="hidden items-center justify-end gap-1 text-[0.8125rem] text-muted-foreground tabular-nums lg:flex"
                title="Tim"
                ><IconHeart class="size-3.5" />{{
                    fmtCompact(video.likes)
                }}</span
            >
            <span
                class="hidden items-center justify-end gap-1 text-[0.8125rem] text-muted-foreground tabular-nums lg:flex"
                title="Bình luận"
                ><IconMessageCircle class="size-3.5" />{{
                    fmtCompact(video.comments)
                }}</span
            >
            <span
                class="hidden items-center justify-end gap-1 text-[0.8125rem] text-muted-foreground tabular-nums lg:flex"
                title="Chia sẻ"
                ><IconShare3 class="size-3.5" />{{
                    fmtCompact(video.shares)
                }}</span
            >
            <span
                class="hidden text-right text-[0.8125rem] tabular-nums lg:block"
                title="Tỉ lệ tương tác = (tim + bình luận + chia sẻ) / lượt xem"
                >{{ rate }}</span
            >
            <span
                class="hidden text-right text-[0.7188rem] leading-tight text-muted-foreground tabular-nums lg:block"
            >
                <span class="block"
                    >24h
                    <b class="font-medium text-foreground">{{
                        video.views_24h === null
                            ? '—'
                            : fmtCompact(video.views_24h)
                    }}</b></span
                >
                <span class="block"
                    >72h
                    <b class="font-medium text-foreground">{{
                        video.views_72h === null
                            ? '—'
                            : fmtCompact(video.views_72h)
                    }}</b></span
                >
            </span>
        </template>

        <!-- Link ngoài: hiện ở mọi cỡ màn hình (màn hẹp nằm dưới số lượt xem) -->
        <a
            v-if="video.link"
            :href="video.link"
            target="_blank"
            rel="noopener noreferrer"
            class="col-start-3 row-start-2 flex size-7 items-center justify-center justify-self-end rounded-md text-muted-foreground hover:bg-accent hover:text-foreground lg:col-start-auto lg:row-start-auto lg:justify-self-auto"
            title="Mở trên TikTok"
            :aria-label="`Mở video ${productName} trên TikTok`"
            @click.stop
        >
            <IconExternalLink class="size-4" />
        </a>
        <span v-else class="hidden lg:block" />
    </li>
</template>
