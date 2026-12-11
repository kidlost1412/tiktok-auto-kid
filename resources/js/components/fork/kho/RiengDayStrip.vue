<script setup lang="ts">
// "Kiểu đăng" của thư mục gốc đang xem: dải 7 ngày tới, mỗi ngày "Trộn" (mặc định) hoặc đúng một sản phẩm.
import { IconAlertTriangle, IconCheck } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';

import { callJson, type Folder, type PlanInfo } from '@/components/fork/kho/rieng';
import { cardCls } from '@/components/fork/shared/status';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import dayjs from '@/dayjs';
import { cn } from '@/lib/utils';

const props = defineProps<{ folder: Folder; info: PlanInfo | null }>();
const emit = defineEmits<{ changed: [] }>();

const plan = ref<Record<string, string>>({ ...(props.folder.day_plan ?? {}) });
watch(() => props.folder.day_plan, (p) => (plan.value = { ...(p ?? {}) }));

const openDay = ref<string | null>(null);
const days = computed(() =>
    Array.from({ length: 7 }, (_, i) => {
        const d = dayjs().add(i, 'day');

        return { date: d.format('YYYY-MM-DD'), label: i === 0 ? 'Hôm nay' : i === 1 ? 'Mai' : `${['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'][d.day()]} ${d.format('DD/MM')}` };
    }),
);

const products = computed(() => props.info?.products ?? []);
const nameOf = (code: string) => products.value.find((p) => p.code === code)?.name ?? code;
const waitingOf = (code: string) => products.value.find((p) => p.code === code)?.waiting ?? 0;
const planOf = (date: string) => plan.value[date] ?? 'mix';

const save = async (days: string[], value: string) => {
    openDay.value = null;
    const before = { ...plan.value };

    for (const d of days) {
        plan.value[d] = value;
    }

    const r = await callJson<{ ok: boolean; error?: string }>('PATCH', `/auto/kho/rieng/thu-muc/${props.folder.id}/ke-hoach`, {
        days: Object.fromEntries(days.map((d) => [d, value])),
    });

    if (r.ok) {
        emit('changed');
    } else {
        plan.value = before;
        toast.error(r.data?.error ?? 'Chưa lưu được, anh thử lại');
    }
};

// Dòng gợi ý dưới dải: ngày nào đăng riêng một sản phẩm thì nói rõ (kèm cảnh báo thiếu video), không thì "Trộn đều".
const hints = computed(() => {
    const out: { text: string; warn: boolean }[] = [];

    for (const d of days.value) {
        const p = planOf(d.date);

        if (p === 'mix') {
            continue;
        }

        const n = waitingOf(p);
        const per = props.info?.per_day ?? null;
        const short = per !== null && n < per;

        out.push({
            text:
                n === 0
                    ? `${d.label}: chỉ đăng ${nameOf(p)} nhưng hết video chờ, cả ngày sẽ trống`
                    : `${d.label}: chỉ đăng ${nameOf(p)} (${n} video chờ)${short ? `, các khung còn lại sẽ trống` : ''}`,
            warn: short || n === 0,
        });
    }

    if (!out.length) {
        out.push({ text: products.value.length ? `Trộn đều ${products.value.length} sản phẩm` : 'Chưa có video chờ đăng nào có sản phẩm', warn: false });
    }

    return out;
});
</script>

<template>
    <section :class="cn(cardCls, 'flex flex-col gap-2 p-3')" data-testid="fork-rieng-dayplan">
        <div class="flex flex-wrap items-center gap-2">
            <span class="pr-1 text-sm font-semibold text-muted-foreground" title="Mỗi ngày đăng trộn các sản phẩm, hoặc chỉ một sản phẩm">Kiểu đăng</span>
            <Popover v-for="d in days" :key="d.date" :open="openDay === d.date" @update:open="(o: boolean) => (openDay = o ? d.date : null)">
                <PopoverTrigger as-child>
                    <button
                        type="button"
                        :class="cn('flex items-center gap-1.5 rounded-lg border bg-background/60 px-2.5 py-1 text-sm transition hover:border-foreground/40 hover:bg-muted/60', planOf(d.date) !== 'mix' && 'border-primary bg-primary-subtle')"
                        :data-testid="`fork-rieng-dayplan-${d.date}`"
                    >
                        <span class="text-xs text-muted-foreground">{{ d.label }}</span>
                        <span class="max-w-32 truncate font-medium">{{ planOf(d.date) === 'mix' ? 'Trộn' : nameOf(planOf(d.date)) }}</span>
                    </button>
                </PopoverTrigger>
                <PopoverContent align="start" class="w-72 p-1">
                    <div class="px-2 py-1.5 text-xs text-muted-foreground">{{ d.label }} ({{ dayjs(d.date).format('DD/MM') }}) đăng kiểu nào?</div>
                    <button
                        type="button"
                        :class="cn('flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-muted', planOf(d.date) === 'mix' && 'bg-muted/70')"
                        :data-testid="`fork-rieng-dayplan-${d.date}-mix`"
                        @click="save([d.date], 'mix')"
                    >
                        <span class="min-w-0 flex-1">Trộn các sản phẩm</span>
                        <IconCheck v-if="planOf(d.date) === 'mix'" class="size-4 text-primary" />
                    </button>
                    <button
                        v-for="p in products"
                        :key="p.code"
                        type="button"
                        :class="cn('flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-muted', planOf(d.date) === p.code && 'bg-muted/70')"
                        :data-testid="`fork-rieng-dayplan-${d.date}-${p.code}`"
                        @click="save([d.date], p.code)"
                    >
                        <span class="min-w-0 flex-1 truncate">{{ p.name }}</span>
                        <span class="shrink-0 text-xs text-muted-foreground tabular-nums">{{ p.waiting }} video chờ</span>
                        <IconCheck v-if="planOf(d.date) === p.code" class="size-4 shrink-0 text-primary" />
                    </button>
                    <p v-if="!products.length" class="px-2 py-1.5 text-xs text-muted-foreground">Thư mục này chưa có video chờ nào có sản phẩm để chọn riêng.</p>
                    <Button size="sm" variant="ghost" class="mt-1 w-full justify-start" data-testid="fork-rieng-dayplan-all" @click="save(days.map((x) => x.date), planOf(d.date))">
                        Áp dụng cho cả 7 ngày
                    </Button>
                </PopoverContent>
            </Popover>
        </div>
        <ul class="flex flex-col gap-0.5 text-xs" data-testid="fork-rieng-dayplan-hint">
            <li v-for="h in hints" :key="h.text" :class="h.warn ? 'flex items-center gap-1 text-warning' : 'text-muted-foreground'">
                <IconAlertTriangle v-if="h.warn" class="size-3.5 shrink-0" />{{ h.text }}
            </li>
            <li v-if="!folder.account_id" class="text-warning">Thư mục này chưa chọn kênh đăng nên video chưa tự đăng (bấm tên kênh trên thư mục để chọn).</li>
        </ul>
    </section>
</template>
