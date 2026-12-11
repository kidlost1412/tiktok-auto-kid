<script setup lang="ts">
// "Chuyển sang Kho riêng": dời video Xưởng làm sang một thư mục Kho riêng (dời file, không sao chép).
// Máy chủ tính trước từng video sẽ vào đâu và đang ở tình trạng nào; anh tick những việc cần làm thêm rồi mới chuyển.
import { IconLoader2 } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';

import { postJson } from '@/components/fork/kho/rieng';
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
import { NativeSelect } from '@/components/ui/native-select';

const props = defineProps<{ ids: number[] }>();
const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ done: [] }>();

interface FolderRow {
    id: number;
    name: string;
    path: string;
    account: string | null;
}

interface Row {
    id: number;
    file_name: string;
    product: string | null;
    state: 'chua' | 'hen_app' | 'hen_tiktok' | 'da_dang' | 'dang' | 'khong';
    reason: string | null;
    dest: { sub: string; new: boolean } | null;
}

interface Check {
    folders: FolderRow[];
    subfolders: string[];
    error: string | null;
    videos: Row[];
}

const NEW_SUB = '__new__';

const data = ref<Check | null>(null);
const loading = ref(false);
const sending = ref(false);
const folderId = ref<number | null>(null);
const mode = ref<'auto' | 'chon'>('auto');
const sub = ref('');
const newName = ref('');
const cancelLocal = ref(false);
const cancelTiktok = ref(false);
const posted = ref(false);
let seq = 0;
let timer: ReturnType<typeof setTimeout> | undefined;

const payload = () => ({
    ids: props.ids,
    folder_id: folderId.value,
    mode: mode.value,
    sub: sub.value === NEW_SUB ? '' : sub.value,
    new_name: mode.value === 'chon' && sub.value === NEW_SUB ? newName.value : '',
});

const check = async () => {
    const mine = ++seq;
    loading.value = true;
    const r = await postJson<Check>('/auto/kho/chuyen-rieng/kiem-tra', payload());

    if (mine !== seq) {
        return;
    }

    loading.value = false;

    if (!r) {
        toast.error('Chưa kiểm tra được, anh thử lại sau.');

        return;
    }

    data.value = r;

    if (folderId.value === null && r.folders.length) {
        folderId.value = r.folders[0].id;
    }
};

watch(open, (o) => {
    if (o) {
        data.value = null;
        folderId.value = null;
        mode.value = 'auto';
        sub.value = '';
        newName.value = '';
        cancelLocal.value = cancelTiktok.value = posted.value = false;
        void check();
    }
});

// Đổi thư mục / cách chọn thư mục con: tính lại đích từng video (tên mới gõ thì chờ một chút).
watch([folderId, mode, sub], () => {
    if (open.value && folderId.value !== null) {
        void check();
    }
});
watch(folderId, () => (sub.value = ''));
watch(newName, () => {
    clearTimeout(timer);
    timer = setTimeout(() => open.value && void check(), 400);
});

const rows = computed(() => data.value?.videos ?? []);
const by = (s: Row['state']) => rows.value.filter((v) => v.state === s);
const groups = computed(() => ({
    chua: by('chua'),
    local: by('hen_app'),
    tiktok: by('hen_tiktok'),
    posted: by('da_dang'),
    busy: by('dang'),
    no: by('khong'),
}));

const count = computed(
    () =>
        groups.value.chua.length +
        (cancelLocal.value ? groups.value.local.length : 0) +
        (cancelTiktok.value ? groups.value.tiktok.length : 0) +
        (posted.value ? groups.value.posted.length : 0),
);

// Đích đứng trước tên file: tên file dài bị cắt bớt thì vẫn thấy video vào thư mục nào.
const label = (v: Row) =>
    `${v.dest ? `→ ${v.dest.sub === '' ? 'thư mục gốc' : `${v.dest.sub}/`}${v.dest.new ? ' (tạo mới)' : ''} · ` : ''}${v.file_name}`;

const ready = computed(
    () =>
        folderId.value !== null &&
        !data.value?.error &&
        count.value > 0 &&
        !(mode.value === 'chon' && sub.value === NEW_SUB && !newName.value.trim()),
);

const confirm = async () => {
    if (!ready.value || sending.value) {
        return;
    }

    sending.value = true;
    // Xoá thông báo của lần chuyển trước (cảnh báo giữ 12 giây) để không lẫn với kết quả lần này.
    toast.dismiss();
    const r = await postJson<{
        ok: boolean;
        folder: string;
        moved: number;
        queued: number;
        stale?: number;
        skipped: { id: number; name: string; reason: string }[];
    }>('/auto/kho/chuyen-rieng', {
        ...payload(),
        cancel_local: cancelLocal.value,
        cancel_tiktok: cancelTiktok.value,
        posted: posted.value,
    });
    sending.value = false;

    if (!r) {
        toast.error('Chưa chuyển được, anh thử lại sau.');

        return;
    }

    if (r.moved > 0) {
        toast.success(`Đã chuyển ${r.moved} video sang Kho riêng ${r.folder}.`);
    }

    if (r.stale) {
        toast.info('File cũ trong Xưởng đang bận, app sẽ tự xoá sau — video đã chuyển xong.');
    }

    if (r.queued > 0) {
        toast.info(
            `${r.queued} video đang chờ Chrome xoá lịch hẹn trên TikTok — xong app tự chuyển.`,
        );
    }

    if (r.skipped.length) {
        toast.warning(
            `${r.skipped.length} video chưa chuyển: ${r.skipped
                .slice(0, 3)
                .map((s) => `${s.name} (${s.reason})`)
                .join('; ')}${r.skipped.length > 3 ? '…' : ''}`,
            { duration: 12000 },
        );
    }

    open.value = false;
    emit('done');
};
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[90vh] gap-4 overflow-y-auto sm:max-w-2xl"
            data-testid="fork-move-dialog"
        >
            <DialogHeader>
                <DialogTitle>Chuyển sang Kho riêng</DialogTitle>
                <DialogDescription>
                    Dời file video ra khỏi thư mục Xưởng vào thư mục Kho riêng
                    anh chọn, nên cùng một video không nằm ở hai nơi.
                </DialogDescription>
            </DialogHeader>

            <div v-if="!data" class="flex items-center gap-2 text-sm text-muted-foreground">
                <IconLoader2 class="size-4 animate-spin" /> Đang kiểm tra…
            </div>

            <template v-else>
                <p
                    v-if="!data.folders.length"
                    class="rounded-lg border bg-muted/50 p-3 text-sm"
                >
                    Chưa có thư mục nào trong Kho riêng. Anh thêm một thư mục ở
                    trang Kho riêng trước nhé.
                </p>

                <template v-else>
                    <label class="grid gap-1.5 text-sm font-medium">
                        Thư mục Kho riêng
                        <NativeSelect
                            v-model="folderId"
                            data-testid="fork-move-folder"
                        >
                            <option
                                v-for="f in data.folders"
                                :key="f.id"
                                :value="f.id"
                            >
                                {{ f.name }}{{ f.account ? ` · @${f.account}` : '' }}
                            </option>
                        </NativeSelect>
                    </label>

                    <fieldset class="grid gap-2 text-sm">
                        <legend class="mb-1 font-medium">Thư mục con</legend>
                        <label class="flex items-center gap-2">
                            <input
                                v-model="mode"
                                type="radio"
                                value="auto"
                                class="size-4 accent-[var(--primary)]"
                                data-testid="fork-move-mode-auto"
                            />
                            Tự theo sản phẩm
                        </label>
                        <label class="flex items-center gap-2">
                            <input
                                v-model="mode"
                                type="radio"
                                value="chon"
                                class="size-4 accent-[var(--primary)]"
                                data-testid="fork-move-mode-pick"
                            />
                            Chọn thư mục con
                        </label>
                        <div v-if="mode === 'chon'" class="grid gap-2 pl-6">
                            <NativeSelect
                                v-model="sub"
                                data-testid="fork-move-sub"
                            >
                                <option value="">Thư mục gốc</option>
                                <option
                                    v-for="s in data.subfolders"
                                    :key="s"
                                    :value="s"
                                >
                                    {{ s }}
                                </option>
                                <option :value="NEW_SUB">Tạo thư mục mới…</option>
                            </NativeSelect>
                            <Input
                                v-if="sub === NEW_SUB"
                                v-model="newName"
                                placeholder="Tên thư mục mới"
                                maxlength="60"
                                data-testid="fork-move-newname"
                            />
                        </div>
                    </fieldset>

                    <p v-if="data.error" class="text-sm text-destructive">
                        {{ data.error }}
                    </p>

                    <div class="grid gap-3 text-sm" data-testid="fork-move-groups">
                        <section v-if="groups.chua.length" class="grid gap-1">
                            <p class="font-medium">
                                Chưa đăng ({{ groups.chua.length }}) — chuyển hẳn
                            </p>
                            <ul class="grid gap-0.5 text-xs text-muted-foreground">
                                <li v-for="v in groups.chua.slice(0, 8)" :key="v.id" class="truncate">
                                    {{ label(v) }}
                                </li>
                                <li v-if="groups.chua.length > 8">… và {{ groups.chua.length - 8 }} video nữa</li>
                            </ul>
                        </section>

                        <section v-if="groups.local.length" class="grid gap-1 rounded-lg border p-3">
                            <p class="font-medium">Đã xếp lịch, chưa lên TikTok ({{ groups.local.length }})</p>
                            <label class="flex items-start gap-2">
                                <input
                                    v-model="cancelLocal"
                                    type="checkbox"
                                    class="mt-0.5 size-4 accent-[var(--primary)]"
                                    data-testid="fork-move-cancel-local"
                                />
                                <span>
                                    Huỷ lịch rồi chuyển
                                    <span class="block text-xs text-muted-foreground">
                                        Bài sẽ bị gỡ khỏi lịch đăng; video về kho rồi mới chuyển.
                                    </span>
                                </span>
                            </label>
                            <ul class="grid gap-0.5 text-xs text-muted-foreground">
                                <li v-for="v in groups.local.slice(0, 5)" :key="v.id" class="truncate">{{ label(v) }}</li>
                            </ul>
                        </section>

                        <section v-if="groups.tiktok.length" class="grid gap-1 rounded-lg border p-3">
                            <p class="font-medium">Đã hẹn sẵn trên TikTok ({{ groups.tiktok.length }})</p>
                            <label class="flex items-start gap-2">
                                <input
                                    v-model="cancelTiktok"
                                    type="checkbox"
                                    class="mt-0.5 size-4 accent-[var(--primary)]"
                                    data-testid="fork-move-cancel-tiktok"
                                />
                                <span>
                                    Xoá lịch hẹn trên TikTok rồi chuyển
                                    <span class="block text-xs text-muted-foreground">
                                        Chrome sẽ xoá bài hẹn trên TikTok trước; TikTok xác nhận xong app mới chuyển file (cần Chrome đang mở).
                                    </span>
                                </span>
                            </label>
                            <ul class="grid gap-0.5 text-xs text-muted-foreground">
                                <li v-for="v in groups.tiktok.slice(0, 5)" :key="v.id" class="truncate">{{ label(v) }}</li>
                            </ul>
                        </section>

                        <section v-if="groups.posted.length" class="grid gap-1 rounded-lg border border-l-2 border-l-amber-500 p-3">
                            <p class="font-medium">Đã đăng ({{ groups.posted.length }})</p>
                            <p class="text-xs text-muted-foreground">
                                Đã đăng lên TikTok — app không xoá bài trên TikTok.
                            </p>
                            <label class="flex items-start gap-2">
                                <input
                                    v-model="posted"
                                    type="checkbox"
                                    class="mt-0.5 size-4 accent-[var(--primary)]"
                                    data-testid="fork-move-posted"
                                />
                                <span>Vẫn chuyển file sang Kho riêng (giữ trạng thái Đã đăng)</span>
                            </label>
                            <ul class="grid gap-0.5 text-xs text-muted-foreground">
                                <li v-for="v in groups.posted.slice(0, 5)" :key="v.id" class="truncate">{{ label(v) }}</li>
                            </ul>
                        </section>

                        <section v-if="groups.busy.length" class="grid gap-1 rounded-lg border p-3 text-muted-foreground">
                            <p class="font-medium text-foreground">Đang đăng, thử lại sau ({{ groups.busy.length }})</p>
                            <ul class="grid gap-0.5 text-xs">
                                <li v-for="v in groups.busy.slice(0, 5)" :key="v.id" class="truncate">{{ v.file_name }}</li>
                            </ul>
                        </section>

                        <section v-if="groups.no.length" class="grid gap-1 rounded-lg border p-3 text-muted-foreground">
                            <p class="font-medium text-foreground">Không chuyển được ({{ groups.no.length }})</p>
                            <ul class="grid gap-0.5 text-xs">
                                <li v-for="v in groups.no.slice(0, 5)" :key="v.id" class="truncate">
                                    {{ v.file_name }} — {{ v.reason }}
                                </li>
                            </ul>
                        </section>
                    </div>
                </template>
            </template>

            <DialogFooter class="items-center gap-2 sm:justify-between">
                <span class="text-sm text-muted-foreground" data-testid="fork-move-summary">
                    <template v-if="data">
                        Sẽ chuyển {{ count }} / {{ rows.length }} video
                    </template>
                </span>
                <div class="flex gap-2">
                    <Button variant="outline" @click="open = false">Thôi</Button>
                    <Button
                        :disabled="!ready || sending || loading"
                        data-testid="fork-move-confirm"
                        @click="confirm"
                    >
                        <IconLoader2 v-if="sending" class="size-4 animate-spin" />
                        Chuyển {{ count }} video
                    </Button>
                </div>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
