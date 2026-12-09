<script setup lang="ts">
// Nút "Mở thư mục": mở File Explorer ở chỗ video đang nằm (chọn sẵn file). Chỉ cần id video; đường dẫn lấy từ máy chủ.
import { IconFolderOpen } from '@tabler/icons-vue';
import { ref } from 'vue';
import { toast } from 'vue-sonner';

import { callJson } from '@/components/fork/kho/rieng';
import { cn } from '@/lib/utils';

const props = defineProps<{
    id: number;
    /** Đường dẫn đầy đủ để hiện trong chú thích khi rê chuột. */
    path?: string | null;
    /** Chỉ hiện biểu tượng (thẻ / hàng danh sách); mặc định có chữ "Mở thư mục". */
    icon?: boolean;
    class?: string;
}>();

const busy = ref(false);

const open = async () => {
    if (busy.value) {
        return;
    }

    busy.value = true;
    const r = await callJson<{ ok: boolean; message?: string; error?: string }>(
        'POST',
        `/auto/videos/${props.id}/mo-thu-muc`,
    );
    busy.value = false;

    if (!r.ok) {
        toast.error(r.data?.error ?? 'Không mở được thư mục');
    } else if (r.data?.message) {
        toast.warning(r.data.message);
    }
};
</script>

<template>
    <button
        type="button"
        :disabled="busy"
        :title="path ? `Mở thư mục: ${path}` : 'Mở thư mục chứa video'"
        :aria-label="'Mở thư mục chứa video'"
        :data-testid="`fork-open-folder-${id}`"
        :class="
            cn(
                'inline-flex shrink-0 items-center justify-center gap-1.5 rounded-md text-xs font-medium transition disabled:opacity-60',
                icon
                    ? 'size-8 rounded-full bg-background/90 text-foreground shadow-sm hover:bg-background'
                    : 'h-8 border bg-background px-3 text-foreground hover:bg-muted',
                props.class,
            )
        "
        @click.stop.prevent="open"
        @keydown.enter.stop
        @keydown.space.stop
    >
        <IconFolderOpen class="size-4" />
        <span v-if="!icon">Mở thư mục</span>
    </button>
</template>
