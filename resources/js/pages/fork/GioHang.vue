<script setup lang="ts">
// Trang riêng của bản Việt hoá: chọn sản phẩm TikTok Shop cho từng sản phẩm của hub, từng quy cách, trên từng kênh.
// Phần thân (thanh kênh, lấy sản phẩm shop, tóm tắt, bảng, hộp thoại) nằm ở CartTable — dùng chung với bàn Chủ quầy.
// Chữ trên trang viết thẳng bằng tiếng Việt (không qua lang/en).
import { router } from '@inertiajs/vue3';
import { IconCopy, IconHash, IconPlus } from '@tabler/icons-vue';
import { ref } from 'vue';

import CartTable from '@/components/fork/gio-hang/CartTable.vue';
import type {
    Persona,
    PersonaDefault,
    Row,
    ShopProduct,
    Sync,
} from '@/components/fork/gio-hang/types';
import AutoShell from '@/components/fork/shared/AutoShell.vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    channels: {
        id: string;
        username: string | null;
        display_name: string | null;
        avatar_url?: string | null;
    }[];
    selected: string | null;
    sync: Sync | null;
    products: ShopProduct[];
    rows: Row[];
    name_max: number;
    sync_ttl_minutes: number;
    personalise?: Record<string, Persona>;
    personalise_default?: PersonaDefault;
    sample_hidden?: boolean;
    merge_targets?: { code: string; name: string }[];
    name_short_max?: number;
    /** Máy tự gắn giỏ theo sản phẩm Shop chọn trong hub (mặc định bật). */
    auto_attach?: boolean;
}>();

const setAutoAttach = (on: boolean) => {
    router.patch(
        '/auto/gio-hang/tu-gan',
        { enabled: on },
        { preserveScroll: true, only: ['auto_attach'] },
    );
};

const table = ref<InstanceType<typeof CartTable> | null>(null);
</script>

<template>
    <AutoShell
        title="Giỏ hàng"
        description="Gắn sản phẩm TikTok Shop cho video của từng sản phẩm, theo từng kênh. Sản phẩm chưa chọn giỏ thì video được giữ trong kho."
        testid="fork-gio-hang-page"
    >
        <template v-if="channels.length" #actions>
            <Button
                v-if="channels.length > 1"
                variant="outline"
                data-testid="fork-gio-hang-copy-open"
                @click="table?.openCopy()"
            >
                <IconCopy class="size-4" />
                Sao chép giỏ sang kênh khác…
            </Button>
            <Button
                variant="outline"
                data-testid="fork-personalise-default"
                @click="table?.openDefault()"
            >
                <IconHash class="size-4" />
                Hashtag mặc định{{
                    personalise_default?.tags.length
                        ? ` (${personalise_default.tags.length})`
                        : ''
                }}
            </Button>
            <Button data-testid="fork-gio-hang-add" @click="table?.openAdd()">
                <IconPlus class="size-4" />
                Thêm sản phẩm
            </Button>
        </template>

        <label
            class="mb-3 flex w-fit cursor-pointer items-center gap-2 text-sm"
            data-testid="fork-gio-hang-auto-attach"
        >
            <input
                type="checkbox"
                class="size-4 accent-[var(--primary)]"
                :checked="props.auto_attach !== false"
                @change="
                    setAutoAttach(($event.target as HTMLInputElement).checked)
                "
            />
            <span
                >Máy tự gắn giỏ theo sản phẩm Shop đã chọn trong hub
                <span class="text-muted-foreground"
                    >(tắt thì chỉ giỏ anh tự chọn mới được dùng)</span
                ></span
            >
        </label>

        <CartTable
            ref="table"
            :channels="channels"
            :selected="selected"
            :sync="sync"
            :products="products"
            :rows="rows"
            :name_max="name_max"
            :sync_ttl_minutes="sync_ttl_minutes"
            :personalise="personalise"
            :personalise_default="personalise_default"
            :sample_hidden="sample_hidden"
            :merge_targets="merge_targets"
            :name_short_max="name_short_max"
        />
    </AutoShell>
</template>
