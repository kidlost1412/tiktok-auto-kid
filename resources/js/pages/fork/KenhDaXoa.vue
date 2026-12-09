<script setup lang="ts">
// Trang chỉ-xem "Kênh đã xoá": các kênh anh đã xoá khỏi app và lịch sử bài đã đăng của chúng (không còn ở đâu khác).
import { Link } from '@inertiajs/vue3';
import { IconArrowLeft, IconExternalLink, IconTrash } from '@tabler/icons-vue';

import AutoShell from '@/components/fork/shared/AutoShell.vue';
import CoverThumb from '@/components/fork/shared/CoverThumb.vue';
import EmptyState from '@/components/fork/shared/EmptyState.vue';
import OpenFolderButton from '@/components/fork/shared/OpenFolderButton.vue';
import { cardCls, fmtCompact } from '@/components/fork/shared/status';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import dayjs from '@/dayjs';
import { atHandle } from '@/lib/handle';

interface PostedVideo {
    id: number;
    path?: string | null;
    caption: string | null;
    posted_at: string | null;
    views: number | null;
    likes: number | null;
    comments: number | null;
    shares: number | null;
    link: string | null;
}

interface DeletedChannel {
    id: string;
    username: string | null;
    display_name: string | null;
    avatar_url: string | null;
    archived_at: string | null;
    videos: { total: number; items: PostedVideo[] };
}

defineProps<{ channels: DeletedChannel[] }>();

const stat = (n: number | null) => (n === null ? '—' : fmtCompact(n));
</script>

<template>
    <AutoShell
        title="Kênh đã xoá"
        description="Các kênh đã xoá khỏi app. Chỉ để xem lại lịch sử bài đã đăng; kênh không còn xuất hiện ở lịch, giỏ hàng hay Chrome."
        testid="fork-kenh-da-xoa-page"
    >
        <template #actions>
            <Link
                href="/auto"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-primary-text hover:underline"
            >
                <IconArrowLeft class="size-4" />
                Về Lịch đăng
            </Link>
        </template>

        <EmptyState
            v-if="!channels.length"
            :icon="IconTrash"
            title="Chưa xoá kênh nào"
            description="Kênh anh xoá khỏi app sẽ nằm ở đây cùng lịch sử bài đã đăng."
            class="mt-6"
        />

        <div v-else class="mt-6 flex flex-col gap-6">
            <section
                v-for="c in channels"
                :key="c.id"
                :class="[cardCls, 'overflow-hidden']"
                :data-testid="`fork-kenh-da-xoa-${c.id}`"
            >
                <header class="flex items-center gap-3 border-b px-5 py-4">
                    <Avatar class="size-11">
                        <AvatarImage
                            v-if="c.avatar_url"
                            :src="c.avatar_url"
                            alt=""
                        />
                        <AvatarFallback class="font-semibold">{{
                            (c.username ?? '?').slice(0, 1).toUpperCase()
                        }}</AvatarFallback>
                    </Avatar>
                    <div class="min-w-0 flex-1">
                        <div class="truncate text-[0.9375rem] font-semibold">
                            {{ atHandle(c.username ?? c.display_name) || '—' }}
                        </div>
                        <div
                            class="truncate text-[0.7812rem] text-muted-foreground"
                        >
                            Xoá ngày
                            {{
                                c.archived_at
                                    ? dayjs(c.archived_at).format(
                                          'DD/MM/YYYY HH:mm',
                                      )
                                    : '—'
                            }}
                            · {{ c.videos.total }} bài đã đăng
                        </div>
                    </div>
                </header>

                <ul v-if="c.videos.items.length" class="divide-y">
                    <li
                        v-for="v in c.videos.items"
                        :key="v.id"
                        class="flex items-center gap-4 px-5 py-3"
                    >
                        <CoverThumb :id="v.id" class="h-20 w-[45px]" />
                        <div class="min-w-0 flex-1">
                            <p class="line-clamp-2 text-sm">
                                {{ v.caption ?? '(không có caption)' }}
                            </p>
                            <p
                                class="mt-1 text-[0.7812rem] text-muted-foreground tabular-nums"
                            >
                                {{
                                    v.posted_at
                                        ? dayjs(v.posted_at).format(
                                              'HH:mm DD/MM/YYYY',
                                          )
                                        : '—'
                                }}
                            </p>
                        </div>
                        <dl
                            class="hidden shrink-0 grid-cols-4 gap-x-5 text-right text-[0.7812rem] tabular-nums sm:grid"
                        >
                            <div>
                                <dt class="text-muted-foreground">Xem</dt>
                                <dd class="font-medium">{{ stat(v.views) }}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Tim</dt>
                                <dd class="font-medium">{{ stat(v.likes) }}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Bình luận</dt>
                                <dd class="font-medium">
                                    {{ stat(v.comments) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Chia sẻ</dt>
                                <dd class="font-medium">
                                    {{ stat(v.shares) }}
                                </dd>
                            </div>
                        </dl>
                        <OpenFolderButton
                            :id="v.id"
                            :path="v.path"
                            icon
                            class="bg-transparent text-muted-foreground shadow-none hover:bg-accent hover:text-foreground"
                        />
                        <a
                            v-if="v.link"
                            :href="v.link"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="shrink-0 text-muted-foreground hover:text-foreground"
                            aria-label="Mở trên TikTok"
                        >
                            <IconExternalLink class="size-4" />
                        </a>
                    </li>
                </ul>
                <p v-else class="px-5 py-6 text-sm text-muted-foreground">
                    Kênh này chưa có bài nào đã đăng.
                </p>
                <p
                    v-if="c.videos.total > c.videos.items.length"
                    class="border-t px-5 py-3 text-center text-[0.7812rem] text-muted-foreground"
                >
                    Hiện {{ c.videos.items.length }} bài mới nhất trong
                    {{ c.videos.total }} bài.
                </p>
            </section>
        </div>
    </AutoShell>
</template>
