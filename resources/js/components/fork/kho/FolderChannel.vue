<script setup lang="ts">
// Kênh đăng của một thư mục gốc: logo + @tên kênh; bấm mở danh sách kênh TikTok của anh (hoặc "Chưa chọn").
import { IconCheck } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';

import { callJson, type Folder, type TiktokAccount } from '@/components/fork/kho/rieng';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';

const props = defineProps<{ folder: Folder; accounts: TiktokAccount[] }>();
const emit = defineEmits<{ changed: [] }>();

const open = ref(false);
const selected = computed(() => props.accounts.find((a) => a.id === props.folder.account_id) ?? null);
const initial = (name: string) => name.replace(/^@/, '').slice(0, 1).toUpperCase() || '?';

const choose = async (id: string | null) => {
    open.value = false;

    if (id === (props.folder.account_id ?? null)) {
        return;
    }

    const r = await callJson<{ ok: boolean; error?: string }>('PATCH', `/auto/kho/rieng/thu-muc/${props.folder.id}/kenh`, { social_account_id: id });

    if (r.ok) {
        emit('changed');
    } else {
        toast.error(r.data?.error ?? 'Chưa lưu được kênh, anh thử lại');
    }
};
</script>

<template>
    <Popover v-model:open="open">
        <PopoverTrigger as-child>
            <button
                type="button"
                class="flex min-w-0 items-center gap-1.5 self-stretch border-l px-2 text-xs hover:bg-muted/60"
                :title="selected ? `Video trong thư mục này tự đăng lên ${selected.name}. Bấm để đổi kênh.` : 'Chưa chọn kênh: video trong thư mục này sẽ không tự đăng. Bấm để chọn.'"
                :data-testid="`fork-rieng-folder-channel-${folder.id}`"
            >
                <template v-if="selected">
                    <Avatar class="size-5 shrink-0">
                        <AvatarImage v-if="selected.avatar_url" :src="selected.avatar_url" alt="" />
                        <AvatarFallback class="text-[10px] font-semibold">{{ initial(selected.name) }}</AvatarFallback>
                    </Avatar>
                    <span class="max-w-44 truncate font-medium">{{ selected.name }}</span>
                </template>
                <span v-else class="whitespace-nowrap text-warning">Chưa chọn kênh</span>
            </button>
        </PopoverTrigger>
        <PopoverContent align="end" class="w-64 p-1">
            <div class="px-2 py-1.5 text-xs text-muted-foreground">Kênh đăng của thư mục "{{ folder.name }}"</div>
            <ul class="flex max-h-72 flex-col overflow-y-auto">
                <li v-for="a in accounts" :key="a.id">
                    <button
                        type="button"
                        :class="cn('flex w-full items-center gap-2.5 rounded-md px-2 py-1.5 text-left text-sm hover:bg-muted', a.id === folder.account_id && 'bg-muted/70')"
                        :data-testid="`fork-rieng-folder-channel-${folder.id}-${a.id}`"
                        @click="choose(a.id)"
                    >
                        <Avatar class="size-7 shrink-0">
                            <AvatarImage v-if="a.avatar_url" :src="a.avatar_url" alt="" />
                            <AvatarFallback class="text-xs font-semibold">{{ initial(a.name) }}</AvatarFallback>
                        </Avatar>
                        <span class="min-w-0 flex-1 truncate font-medium">{{ a.name }}</span>
                        <IconCheck v-if="a.id === folder.account_id" class="size-4 shrink-0 text-primary" />
                    </button>
                </li>
                <li>
                    <button
                        type="button"
                        :class="cn('flex w-full items-center gap-2.5 rounded-md px-2 py-1.5 text-left text-sm text-muted-foreground hover:bg-muted', !folder.account_id && 'bg-muted/70')"
                        :data-testid="`fork-rieng-folder-channel-${folder.id}-none`"
                        @click="choose(null)"
                    >
                        <span class="min-w-0 flex-1 pl-1">Chưa chọn</span>
                        <IconCheck v-if="!folder.account_id" class="size-4 shrink-0 text-primary" />
                    </button>
                </li>
            </ul>
        </PopoverContent>
    </Popover>
</template>
