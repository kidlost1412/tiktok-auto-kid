<script setup lang="ts">
// Hộp "Kho nhạc" của Kho riêng: kho nhạc chung (sub = null), hoặc kho nhạc riêng của một thư mục con (sub = {folder, dir}).
// Mỗi video được ghép nhạc khi đăng sẽ bốc ngẫu nhiên một bài trong kho. Thay hẳn = tắt tiếng gốc, chỉ còn nhạc. Trộn = giữ tiếng gốc, nhạc nhỏ đi theo mức dB chọn.
import { IconFolderOpen, IconMusic } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { toast } from 'vue-sonner';

import { pickMusicDir } from '@/components/fork/kho/music';
import { callJson, type FolderMusic } from '@/components/fork/kho/rieng';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

const props = defineProps<{
    sub: { folder: number; dir: string; music: FolderMusic | null } | null;
}>();
const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ saved: [] }>();

const DEFAULT: FolderMusic = {
    dir: null,
    mode: 'mix',
    gain_db: -12,
};

const form = ref<FolderMusic>({ ...DEFAULT });
const tracks = ref<number | null>(null);
const picking = ref(false);
const saving = ref(false);
const error = ref('');
let alive = true;

onBeforeUnmount(() => {
    alive = false;
});

const countTracks = async () => {
    tracks.value = null;
    error.value = '';

    if (!form.value.dir) {
        return;
    }

    const r = await callJson<{ tracks: number }>(
        'POST',
        '/auto/kho/rieng/nhac/dem',
        { dir: form.value.dir },
    );
    tracks.value = r.ok ? (r.data?.tracks ?? 0) : 0;
};

const subLabel = computed(() => props.sub?.dir.replaceAll('/', ' › ') ?? '');

watch(open, async (o) => {
    if (!o) {
        return;
    }

    error.value = '';

    if (props.sub) {
        form.value = { ...DEFAULT, ...(props.sub.music ?? {}) };
    } else {
        const r = await callJson<{ music: FolderMusic }>(
            'GET',
            '/auto/kho/rieng/nhac/chung',
        );
        form.value = { ...DEFAULT, ...(r.data?.music ?? {}) };
    }

    void countTracks();
});

const pickDir = async () => {
    if (picking.value) {
        return;
    }

    picking.value = true;
    error.value = '';

    try {
        const r = await pickMusicDir(() => alive);

        if (r.path) {
            form.value.dir = r.path;
            await countTracks();
        } else if (r.error) {
            error.value = r.error;
        }
    } finally {
        picking.value = false;
    }
};

const gainLabel = computed(() =>
    form.value.gain_db === 0
        ? 'Nhạc to bằng tiếng gốc'
        : `Nhạc nhỏ hơn ${-form.value.gain_db} dB`,
);

// clear = bỏ kho nhạc riêng của thư mục con (quay về kho chung) hoặc bỏ kho nhạc chung.
const save = async (clear = false) => {
    saving.value = true;
    error.value = '';
    const body = {
        dir: clear ? null : form.value.dir,
        mode: form.value.mode,
        gain_db: form.value.gain_db,
    };
    const r = await callJson<{ ok: boolean; error?: string }>(
        'PATCH',
        props.sub
            ? `/auto/kho/rieng/thu-muc/${props.sub.folder}/nhac-con`
            : '/auto/kho/rieng/nhac/chung',
        props.sub ? { ...body, sub: props.sub.dir } : body,
    );
    saving.value = false;

    if (r.ok && r.data?.ok) {
        open.value = false;
        toast.success(
            clear
                ? props.sub
                    ? 'Thư mục con này dùng lại kho nhạc chung'
                    : 'Đã bỏ kho nhạc chung'
                : props.sub
                  ? `Đã lưu kho nhạc riêng cho "${subLabel.value}"`
                  : 'Đã lưu kho nhạc chung',
        );
        emit('saved');
    } else {
        error.value = r.data?.error ?? 'Chưa lưu được, anh thử lại.';
    }
};
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="sm:max-w-md"
            data-testid="fork-rieng-music-dialog"
        >
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <IconMusic class="size-5" />
                    {{
                        sub
                            ? `Kho nhạc riêng — ${subLabel}`
                            : 'Kho nhạc chung'
                    }}
                </DialogTitle>
                <DialogDescription>
                    Video nào được ghép nhạc (nằm trong thư mục “ghép nhạc”, hoặc
                    anh chọn “Ghép nhạc” cho video) sẽ được ghép ngẫu nhiên một
                    bài trong kho này, không lặp các bài vừa dùng. File gốc của
                    anh không bị sửa.
                    <template v-if="sub"
                        >Thư mục con này (và các thư mục nằm trong nó) dùng kho
                        riêng thay cho kho chung.</template
                    >
                </DialogDescription>
            </DialogHeader>

            <div class="flex flex-col gap-4">
                <div class="flex flex-col gap-1.5">
                    <span class="text-sm font-medium">Thư mục nhạc</span>
                    <div class="flex items-center gap-2">
                        <Input
                            :model-value="form.dir ?? ''"
                            class="h-8 min-w-0 flex-1"
                            placeholder="Bấm Chọn, hoặc dán đường dẫn thư mục nhạc"
                            aria-label="Thư mục nhạc"
                            :title="form.dir ?? ''"
                            data-testid="fork-rieng-music-dir"
                            @update:model-value="
                                (v: string | number) =>
                                    (form.dir = String(v).trim() || null)
                            "
                            @change="countTracks"
                        />
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="picking"
                            data-testid="fork-rieng-music-pick"
                            @click="pickDir"
                        >
                            <IconFolderOpen class="size-4" />
                            {{ picking ? 'Đang chờ chọn…' : 'Chọn' }}
                        </Button>
                    </div>
                    <span
                        v-if="form.dir && tracks !== null"
                        :class="
                            cn(
                                'text-xs',
                                tracks === 0
                                    ? 'text-destructive-text'
                                    : 'text-muted-foreground',
                            )
                        "
                    >
                        {{
                            tracks === 0
                                ? 'Không thấy bài nhạc nào (mp3, m4a, wav, aac, ogg, flac).'
                                : `Có ${tracks} bài nhạc.`
                        }}
                    </span>
                </div>

                <div class="flex flex-col gap-2">
                    <span class="text-sm font-medium">Cách ghép</span>
                    <label class="flex items-start gap-2 text-sm">
                        <input
                            v-model="form.mode"
                            type="radio"
                            value="replace"
                            class="mt-1"
                            data-testid="fork-rieng-music-replace"
                        />
                        <span>
                            Thay hẳn tiếng gốc
                            <span class="block text-xs text-muted-foreground"
                                >Tắt hết tiếng của video, chỉ còn nhạc.</span
                            >
                        </span>
                    </label>
                    <label class="flex items-start gap-2 text-sm">
                        <input
                            v-model="form.mode"
                            type="radio"
                            value="mix"
                            class="mt-1"
                            data-testid="fork-rieng-music-mix"
                        />
                        <span>
                            Trộn với tiếng gốc
                            <span class="block text-xs text-muted-foreground"
                                >Giữ tiếng video, nhạc chạy nền nhỏ hơn.</span
                            >
                        </span>
                    </label>
                </div>

                <div v-if="form.mode === 'mix'" class="flex flex-col gap-1.5">
                    <div class="flex items-center justify-between text-sm">
                        <span class="font-medium">Âm lượng nhạc</span>
                        <span class="text-muted-foreground tabular-nums">{{
                            gainLabel
                        }}</span>
                    </div>
                    <input
                        v-model.number="form.gain_db"
                        type="range"
                        min="-30"
                        max="0"
                        step="1"
                        class="w-full accent-violet-600"
                        aria-label="Mức giảm âm lượng nhạc (dB)"
                        data-testid="fork-rieng-music-gain"
                    />
                    <span class="text-xs text-muted-foreground"
                        >Gợi ý: -12 dB nghe nền vừa phải; -18 dB khi video có
                        lời nói.</span
                    >
                </div>

                <p v-if="error" class="text-sm text-destructive-text">
                    {{ error }}
                </p>
            </div>

            <DialogFooter>
                <Button variant="ghost" @click="open = false">Huỷ</Button>
                <Button
                    v-if="sub?.music?.dir"
                    variant="outline"
                    :disabled="saving"
                    data-testid="fork-rieng-music-clear"
                    @click="save(true)"
                    >Dùng kho nhạc chung</Button
                >
                <Button
                    :disabled="saving || !form.dir"
                    data-testid="fork-rieng-music-save"
                    @click="save()"
                    >Lưu</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
