<script setup lang="ts">
// Đăng hàng loạt video riêng: chọn kênh + sản phẩm giỏ hàng + caption; giờ đăng luôn được tự đề xuất (sửa thẳng từng giờ được), xem trước lịch và xác nhận.
// Ảnh bìa đã chọn được nhớ (theo video, theo kênh + sản phẩm, theo kênh) để lần sau tự dùng lại.
import { router } from '@inertiajs/vue3';
import { IconMusic } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

import BatchMusicSection from '@/components/fork/kho/BatchMusicSection.vue';
import ChannelPicker from '@/components/fork/kho/ChannelPicker.vue';
import ClipThumb from '@/components/fork/kho/ClipThumb.vue';
import {
    stopTrack,
    type BatchMusicCfg,
    type MusicTrack,
} from '@/components/fork/kho/music';
import ProductPicker from '@/components/fork/kho/ProductPicker.vue';
import {
    callJson,
    postJson,
    type BatchItem,
    type FolderMusic,
} from '@/components/fork/kho/rieng';
import TrackPlayButton from '@/components/fork/kho/TrackPlayButton.vue';
import Callout from '@/components/fork/shared/Callout.vue';
import DateTimePicker from '@/components/fork/shared/DateTimePicker.vue';
import HashtagChips from '@/components/fork/shared/HashtagChips.vue';
import type { TagSuggestion } from '@/components/fork/shared/hashtags';
import HelpToggle from '@/components/fork/shared/HelpToggle.vue';
import MediaLightbox from '@/components/fork/shared/MediaLightbox.vue';
import { humanMinutes } from '@/components/fork/shared/timeNotice';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import dayjs from '@/dayjs';
import { cn } from '@/lib/utils';

interface ProductOption {
    code: string;
    quy_cach: string | null;
    label: string;
    name: string;
    tags: string[];
    cover_count: number;
    /** Ảnh bìa các bài kế tiếp sẽ dùng, đúng thứ tự xoay vòng ([] = bìa mặc định TikTok). */
    cover_plan?: { file: string; url: string }[];
    /** Ảnh sản phẩm TikTok Shop đã gắn giỏ (nếu có). */
    image?: string | null;
}

type CoverMode = 'product' | 'upload' | 'frame';

interface PickedCover {
    token: string;
    url: string;
    /** Ảnh nhớ từ lần trước (không phải vừa chọn). */
    remembered?: boolean;
}

/** Sản phẩm sẵn có của video (AI nhận ra / anh đã chọn / AI đoán chưa chắc) trên kênh đang chọn. */
interface VideoProduct {
    code: string | null;
    quy_cach: string | null;
    label: string | null;
    by: 'ai' | 'kid' | null;
    guess: string | null;
    guess_label: string | null;
    cart: boolean;
    /** Sản phẩm đã gắn nay không dùng được ('đã xoá ở Xưởng' / 'đã tắt'); null = bình thường. */
    gone?: string | null;
}

interface ProposeRow {
    id: number;
    at: string | null;
    status: 'ok' | 'warn' | 'error' | 'skip';
    messages: string[];
    edited: boolean;
    product?: VideoProduct | null;
}

/** Giá trị ô sản phẩm = "theo sản phẩm của từng video". */
const PER_VIDEO = 'theo-video|';

interface CoverRecall {
    mode: CoverMode | null;
    from: 'pair' | 'account' | null;
    batch: PickedCover | null;
    rows: Record<string, PickedCover>;
}

const FORMAT = 'YYYY-MM-DDTHH:mm';

export interface BatchAccount {
    id: string;
    name: string;
    avatar_url?: string | null;
    auto_enabled: boolean;
    usable: boolean;
    unusable_reason: string | null;
    ahead_days: number;
    products: ProductOption[];
}

interface PlanRow {
    id: number;
    file_name: string | null;
    status: 'ok' | 'warn' | 'error' | 'skip';
    messages: string[];
    duplicate?: string | null;
    at: string | null;
    cover?: { kind: string; url: string | null; note: string };
    product?: {
        code: string;
        label: string;
        from: 'video' | 'chosen' | 'shared';
    } | null;
    music?: {
        kind: 'none' | 'random' | 'folder';
        rel: string | null;
        name: string | null;
    };
    caption?: string | null;
    caption_from?: 'ai' | 'kid';
    result?: 'done' | 'error' | 'skip';
    error?: string;
}

interface Plan {
    ok: boolean;
    error: string | null;
    rows: PlanRow[];
    left: number;
    needs_confirm: boolean;
    committed?: boolean;
    done?: number;
    failed?: number;
    channel?: string;
}

const props = defineProps<{
    open: boolean;
    items: BatchItem[];
    accounts: BatchAccount[];
    limits: {
        min_lead_minutes: number;
        gap_minutes: number;
        caption_max: number;
    };
    /** Hashtag đã dùng trước đây (nhiều nhất trước) để gợi ý dưới ô "Hashtag chung". */
    hashtagSuggestions?: TagSuggestion[];
    /** Dùng trong popup "Bàn làm việc": không tự tải lại trang, nơi gọi lo qua sự kiện `done`. */
    inPlace?: boolean;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
    done: [];
    step: [value: 'form' | 'preview' | 'result'];
}>();

const usable = computed(() => props.accounts.filter((a) => a.usable));
const accountId = ref('');
const productKey = ref('');
// Sản phẩm sẵn có của từng video (từ lần gợi ý giờ) và sản phẩm anh chọn riêng cho video ngay trong hộp ("mã|quy cách").
const videoProducts = ref<Record<number, VideoProduct | null>>({});
const rowProduct = ref<Record<number, string>>({});
const caption = ref('');
const tags = ref('');
const times = ref<Record<number, string>>({});
// Giờ chủ app đã tự sửa: giữ nguyên; các giờ khác do app đề xuất (tính lại khi đổi kênh / sửa giờ khác).
const edited = ref<Record<number, boolean>>({});
const slotInfo = ref<
    Record<number, { status: ProposeRow['status']; messages: string[] }>
>({});
const slotsBusy = ref(false);
const slotProblem = ref('');
// Thứ tự xếp giờ: theo danh sách (video trước đăng trước), ngẫu nhiên (xáo cả lượt) hoặc xen kẽ sản phẩm (máy chủ xếp
// để hai video liền nhau khác sản phẩm). Nhớ lựa chọn trên máy này; chưa chọn bao giờ thì theo cài đặt "Tự trộn" của kênh.
type Order = 'list' | 'random' | 'mix';
const ORDER_KEY = 'fork-rieng-batch-order';
const readOrder = (): Order | null => {
    try {
        const v = localStorage.getItem(ORDER_KEY);

        return v === 'random' || v === 'mix' || v === 'list' ? v : null;
    } catch {
        return null;
    }
};
const storedOrder = readOrder();
const order = ref<Order>(storedOrder ?? 'list');
// Anh đã tự bấm chọn thứ tự (trên máy này hoặc trong hộp này) thì không bao giờ tự đổi theo kênh nữa.
let orderChosen = storedOrder !== null;
const shuffled = ref<number[]>([]);
const shuffle = () => {
    const ids = props.items.map((i) => i.id);

    for (let i = ids.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [ids[i], ids[j]] = [ids[j], ids[i]];
    }

    shuffled.value = ids;
};
/** Video theo thứ tự sẽ xếp giờ (giờ sớm nhất cho video đầu). */
const ordered = computed<BatchItem[]>(() => {
    if (order.value !== 'random') {
        return props.items;
    }

    const byId = new Map(props.items.map((i) => [i.id, i]));
    const out = shuffled.value
        .map((id) => byId.get(id))
        .filter((i): i is BatchItem => !!i);

    // Video mới thêm vào lượt mà chưa có trong thứ tự xáo: để cuối.
    return [
        ...out,
        ...props.items.filter((i) => !shuffled.value.includes(i.id)),
    ];
});
const setOrder = (o: Order, reshuffle = false) => {
    if (o === 'random' && (reshuffle || order.value !== 'random')) {
        shuffle();
    }

    order.value = o;
    orderChosen = true;

    try {
        localStorage.setItem(ORDER_KEY, o);
    } catch {
        // trình duyệt chặn lưu: chỉ không nhớ được lựa chọn
    }

    // Giờ chưa sửa tay được xếp lại theo thứ tự mới.
    void propose();
};

const rules = ref<{ window: string | null; gap: number; cap: number }>({
    window: null,
    gap: 20,
    cap: 0,
});
// Khoảng cách giờ (tính ngay trên máy, cập nhật khi sửa giờ): còn bao lâu nữa, và cách bài trước cùng kênh bao nhiêu phút.
const nowTick = ref(Date.now());
const clock = setInterval(() => (nowTick.value = Date.now()), 30000);
onBeforeUnmount(() => clearInterval(clock));
const spacing = computed(() => {
    const stamps = props.items
        .map((it) => ({
            id: it.id,
            t: times.value[it.id] ? dayjs(times.value[it.id]).valueOf() : NaN,
        }))
        .filter((r) => Number.isFinite(r.t))
        .sort((a, b) => a.t - b.t);
    const out: Record<
        number,
        { left: string; gap: string | null; tight: boolean }
    > = {};

    stamps.forEach((r, i) => {
        const diff = Math.round((r.t - nowTick.value) / 60000);
        const prev = i > 0 ? Math.round((r.t - stamps[i - 1].t) / 60000) : null;

        out[r.id] = {
            left: diff >= 0 ? `còn ${humanMinutes(diff)} nữa` : 'đã quá giờ',
            gap: prev !== null ? `cách bài trước ${humanMinutes(prev)}` : null,
            tight: prev !== null && prev < 20,
        };
    });

    return out;
});
const overrides = ref<
    Record<number, { caption: string; tags: string; open: boolean }>
>({});
const step = ref<'form' | 'preview' | 'result'>('form');
const plan = ref<Plan | null>(null);
const busy = ref(false);
const problem = ref('');
let lastTags = '';

// Ảnh bìa: theo sản phẩm (mặc định), tải ảnh lên, hoặc chọn một khung trong video.
const coverMode = ref<CoverMode>('product');
// Chủ app đã tự đổi cách chọn bìa trong lượt này: không để "ảnh đã nhớ" ghi đè nữa.
const coverTouched = ref(false);
const coverFrom = ref<'pair' | 'account' | null>(null);
const batchCover = ref<PickedCover | null>(null);
const rowCover = ref<Record<number, PickedCover>>({});
const coverBusy = ref<Record<string, boolean>>({});
const coverError = ref('');
const frameOpen = ref<Record<number, boolean>>({});
const frameT = ref<Record<number, number>>({});
const frameDur = ref<Record<number, number>>({});

// Nhạc: mặc định theo thư mục của video (đang bật ghép nhạc thì bốc từ thư mục nhạc đó), không thì không ghép.
// Thứ tự bốc cố định theo seed: video thứ n nhận bài thứ n của `musicPlan` (máy chủ chia y hệt), bài chọn riêng thì thay đúng video đó.
const music = ref<BatchMusicCfg>({
    kind: 'none',
    dir: '',
    mode: 'mix',
    gain_db: -12,
    seed: 0,
});
const tracks = ref<MusicTrack[] | null>(null);
const musicPlan = ref<string[]>([]);
const rowMusic = ref<Record<number, string>>({});
/** Số video trong lượt mà thư mục của nó bật ghép nhạc (null = chưa biết). */
const folderWants = ref<{ wants: number; total: number } | null>(null);

async function loadTracks() {
    tracks.value = null;
    musicPlan.value = [];
    rowMusic.value = {};
    const dir = music.value.dir;

    if (!dir) {
        return;
    }

    const r = await callJson<{ tracks: MusicTrack[]; plan: string[] }>(
        'POST',
        '/auto/kho/rieng/nhac/bai',
        { dir, seed: music.value.seed },
    );

    if (dir === music.value.dir) {
        tracks.value = r.ok ? (r.data?.tracks ?? []) : [];
        musicPlan.value = r.ok ? (r.data?.plan ?? []) : [];
    }
}

async function initMusic() {
    music.value = {
        kind: 'none',
        dir: '',
        mode: 'mix',
        gain_db: -12,
        seed: Math.floor(Math.random() * 1_000_000_000),
    };
    folderWants.value = null;
    void loadTracks();
    const r = await callJson<{
        music: FolderMusic | null;
        wants?: number;
        total?: number;
    }>(
        'POST',
        '/auto/kho/rieng/nhac/mac-dinh',
        { ids: props.items.map((i) => i.id) },
    );
    const m = r.data?.music;
    const wants = r.data?.wants ?? 0;
    folderWants.value = { wants, total: r.data?.total ?? 0 };

    if (music.value.dir !== '' || music.value.kind !== 'none') {
        return;
    }

    // Lẫn video có và không ghép nhạc, hoặc nhiều kho nhạc: mặc định theo từng thư mục (đúng như tự đăng).
    if (!m?.dir && wants > 0) {
        music.value = { ...music.value, kind: 'folder' };
    } else if (m?.dir) {
        music.value = {
            ...music.value,
            kind: 'random',
            dir: m.dir,
            mode: m.mode,
            gain_db: m.gain_db,
        };
        await loadTracks();
    }
}

const plannedMusic = computed<Record<number, string>>(() => {
    const out: Record<number, string> = {};

    if (music.value.kind === 'random' && musicPlan.value.length) {
        ordered.value.forEach((it, n) => {
            out[it.id] =
                rowMusic.value[it.id] ??
                musicPlan.value[n % musicPlan.value.length];
        });
    }

    return out;
});
watch(step, stopTrack);
onBeforeUnmount(stopTrack);

// Xem phóng to video / ảnh bìa (lightbox).
const lightbox = ref<{
    kind: 'image' | 'video';
    src: string;
    title: string;
    poster?: string;
} | null>(null);
const zoomVideo = (it: { id: number; file_name: string }) => {
    lightbox.value = {
        kind: 'video',
        src: `/auto/kho/video/${it.id}`,
        title: it.file_name,
        poster: `/auto/kho/rieng/video/${it.id}/thumb`,
    };
};
const zoomCover = (url: string, title: string) => {
    lightbox.value = { kind: 'image', src: url, title };
};
const durationOf = (id: number) =>
    props.items.find((i) => i.id === id)?.duration ?? null;

const productOptions = computed(() =>
    (account.value?.products ?? []).map((o) => ({
        key: optionKey(o),
        name: o.name,
        label: o.label,
        image: o.image,
    })),
);
const pickerOptions = computed(() => [
    {
        key: PER_VIDEO,
        name: 'Theo sản phẩm của từng video',
        label: 'Giỏ AI nhận ra hoặc anh đã chọn',
        image: null,
    },
    ...productOptions.value,
]);
const perVideo = computed(() => productKey.value === PER_VIDEO);
// Ảnh sản phẩm (giỏ trên kênh đang chọn) để nhìn là nhận ra ngay.
const imageOf = (
    code: string | null | undefined,
    quyCach: string | null | undefined = null,
): string | null => {
    const list = account.value?.products ?? [];

    return (
        list.find(
            (o) =>
                o.code === code && (o.quy_cach ?? null) === (quyCach ?? null),
        )?.image ??
        list.find((o) => o.code === code && o.image)?.image ??
        null
    );
};
// Video đã có sản phẩm khác với sản phẩm chung đang chọn: cảnh báo ngay trên dòng.
const mismatchOf = (id: number): string | null => {
    const vp = videoProducts.value[id];

    if (perVideo.value || !product.value || rowProduct.value[id] || !vp) {
        return null;
    }

    if (vp.gone) {
        return null;
    }

    if (vp.code && vp.code !== product.value.code) {
        return `${vp.by === 'kid' ? 'Anh đã chọn' : 'AI nhận ra'} video này là ${vp.label ?? vp.code}, khác sản phẩm chung.`;
    }

    return vp.guess && vp.guess !== product.value.code
        ? `AI đoán video này là ${vp.guess_label ?? vp.guess} (chưa chắc), khác sản phẩm chung.`
        : null;
};
// Ở chế độ "theo từng video": video chưa có sản phẩm gắn được thì phải chọn riêng.
const needsPick = (id: number): boolean => {
    const vp = videoProducts.value[id];

    return perVideo.value && !rowProduct.value[id] && !(vp?.code && vp.cart);
};
const mismatchCount = computed(
    () => props.items.filter((it) => mismatchOf(it.id)).length,
);
const missingCount = computed(
    () => props.items.filter((it) => needsPick(it.id)).length,
);

const account = computed(
    () => usable.value.find((a) => a.id === accountId.value) ?? null,
);
const optionKey = (o: ProductOption) => `${o.code}|${o.quy_cach ?? ''}`;
const product = computed(
    () =>
        account.value?.products.find(
            (o) => optionKey(o) === productKey.value,
        ) ?? null,
);
// Video trùng nội dung với video đã có: vẫn đăng được, nhưng phải cảnh báo rõ để chủ app không đăng trùng nhầm.
const dupItems = computed(() => props.items.filter((i) => i.duplicate));

watch(step, (s) => emit('step', s));

const captionLen = computed(
    () => caption.value.length + (tags.value ? tags.value.length + 2 : 0),
);

watch(
    () => props.open,
    (open) => {
        if (!open) {
            stopTrack();

            return;
        }

        step.value = 'form';
        plan.value = null;

        if (order.value === 'random') {
            shuffle();
        }

        problem.value = '';
        times.value = {};
        edited.value = {};
        slotInfo.value = {};
        slotProblem.value = '';
        overrides.value = {};
        coverMode.value = 'product';
        coverTouched.value = false;
        coverFrom.value = null;
        batchCover.value = null;
        rowCover.value = {};
        coverBusy.value = {};
        coverError.value = '';
        frameOpen.value = {};
        frameT.value = {};
        frameDur.value = {};
        videoProducts.value = {};
        rowProduct.value = {};
        const keep =
            accountId.value !== '' &&
            usable.value.some((a) => a.id === accountId.value);
        accountId.value = keep ? accountId.value : (usable.value[0]?.id ?? '');

        // Tự đề xuất giờ + gọi lại ảnh nhớ (để sau một nhịp: các hàm/biến bên dưới đã sẵn sàng). Gọi trùng với watch(accountId) cũng không sao.
        void Promise.resolve().then(() => {
            void propose();
            void recallCovers(true);
            void initMusic();
        });
    },
    { immediate: true },
);

watch(accountId, () => {
    // Không bao giờ tự chọn sản phẩm đầu danh sách: chờ gợi ý giờ trả sản phẩm của từng video rồi mới chọn sẵn.
    productKey.value = '';
    videoProducts.value = {};
    rowProduct.value = {};
    void propose();
    void recallCovers(true);
});

watch(productKey, (k, old) => {
    if (old !== undefined && old !== '' && k !== old) {
        void recallCovers(false);
    }
});

// "Xen kẽ sản phẩm": đổi sản phẩm (chung hoặc riêng từng video) thì xếp lại giờ cho khớp.
watch(
    [productKey, rowProduct],
    () => {
        if (order.value === 'mix') {
            proposeSoon();
        }
    },
    { deep: true },
);

// ---------------------------------------------------------------- Giờ đăng (luôn tự đề xuất, sửa tay được)
let proposeSeq = 0;
let proposeTimer: ReturnType<typeof setTimeout> | null = null;

async function propose() {
    if (!props.open || !accountId.value || !props.items.length) {
        return;
    }

    const seq = ++proposeSeq;
    slotsBusy.value = true;
    const res = await postJson<{
        ok: boolean;
        error: string | null;
        rows: ProposeRow[];
        window: string | null;
        gap_minutes: number;
        daily_cap?: number;
        mix_default?: boolean;
    }>('/auto/kho/rieng/dat-lich/goi-y', {
        social_account_id: accountId.value,
        // Cùng sản phẩm như lúc đăng, để giờ xen kẽ ở đây khớp giờ thật.
        product_code: perVideo.value
            ? 'theo-video'
            : (product.value?.code ?? null),
        mix: order.value === 'mix',
        items: ordered.value.map((it) => ({
            id: it.id,
            ...(rowProduct.value[it.id]
                ? { product: rowProduct.value[it.id] }
                : {}),
            ...(edited.value[it.id] && times.value[it.id]
                ? { at: dayjs(times.value[it.id]).toISOString() }
                : {}),
        })),
    });

    if (seq !== proposeSeq) {
        return;
    }

    slotsBusy.value = false;

    if (!res?.ok) {
        slotProblem.value =
            res?.error ?? 'Không tính được giờ đăng, hãy thử lại.';

        return;
    }

    slotProblem.value = '';

    // Anh chưa từng chọn thứ tự: theo kênh — bật "Tự trộn xen kẽ sản phẩm" thì "Xen kẽ sản phẩm", không thì "Theo danh sách".
    // Chỉ khi anh chưa bấm chọn; bấm rồi thì giữ đúng lựa chọn của anh (trước đây mỗi lần tính giờ lại bị đổi về "Xen kẽ").
    const byChannel: Order = res.mix_default ? 'mix' : 'list';

    if (!orderChosen && order.value !== 'random' && order.value !== byChannel) {
        order.value = byChannel;
        void propose();

        return;
    }

    rules.value = {
        window: res.window,
        gap: res.gap_minutes,
        cap: res.daily_cap ?? 0,
    };
    const nextTimes = { ...times.value };
    const info: typeof slotInfo.value = {};
    const prods: typeof videoProducts.value = {};

    for (const r of res.rows) {
        if (!edited.value[r.id]) {
            nextTimes[r.id] = r.at ? dayjs(r.at).format(FORMAT) : '';
        }

        info[r.id] = { status: r.status, messages: r.messages };
        prods[r.id] = r.product ?? null;
    }

    videoProducts.value = prods;

    // Video đã có sản phẩm (AI / anh chọn): chọn sẵn "theo từng video". Không có thì để trống, anh tự chọn.
    if (productKey.value === '' && Object.values(prods).some((p) => p?.code)) {
        productKey.value = PER_VIDEO;
    }

    times.value = nextTimes;
    slotInfo.value = info;
}

const proposeSoon = () => {
    if (proposeTimer) {
        clearTimeout(proposeTimer);
    }

    proposeTimer = setTimeout(() => void propose(), 250);
};

const setTime = (id: number, v: string) => {
    if (v === times.value[id]) {
        return;
    }

    times.value = { ...times.value, [id]: v };
    edited.value = { ...edited.value, [id]: v !== '' };
    proposeSoon();
};

const autoTime = (id: number) => {
    const next = { ...edited.value };
    delete next[id];
    edited.value = next;
    void propose();
};

// ---------------------------------------------------------------- Ảnh bìa đã nhớ
async function recallCovers(withRows: boolean) {
    if (!props.open || !accountId.value) {
        return;
    }

    const acc = accountId.value;
    const res = await postJson<CoverRecall>('/auto/kho/rieng/anh-bia/nho', {
        social_account_id: acc,
        product_code: product.value?.code ?? '',
        quy_cach: product.value?.quy_cach ?? null,
        ids: props.items.map((i) => i.id),
    });

    if (!res || acc !== accountId.value) {
        return;
    }

    if (!coverTouched.value) {
        coverMode.value = res.mode ?? 'product';
        batchCover.value = res.batch
            ? { ...res.batch, remembered: true }
            : null;
        coverFrom.value = res.mode ? res.from : null;
    }

    if (withRows) {
        const rows: Record<number, PickedCover> = {};

        for (const [id, c] of Object.entries(res.rows ?? {})) {
            rows[Number(id)] = { ...c, remembered: true };
        }

        // Ảnh vừa chọn trong lượt này luôn thắng ảnh nhớ.
        rowCover.value = { ...rows, ...rowCover.value };
    }
}

const pickMode = (m: CoverMode) => {
    coverMode.value = m;
    coverTouched.value = true;
    coverFrom.value = null;
};

async function clearRowCover(id: number) {
    const next = { ...rowCover.value };
    delete next[id];
    rowCover.value = next;
    await postJson(`/auto/kho/rieng/video/${id}/quen-bia`);
}

// Gợi ý hashtag mặc định của sản phẩm (chỉ ghi đè khi ô hashtag còn trống hoặc chưa bị sửa tay).
watch(product, (p) => {
    const next = (p?.tags ?? []).join(' ');

    if (tags.value.trim() === '' || tags.value === lastTags) {
        tags.value = next;
    }

    lastTags = next;
});

const payload = (acceptWarnings: boolean) => ({
    social_account_id: accountId.value,
    mix: order.value === 'mix',
    product_code: perVideo.value ? 'theo-video' : (product.value?.code ?? ''),
    quy_cach: perVideo.value ? null : (product.value?.quy_cach ?? null),
    caption: caption.value,
    hashtags: tags.value,
    accept_warnings: acceptWarnings,
    cover_mode: coverMode.value,
    cover_token:
        coverMode.value === 'upload' ? (batchCover.value?.token ?? null) : null,
    music:
        music.value.kind === 'random'
            ? { ...music.value }
            : { kind: music.value.kind, seed: music.value.seed },
    items: ordered.value.map((it) => {
        const o = overrides.value[it.id];
        const at = times.value[it.id];
        const c = rowCover.value[it.id];

        return {
            id: it.id,
            ...(rowProduct.value[it.id]
                ? { product: rowProduct.value[it.id] }
                : {}),
            ...(c ? { cover_token: c.token } : {}),
            ...(music.value.kind === 'random' && rowMusic.value[it.id]
                ? { music: rowMusic.value[it.id] }
                : {}),
            ...(edited.value[it.id] && at
                ? { at: dayjs(at).toISOString() }
                : {}),
            ...(o?.caption?.trim() ? { caption: o.caption } : {}),
            ...(o?.tags?.trim() ? { hashtags: o.tags } : {}),
        };
    }),
});

const xsrf = () =>
    decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');

async function send(
    url: string,
    acceptWarnings: boolean,
): Promise<Plan | null> {
    busy.value = true;
    problem.value = '';

    try {
        const r = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            credentials: 'same-origin',
            body: JSON.stringify(payload(acceptWarnings)),
        });

        if (!r.ok) {
            problem.value =
                r.status === 422
                    ? 'Thông tin chưa đủ hoặc chưa đúng, hãy kiểm tra lại các ô.'
                    : 'Không làm được, hãy thử lại.';

            return null;
        }

        return (await r.json()) as Plan;
    } catch {
        problem.value = 'Mất kết nối với app, hãy thử lại.';

        return null;
    } finally {
        busy.value = false;
    }
}

const checkForm = (): string => {
    if (!account.value) {
        return 'Hãy chọn kênh.';
    }

    if (!product.value && !perVideo.value) {
        return 'Hãy chọn sản phẩm gắn giỏ hàng (hoặc "Theo sản phẩm của từng video").';
    }

    if (
        coverMode.value === 'upload' &&
        !batchCover.value &&
        props.items.some((it) => !rowCover.value[it.id])
    ) {
        return 'Hãy tải một ảnh bìa lên (hoặc chọn ảnh cho từng video).';
    }

    if (music.value.kind === 'random' && !tracks.value?.length) {
        return 'Thư mục nhạc chưa có bài nào: hãy chọn thư mục nhạc khác, hoặc chọn "Không ghép nhạc".';
    }

    return '';
};

// Bìa sản phẩm từng video sẽ dùng: ảnh kế tiếp của vòng xoay theo thứ tự danh sách (máy chủ chia y hệt lúc đăng).
const plannedCover = computed<Record<number, string>>(() => {
    const out: Record<number, string> = {};
    const used: Record<string, number> = {};
    const list = account.value?.products ?? [];

    for (const it of ordered.value) {
        if (rowCover.value[it.id]) {
            continue;
        }

        const key = rowProduct.value[it.id];
        const code = key
            ? list.find((o) => optionKey(o) === key)?.code
            : perVideo.value
              ? videoProducts.value[it.id]?.code
              : product.value?.code;
        const plan = list.find((o) => o.code === code)?.cover_plan ?? [];
        const k = used[code ?? ''] ?? 0;
        used[code ?? ''] = k + 1;

        if (plan[k]) {
            out[it.id] = plan[k].url;
        }
    }

    return out;
});

// Ảnh bìa hiện tại của một video trong danh sách (để hiện hình nhỏ).
const coverUrlOf = (id: number): string | null => {
    if (rowCover.value[id]) {
        return rowCover.value[id].url;
    }

    if (coverMode.value === 'product') {
        return plannedCover.value[id] ?? null;
    }

    return coverMode.value === 'upload'
        ? (batchCover.value?.url ?? null)
        : `/auto/kho/rieng/video/${id}/thumb`;
};

async function postCover(
    url: string,
    body: FormData | string,
    key: string,
): Promise<PickedCover | null> {
    coverBusy.value[key] = true;
    coverError.value = '';

    try {
        const isForm = body instanceof FormData;
        const r = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                ...(isForm ? {} : { 'Content-Type': 'application/json' }),
                'X-XSRF-TOKEN': xsrf(),
            },
            credentials: 'same-origin',
            body,
        });
        const j = await r.json().catch(() => ({}));

        if (!r.ok || !j.token) {
            coverError.value =
                j?.errors?.image?.[0] ??
                j?.error ??
                'Không lấy được ảnh bìa, hãy thử lại.';

            return null;
        }

        return { token: j.token as string, url: j.url as string };
    } catch {
        coverError.value = 'Mất kết nối với app, hãy thử lại.';

        return null;
    } finally {
        coverBusy.value[key] = false;
    }
}

// Tải ảnh lên: cho cả lượt (id = null) hoặc riêng một video.
async function uploadCover(e: Event, id: number | null) {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';

    if (!file) {
        return;
    }

    const fd = new FormData();
    fd.append('image', file);

    if (id !== null) {
        fd.append('video_id', String(id));
    }

    const c = await postCover(
        '/auto/kho/rieng/anh-bia/tai-len',
        fd,
        id === null ? 'batch' : `up-${id}`,
    );

    if (c) {
        if (id === null) {
            batchCover.value = c;
            coverTouched.value = true;
        } else {
            rowCover.value = { ...rowCover.value, [id]: c };
        }
    }
}

const onMeta = (id: number, e: Event) => {
    const d = (e.target as HTMLVideoElement).duration;

    if (Number.isFinite(d) && d > 0) {
        frameDur.value[id] = d;
        frameT.value[id] ??= d > 2 ? 1 : 0;
        seek(id, frameT.value[id]);
    }
};

const seek = (id: number, t: number) => {
    frameT.value[id] = t;
    const v = document.getElementById(
        `rieng-frame-${id}`,
    ) as HTMLVideoElement | null;

    if (v) {
        v.currentTime = t;
    }
};

async function takeFrame(id: number) {
    const c = await postCover(
        `/auto/kho/rieng/video/${id}/khung`,
        JSON.stringify({ t: frameT.value[id] ?? 0 }),
        `fr-${id}`,
    );

    if (c) {
        rowCover.value = { ...rowCover.value, [id]: c };
        frameOpen.value[id] = false;
    }
}

async function preview() {
    const err = checkForm();

    if (err) {
        problem.value = err;

        return;
    }

    const res = await send('/auto/kho/rieng/dat-lich/xem', false);

    if (res) {
        plan.value = res;
        problem.value = res.ok ? '' : (res.error ?? '');
        step.value = res.ok ? 'preview' : 'form';
    }
}

async function confirm() {
    const res = await send('/auto/kho/rieng/dat-lich', true);

    if (res) {
        plan.value = res;
        problem.value = res.ok ? '' : (res.error ?? '');
        step.value = res.ok ? 'result' : 'form';
    }
}

const close = () => {
    const finished = step.value === 'result';
    emit('update:open', false);

    if (finished) {
        emit('done');
        if (!props.inPlace)
            router.reload({
                only: [
                    'videos',
                    'counts',
                    'selectable',
                    'days',
                    'folders',
                    'queue',
                    'scan_sig',
                ],
            });
    }
};

const fmt = (iso: string | null) =>
    iso ? dayjs(iso).format('HH:mm DD/MM/YYYY') : '—';
const hasWarn = computed(
    () => plan.value?.rows.some((r) => r.status === 'warn') ?? false,
);
const okCount = computed(
    () =>
        plan.value?.rows.filter((r) => r.status === 'ok' || r.status === 'warn')
            .length ?? 0,
);
const nameOf = (r: PlanRow) =>
    r.file_name ??
    props.items.find((i) => i.id === r.id)?.file_name ??
    `#${r.id}`;

const chip = (s: string) =>
    ({
        ok: 'bg-success-subtle text-success-text',
        warn: 'bg-secondary text-warning',
        error: 'bg-critical-subtle text-destructive-text',
        skip: 'bg-muted text-muted-foreground',
    })[s] ?? 'bg-muted';

const areaCls =
    'min-h-24 w-full rounded-md border bg-background px-3 py-2 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring';
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(v: boolean) => (v ? emit('update:open', true) : close())"
    >
        <!-- Khung cố định: tiêu đề trên, thân cuộn ở giữa, nút dưới cùng. Không đặt chiều cao cứng nên không thừa khoảng trắng.
             overflow-clip (không phải overflow-hidden): khung không bao giờ bị trình duyệt tự cuộn khi ô chọn ảnh ẩn nhận focus
             (lỗi cũ: bấm "Đổi ảnh" làm hộp co lại, trắng một mảng phía dưới). -->
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-clip p-0 sm:max-w-[min(56rem,calc(100%-2rem))]"
            data-testid="fork-rieng-batch"
        >
            <DialogHeader
                class="shrink-0 border-b px-5 pt-5 pr-14 pb-4 sm:px-6"
            >
                <DialogTitle class="text-lg"
                    >Đăng hàng loạt · {{ items.length }} video</DialogTitle
                >
                <DialogDescription>
                    Chọn kênh, giỏ, caption rồi hẹn giờ.
                </DialogDescription>
            </DialogHeader>

            <div
                class="flex min-h-0 flex-1 flex-col gap-5 overflow-y-auto px-5 py-5 sm:px-6"
            >
                <Callout v-if="problem" tone="danger">{{ problem }}</Callout>

                <!-- BƯỚC 1: nhập thông tin -->
                <template v-if="step === 'form'">
                    <Callout v-if="!usable.length" tone="warn">
                        Chưa có kênh nào dùng được để đăng. Cần một kênh đã kết
                        nối, đã bật đăng qua Chrome và có sản phẩm gắn giỏ hàng.
                        <ul class="mt-1.5 list-disc pl-5 text-sm">
                            <li v-for="a in accounts" :key="a.id">
                                {{ a.name }}: {{ a.unusable_reason }}
                            </li>
                        </ul>
                    </Callout>

                    <template v-else>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div
                                class="flex min-w-0 flex-col gap-1.5 text-sm font-medium"
                            >
                                Kênh đăng
                                <ChannelPicker
                                    v-model="accountId"
                                    :options="
                                        usable.map((a) => ({
                                            id: a.id,
                                            name: a.name,
                                            avatar_url: a.avatar_url,
                                            note: a.auto_enabled
                                                ? null
                                                : 'tự động đang tắt',
                                        }))
                                    "
                                    testid="fork-rieng-account"
                                />
                            </div>
                            <div
                                class="flex min-w-0 flex-col gap-1.5 text-sm font-medium"
                            >
                                Sản phẩm gắn giỏ hàng
                                <ProductPicker
                                    v-model="productKey"
                                    :options="pickerOptions"
                                    placeholder="Chọn sản phẩm…"
                                    testid="fork-rieng-product-trigger"
                                />
                            </div>
                        </div>

                        <Callout
                            v-if="mismatchCount"
                            tone="warn"
                            data-testid="fork-rieng-product-mismatch"
                        >
                            Có {{ mismatchCount }} video đã có sản phẩm khác với
                            "{{ product?.name }}" (xem dòng màu vàng bên dưới).
                            Nếu gắn chung một giỏ, các video đó sẽ bị gắn sai
                            sản phẩm. Nên chọn "Theo sản phẩm của từng video".
                        </Callout>
                        <Callout
                            v-if="perVideo && missingCount"
                            tone="warn"
                            data-testid="fork-rieng-product-missing"
                        >
                            {{ missingCount }} video chưa có giỏ trên kênh này:
                            chọn giỏ ở video đó, không thì bỏ qua video đó.
                        </Callout>

                        <Callout
                            v-if="dupItems.length"
                            tone="warn"
                            data-testid="fork-rieng-dup-warning"
                        >
                            <div>
                                {{ dupItems.length }} video trùng video đã có
                                (vẫn đăng được, kiểm lại cho chắc):
                                <ul
                                    class="mt-1.5 list-disc pl-5 text-sm font-normal"
                                >
                                    <li v-for="d in dupItems" :key="d.id">
                                        <b class="break-all">{{
                                            d.file_name
                                        }}</b
                                        >: {{ d.duplicate }}
                                    </li>
                                </ul>
                            </div>
                        </Callout>

                        <div class="flex flex-col gap-1.5">
                            <label
                                class="text-sm font-medium"
                                for="rieng-caption"
                                >Caption chung cho cả lượt
                                <span class="font-normal text-muted-foreground"
                                    >(bỏ trống được)</span
                                ></label
                            >
                            <textarea
                                id="rieng-caption"
                                v-model="caption"
                                :class="areaCls"
                                placeholder="Để trống = video nào có caption (AI viết / anh viết) thì dùng caption đó"
                                data-testid="fork-rieng-caption"
                            />
                            <label
                                class="mt-1 text-sm font-medium"
                                for="rieng-tags"
                                >Hashtag chung</label
                            >
                            <HashtagChips
                                v-model="tags"
                                input-id="rieng-tags"
                                :suggestions="hashtagSuggestions ?? []"
                                placeholder="Ví dụ: #nongnghiep #nanodong"
                                testid="fork-rieng-tags"
                            />
                            <span
                                :class="
                                    cn(
                                        'text-xs',
                                        captionLen > limits.caption_max
                                            ? 'text-destructive-text'
                                            : 'text-muted-foreground',
                                    )
                                "
                            >
                                {{ captionLen }} / {{ limits.caption_max }} ký
                                tự
                            </span>
                        </div>

                        <div
                            class="flex flex-col gap-2"
                            data-testid="fork-rieng-cover"
                        >
                            <HelpToggle
                                title="Ảnh bìa chung"
                                title-class="text-sm"
                            >
                                Video nào cần bìa riêng thì bấm "Tải ảnh bìa"
                                hoặc "Chọn khung" ở video đó. Ảnh chọn được nhớ
                                cho lần sau.
                            </HelpToggle>
                            <div class="grid gap-2 sm:grid-cols-3">
                                <label
                                    :class="
                                        cn(
                                            'relative flex cursor-pointer flex-col gap-0.5 rounded-lg border p-3 text-sm',
                                            coverMode === 'product'
                                                ? 'border-primary bg-primary/5 ring-1 ring-primary/40'
                                                : 'hover:bg-muted/50',
                                        )
                                    "
                                >
                                    <span
                                        class="flex items-center gap-2 font-medium"
                                        ><input
                                            :checked="coverMode === 'product'"
                                            type="radio"
                                            name="rieng-cover-mode"
                                            value="product"
                                            data-testid="fork-rieng-cover-product"
                                            @change="pickMode('product')"
                                        />
                                        Ảnh bìa của sản phẩm</span
                                    >
                                    <span class="text-xs text-muted-foreground"
                                        >Xoay vòng các ảnh bìa đã cài cho sản
                                        phẩm.</span
                                    >
                                </label>
                                <label
                                    :class="
                                        cn(
                                            'relative flex cursor-pointer flex-col gap-0.5 rounded-lg border p-3 text-sm',
                                            coverMode === 'upload'
                                                ? 'border-primary bg-primary/5 ring-1 ring-primary/40'
                                                : 'hover:bg-muted/50',
                                        )
                                    "
                                >
                                    <span
                                        class="flex items-center gap-2 font-medium"
                                        ><input
                                            :checked="coverMode === 'upload'"
                                            type="radio"
                                            name="rieng-cover-mode"
                                            value="upload"
                                            data-testid="fork-rieng-cover-upload"
                                            @change="pickMode('upload')"
                                        />
                                        Tải ảnh lên</span
                                    >
                                    <span class="text-xs text-muted-foreground"
                                        >Một ảnh dùng chung cho cả lượt.</span
                                    >
                                </label>
                                <label
                                    :class="
                                        cn(
                                            'relative flex cursor-pointer flex-col gap-0.5 rounded-lg border p-3 text-sm',
                                            coverMode === 'frame'
                                                ? 'border-primary bg-primary/5 ring-1 ring-primary/40'
                                                : 'hover:bg-muted/50',
                                        )
                                    "
                                >
                                    <span
                                        class="flex items-center gap-2 font-medium"
                                        ><input
                                            :checked="coverMode === 'frame'"
                                            type="radio"
                                            name="rieng-cover-mode"
                                            value="frame"
                                            data-testid="fork-rieng-cover-frame"
                                            @change="pickMode('frame')"
                                        />
                                        Khung trong video</span
                                    >
                                    <span class="text-xs text-muted-foreground"
                                        >Mỗi video lấy một khung của chính nó
                                        làm bìa.</span
                                    >
                                </label>
                            </div>

                            <p
                                v-if="coverFrom"
                                class="text-xs text-primary"
                                data-testid="fork-rieng-cover-remembered"
                            >
                                Đã tự chọn lại như lần đăng trước
                                {{
                                    coverFrom === 'pair'
                                        ? 'của kênh + sản phẩm này'
                                        : 'của kênh này'
                                }}.
                            </p>
                            <p
                                v-if="coverMode === 'product' && perVideo"
                                class="text-xs text-muted-foreground"
                            >
                                Mỗi video dùng ảnh bìa của giỏ nó gắn.
                            </p>
                            <p
                                v-else-if="
                                    coverMode === 'product' &&
                                    product &&
                                    product.cover_count === 0
                                "
                                class="text-xs text-warning"
                                data-testid="fork-rieng-cover-empty"
                            >
                                Sản phẩm này chưa có ảnh bìa nên TikTok sẽ dùng
                                bìa mặc định. Muốn tự chọn thì tải ảnh lên hoặc
                                chọn khung.
                            </p>
                            <p
                                v-else-if="coverMode === 'product'"
                                class="text-xs text-muted-foreground"
                            >
                                Xoay vòng {{ product?.cover_count ?? 0 }} ảnh
                                bìa của sản phẩm.
                            </p>

                            <div
                                v-if="coverMode === 'upload'"
                                class="flex flex-wrap items-center gap-3 rounded-lg border bg-muted/40 p-3"
                            >
                                <img
                                    v-if="batchCover"
                                    :src="batchCover.url"
                                    alt="Ảnh bìa chung"
                                    class="h-20 w-15 rounded border object-cover"
                                />
                                <label class="relative inline-flex">
                                    <input
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        class="peer sr-only"
                                        data-testid="fork-rieng-cover-file"
                                        @change="uploadCover($event, null)"
                                    />
                                    <span
                                        class="inline-flex h-9 cursor-pointer items-center rounded-md border bg-background px-3 text-sm font-medium peer-focus-visible:outline-2 peer-focus-visible:outline-ring hover:bg-muted"
                                    >
                                        {{
                                            coverBusy.batch
                                                ? 'Đang tải…'
                                                : batchCover
                                                  ? 'Đổi ảnh chung'
                                                  : 'Chọn ảnh'
                                        }}
                                    </span>
                                </label>
                                <span class="text-xs text-muted-foreground"
                                    >jpg / png / webp, tối đa 5 MB</span
                                >
                            </div>

                            <p
                                v-if="coverError"
                                class="text-xs text-destructive-text"
                                data-testid="fork-rieng-cover-error"
                            >
                                {{ coverError }}
                            </p>
                        </div>

                        <BatchMusicSection
                            v-model="music"
                            :folder-wants="folderWants"
                            :count="tracks?.length ?? null"
                            @dir="loadTracks"
                        />

                        <div
                            class="flex flex-col gap-1 rounded-lg border bg-muted/40 p-3 text-sm"
                            data-testid="fork-rieng-time-rules"
                        >
                            <HelpToggle
                                title="Giờ đăng: app tự xếp, bấm giờ để sửa"
                            >
                                Trong khung giờ của kênh{{
                                    rules.window ? ` (${rules.window})` : ''
                                }}, hết khung thì sang hôm sau.{{
                                    rules.cap
                                        ? ` Mỗi ngày tối đa ${rules.cap} bài (tính cả bài đã có), đủ thì sang hôm sau.`
                                        : ''
                                }}
                                Cách bài khác cùng kênh ít nhất
                                {{ rules.gap }} phút. Sớm nhất sau
                                {{ limits.min_lead_minutes }} phút.
                            </HelpToggle>
                            <span
                                v-if="slotProblem"
                                class="text-xs text-destructive-text"
                                >{{ slotProblem }}</span
                            >
                            <div
                                class="mt-1.5 flex flex-wrap items-center gap-1.5"
                                role="radiogroup"
                                aria-label="Thứ tự xếp giờ"
                            >
                                <span class="mr-1 text-xs font-medium"
                                    >Thứ tự đăng:</span
                                >
                                <button
                                    v-for="o in [
                                        {
                                            v: 'list' as const,
                                            l: 'Theo danh sách',
                                        },
                                        {
                                            v: 'random' as const,
                                            l: 'Ngẫu nhiên',
                                        },
                                        {
                                            v: 'mix' as const,
                                            l: 'Xen kẽ sản phẩm',
                                        },
                                    ]"
                                    :key="o.v"
                                    type="button"
                                    role="radio"
                                    :aria-checked="order === o.v"
                                    :class="
                                        cn(
                                            'h-7 rounded-md border px-3 text-xs font-medium transition-colors',
                                            order === o.v
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'bg-background hover:bg-muted',
                                        )
                                    "
                                    :data-testid="`fork-rieng-order-${o.v}`"
                                    @click="setOrder(o.v)"
                                >
                                    {{ o.l }}
                                </button>
                                <button
                                    v-if="order === 'random'"
                                    type="button"
                                    class="h-7 rounded-md px-2 text-xs font-medium text-primary-text hover:bg-muted"
                                    data-testid="fork-rieng-order-reshuffle"
                                    @click="setOrder('random', true)"
                                >
                                    Xáo lại
                                </button>
                                <span class="text-xs text-muted-foreground">{{
                                    order === 'random'
                                        ? 'Xáo cả lượt.'
                                        : order === 'mix'
                                          ? 'Hai video liền nhau khác sản phẩm, có chút ngẫu nhiên.'
                                          : 'Trên trước, dưới sau.'
                                }}</span>
                            </div>
                        </div>

                        <!-- Danh sách video: mỗi video một thẻ, hình nhỏ bên trái, thông tin + giờ + nút bên phải. -->
                        <div class="flex flex-col gap-2">
                            <span class="text-sm font-medium"
                                >Các video ({{ items.length }})</span
                            >
                            <ul
                                class="flex flex-col gap-3"
                                data-testid="fork-rieng-rows"
                            >
                                <li
                                    v-for="(it, n) in ordered"
                                    :key="it.id"
                                    class="flex flex-col gap-3 rounded-xl border bg-card p-3 text-sm"
                                    :data-testid="`fork-rieng-row-${it.id}`"
                                >
                                    <div
                                        class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-3"
                                    >
                                        <!-- Hình: video 9:16 (rê chuột để xem thử) và ảnh bìa 3:4 -->
                                        <div
                                            class="flex items-end gap-2 sm:row-span-2"
                                        >
                                            <ClipThumb
                                                :id="it.id"
                                                :duration="
                                                    it.duration ??
                                                    durationOf(it.id)
                                                "
                                                :name="it.file_name"
                                                class="w-14 sm:w-16"
                                                @zoom="zoomVideo(it)"
                                            />
                                            <div
                                                class="flex flex-col items-center gap-1"
                                            >
                                                <button
                                                    v-if="coverUrlOf(it.id)"
                                                    type="button"
                                                    class="block aspect-[3/4] w-12 overflow-hidden rounded-md border bg-muted focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-ring"
                                                    :aria-label="`Phóng to ảnh bìa video ${n + 1}`"
                                                    :data-testid="`fork-rieng-cover-thumb-${it.id}`"
                                                    @click="
                                                        zoomCover(
                                                            coverUrlOf(it.id)!,
                                                            `Bìa · ${it.file_name}`,
                                                        )
                                                    "
                                                >
                                                    <img
                                                        :src="
                                                            coverUrlOf(it.id)!
                                                        "
                                                        alt="Ảnh bìa"
                                                        class="size-full object-cover"
                                                    />
                                                </button>
                                                <span
                                                    v-else
                                                    class="flex aspect-[3/4] w-12 items-center justify-center rounded-md border border-dashed px-0.5 text-center text-xs leading-tight text-muted-foreground"
                                                >
                                                    {{
                                                        coverMode === 'product'
                                                            ? 'Bìa TikTok tự chọn'
                                                            : 'Chưa có bìa'
                                                    }}
                                                </span>
                                                <span
                                                    class="text-xs text-muted-foreground"
                                                    >{{
                                                        rowCover[it.id]
                                                            ? rowCover[it.id]
                                                                  .remembered
                                                                ? 'Bìa đã nhớ'
                                                                : 'Bìa riêng'
                                                            : 'Bìa'
                                                    }}</span
                                                >
                                            </div>
                                        </div>

                                        <div class="min-w-0 self-center">
                                            <span
                                                class="block truncate font-medium"
                                                :title="it.file_name"
                                                >{{ n + 1 }}.
                                                {{ it.file_name }}</span
                                            >
                                            <span
                                                v-if="it.duplicate"
                                                class="mt-0.5 inline-block rounded-md bg-secondary px-2 py-0.5 text-xs text-warning"
                                                :title="it.duplicate"
                                                >Trùng video đã có</span
                                            >
                                            <span
                                                v-if="
                                                    perVideo &&
                                                    !rowProduct[it.id] &&
                                                    videoProducts[it.id]?.code
                                                "
                                                :class="
                                                    cn(
                                                        'mt-1 flex items-center gap-2 text-sm',
                                                        videoProducts[it.id]
                                                            ?.cart
                                                            ? 'text-muted-foreground'
                                                            : 'text-destructive-text',
                                                    )
                                                "
                                                :data-testid="`fork-rieng-row-product-${it.id}`"
                                            >
                                                <img
                                                    v-if="
                                                        imageOf(
                                                            videoProducts[it.id]
                                                                ?.code,
                                                            videoProducts[it.id]
                                                                ?.quy_cach,
                                                        )
                                                    "
                                                    :src="
                                                        imageOf(
                                                            videoProducts[it.id]
                                                                ?.code,
                                                            videoProducts[it.id]
                                                                ?.quy_cach,
                                                        ) ?? undefined
                                                    "
                                                    alt=""
                                                    class="size-10 shrink-0 rounded-md border bg-muted object-cover"
                                                    loading="lazy"
                                                />
                                                <span class="min-w-0">
                                                    Giỏ:
                                                    <b>{{
                                                        videoProducts[it.id]
                                                            ?.label
                                                    }}</b>
                                                    <template
                                                        v-if="
                                                            videoProducts[it.id]
                                                                ?.gone
                                                        "
                                                        >({{
                                                            videoProducts[it.id]
                                                                ?.gone
                                                        }}) — chọn sản phẩm
                                                        khác</template
                                                    >
                                                    <template v-else
                                                        >({{
                                                            videoProducts[it.id]
                                                                ?.by === 'kid'
                                                                ? 'anh đã chọn'
                                                                : 'AI nhận ra'
                                                        }}){{
                                                            videoProducts[it.id]
                                                                ?.cart
                                                                ? ''
                                                                : ' · chưa có giỏ trên kênh này'
                                                        }}</template
                                                    >
                                                </span>
                                            </span>
                                            <span
                                                v-else-if="
                                                    perVideo &&
                                                    !rowProduct[it.id]
                                                "
                                                class="mt-1 block text-xs text-destructive-text"
                                                :data-testid="`fork-rieng-row-product-${it.id}`"
                                            >
                                                {{
                                                    videoProducts[it.id]?.guess
                                                        ? `AI đoán ${videoProducts[it.id]?.guess_label} nhưng chưa chắc: chọn sản phẩm`
                                                        : 'Chưa có sản phẩm: chọn sản phẩm'
                                                }}
                                            </span>
                                            <span
                                                v-if="mismatchOf(it.id)"
                                                class="mt-1 block text-xs text-warning"
                                                :data-testid="`fork-rieng-row-mismatch-${it.id}`"
                                            >
                                                {{ mismatchOf(it.id) }}
                                            </span>
                                            <div
                                                v-if="
                                                    perVideo ||
                                                    rowProduct[it.id]
                                                "
                                                class="mt-1.5 max-w-80"
                                            >
                                                <ProductPicker
                                                    :model-value="
                                                        rowProduct[it.id] ?? ''
                                                    "
                                                    :options="productOptions"
                                                    :placeholder="
                                                        needsPick(it.id)
                                                            ? 'Chọn sản phẩm cho video này…'
                                                            : 'Đổi sản phẩm cho video này…'
                                                    "
                                                    :testid="`fork-rieng-row-picker-${it.id}`"
                                                    @update:model-value="
                                                        (v: string) =>
                                                            (rowProduct = {
                                                                ...rowProduct,
                                                                [it.id]: v,
                                                            })
                                                    "
                                                />
                                            </div>
                                        </div>

                                        <div
                                            class="col-span-2 flex min-w-0 flex-col gap-2 sm:col-span-1"
                                        >
                                            <div
                                                class="flex flex-wrap items-center gap-2"
                                            >
                                                <DateTimePicker
                                                    :model-value="
                                                        times[it.id] ?? ''
                                                    "
                                                    class="w-full sm:w-60"
                                                    :placeholder="
                                                        slotsBusy
                                                            ? 'Đang tìm giờ trống…'
                                                            : 'Chưa có giờ trống'
                                                    "
                                                    :aria-label="`Giờ đăng video ${n + 1}`"
                                                    :testid="`fork-rieng-time-${it.id}`"
                                                    @update:model-value="
                                                        (v: string) =>
                                                            setTime(it.id, v)
                                                    "
                                                />
                                                <span
                                                    v-if="edited[it.id]"
                                                    class="rounded-md bg-secondary px-2 py-0.5 text-xs text-muted-foreground"
                                                    >Giờ bạn chọn</span
                                                >
                                                <span
                                                    v-else-if="times[it.id]"
                                                    class="text-xs text-muted-foreground"
                                                    >App đề xuất</span
                                                >
                                                <Button
                                                    v-if="edited[it.id]"
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    class="h-7 px-2 text-xs"
                                                    :data-testid="`fork-rieng-time-auto-${it.id}`"
                                                    @click="autoTime(it.id)"
                                                    >Để app tự xếp</Button
                                                >
                                            </div>
                                            <p
                                                v-if="spacing[it.id]"
                                                :class="
                                                    cn(
                                                        'text-xs',
                                                        spacing[it.id].tight
                                                            ? 'text-warning'
                                                            : 'text-muted-foreground',
                                                    )
                                                "
                                                :data-testid="`fork-rieng-time-gap-${it.id}`"
                                            >
                                                {{ spacing[it.id].left
                                                }}<template
                                                    v-if="spacing[it.id].gap"
                                                >
                                                    ·
                                                    {{
                                                        spacing[it.id].gap
                                                    }}</template
                                                >
                                            </p>
                                            <p
                                                v-for="m in slotInfo[it.id]
                                                    ?.messages ?? []"
                                                :key="m"
                                                :class="
                                                    cn(
                                                        'text-xs',
                                                        slotInfo[it.id]
                                                            ?.status === 'error'
                                                            ? 'text-destructive-text'
                                                            : slotInfo[it.id]
                                                                    ?.status ===
                                                                'warn'
                                                              ? 'text-warning'
                                                              : 'text-muted-foreground',
                                                    )
                                                "
                                                :data-testid="`fork-rieng-time-msg-${it.id}`"
                                            >
                                                {{ m }}
                                            </p>
                                            <div
                                                v-if="plannedMusic[it.id]"
                                                class="flex min-w-0 items-center gap-1.5 text-sm"
                                                :data-testid="`fork-rieng-row-music-${it.id}`"
                                            >
                                                <IconMusic
                                                    class="size-4 shrink-0 text-muted-foreground"
                                                />
                                                <TrackPlayButton
                                                    :dir="music.dir"
                                                    :rel="plannedMusic[it.id]"
                                                    :data-testid="`fork-rieng-row-music-play-${it.id}`"
                                                />
                                                <select
                                                    :value="plannedMusic[it.id]"
                                                    class="h-8 min-w-0 flex-1 rounded-md border bg-background px-2 text-sm"
                                                    aria-label="Bài nhạc của video này"
                                                    :data-testid="`fork-rieng-row-music-select-${it.id}`"
                                                    @change="
                                                        rowMusic[it.id] = (
                                                            $event.target as HTMLSelectElement
                                                        ).value
                                                    "
                                                >
                                                    <option
                                                        v-for="t in tracks ??
                                                        []"
                                                        :key="t.rel"
                                                        :value="t.rel"
                                                    >
                                                        {{ t.name }}
                                                    </option>
                                                </select>
                                            </div>
                                            <div
                                                class="flex flex-wrap items-center gap-1.5"
                                            >
                                                <label
                                                    class="relative inline-flex"
                                                >
                                                    <input
                                                        type="file"
                                                        accept="image/jpeg,image/png,image/webp"
                                                        class="peer sr-only"
                                                        :data-testid="`fork-rieng-row-file-${it.id}`"
                                                        @change="
                                                            uploadCover(
                                                                $event,
                                                                it.id,
                                                            )
                                                        "
                                                    />
                                                    <span
                                                        class="inline-flex h-8 cursor-pointer items-center rounded-md border px-3 text-sm font-medium whitespace-nowrap peer-focus-visible:outline-2 peer-focus-visible:outline-ring hover:bg-muted"
                                                    >
                                                        {{
                                                            coverBusy[
                                                                `up-${it.id}`
                                                            ]
                                                                ? 'Đang tải…'
                                                                : 'Tải ảnh bìa'
                                                        }}
                                                    </span>
                                                </label>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    class="h-8"
                                                    :data-testid="`fork-rieng-frame-btn-${it.id}`"
                                                    @click="
                                                        frameOpen[it.id] =
                                                            !frameOpen[it.id]
                                                    "
                                                >
                                                    {{
                                                        frameOpen[it.id]
                                                            ? 'Ẩn khung'
                                                            : 'Chọn khung'
                                                    }}
                                                </Button>
                                                <Button
                                                    v-if="rowCover[it.id]"
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    class="h-8"
                                                    :data-testid="`fork-rieng-cover-clear-${it.id}`"
                                                    @click="
                                                        clearRowCover(it.id)
                                                    "
                                                >
                                                    Bỏ bìa riêng
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    class="h-8"
                                                    @click="
                                                        overrides[it.id] = {
                                                            caption:
                                                                overrides[it.id]
                                                                    ?.caption ??
                                                                '',
                                                            tags:
                                                                overrides[it.id]
                                                                    ?.tags ??
                                                                '',
                                                            open: !overrides[
                                                                it.id
                                                            ]?.open,
                                                        }
                                                    "
                                                >
                                                    {{
                                                        overrides[it.id]?.open
                                                            ? 'Ẩn caption riêng'
                                                            : 'Sửa caption riêng'
                                                    }}
                                                </Button>
                                            </div>
                                        </div>
                                    </div>

                                    <div
                                        v-if="frameOpen[it.id]"
                                        class="flex flex-wrap items-start gap-3 rounded-lg border bg-muted/40 p-3"
                                    >
                                        <video
                                            :id="`rieng-frame-${it.id}`"
                                            :src="`/auto/kho/video/${it.id}`"
                                            class="h-44 rounded bg-black"
                                            preload="metadata"
                                            muted
                                            playsinline
                                            @loadedmetadata="
                                                onMeta(it.id, $event)
                                            "
                                        />
                                        <div
                                            class="flex min-w-48 flex-1 flex-col gap-2"
                                        >
                                            <input
                                                type="range"
                                                min="0"
                                                :max="frameDur[it.id] ?? 0"
                                                step="0.1"
                                                :value="frameT[it.id] ?? 0"
                                                :disabled="!frameDur[it.id]"
                                                class="w-full"
                                                @input="
                                                    seek(
                                                        it.id,
                                                        Number(
                                                            (
                                                                $event.target as HTMLInputElement
                                                            ).value,
                                                        ),
                                                    )
                                                "
                                            />
                                            <span
                                                class="text-xs text-muted-foreground tabular-nums"
                                                >Giây
                                                {{
                                                    (
                                                        frameT[it.id] ?? 0
                                                    ).toLocaleString('vi-VN', {
                                                        minimumFractionDigits: 1,
                                                        maximumFractionDigits: 1,
                                                    })
                                                }}
                                                /
                                                {{
                                                    (
                                                        frameDur[it.id] ?? 0
                                                    ).toLocaleString('vi-VN', {
                                                        minimumFractionDigits: 1,
                                                        maximumFractionDigits: 1,
                                                    })
                                                }}</span
                                            >
                                            <Button
                                                type="button"
                                                size="sm"
                                                :disabled="
                                                    coverBusy[`fr-${it.id}`]
                                                "
                                                class="self-start"
                                                :data-testid="`fork-rieng-frame-take-${it.id}`"
                                                @click="takeFrame(it.id)"
                                            >
                                                {{
                                                    coverBusy[`fr-${it.id}`]
                                                        ? 'Đang lấy…'
                                                        : 'Lấy khung này'
                                                }}
                                            </Button>
                                        </div>
                                    </div>
                                    <div
                                        v-if="overrides[it.id]?.open"
                                        class="flex flex-col gap-1.5"
                                    >
                                        <textarea
                                            v-model="overrides[it.id].caption"
                                            :class="areaCls"
                                            placeholder="Caption riêng (để trống = dùng caption chung)"
                                        />
                                        <Input
                                            v-model="overrides[it.id].tags"
                                            placeholder="Hashtag riêng (để trống = dùng hashtag chung)"
                                        />
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </template>
                </template>
                <!-- BƯỚC 2: xem trước -->
                <template v-else-if="step === 'preview' && plan">
                    <Callout v-if="plan.left > 0" tone="warn">
                        Chỉ xếp được {{ okCount }} video. Còn
                        {{ plan.left }} video chưa có giờ trống, sẽ để lại để
                        bạn đăng sau.
                    </Callout>
                    <Callout v-if="hasWarn" tone="warn">
                        Có video cần xem lại (dòng màu vàng: sản phẩm khác với
                        video, hoặc giờ gần bài khác dưới {{ rules.gap }} phút).
                        Quay lại sửa, hoặc bấm "Vẫn hẹn" nếu chắc chắn.
                    </Callout>
                    <ul
                        class="flex flex-col divide-y rounded-lg border text-sm"
                        data-testid="fork-rieng-preview"
                    >
                        <li
                            v-for="r in plan.rows"
                            :key="r.id"
                            class="flex flex-col gap-1 p-3"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <ClipThumb
                                    :id="r.id"
                                    :duration="durationOf(r.id)"
                                    :name="nameOf(r)"
                                    class="w-9"
                                    @zoom="
                                        zoomVideo({
                                            id: r.id,
                                            file_name: nameOf(r),
                                        })
                                    "
                                />
                                <button
                                    v-if="r.cover?.url"
                                    type="button"
                                    class="block h-12 w-9 shrink-0 overflow-hidden rounded border bg-muted"
                                    :aria-label="`Phóng to ảnh bìa ${nameOf(r)}`"
                                    :data-testid="`fork-rieng-preview-cover-${r.id}`"
                                    @click="
                                        zoomCover(
                                            r.cover.url!,
                                            `Bìa · ${nameOf(r)}`,
                                        )
                                    "
                                >
                                    <img
                                        :src="r.cover.url"
                                        alt="Ảnh bìa"
                                        class="size-full object-cover"
                                    />
                                </button>
                                <span
                                    class="min-w-0 flex-1 truncate font-medium"
                                >
                                    {{ nameOf(r) }}
                                    <span
                                        v-if="r.product"
                                        class="mt-0.5 flex items-center gap-1.5 text-sm font-normal"
                                        :data-testid="`fork-rieng-preview-product-${r.id}`"
                                    >
                                        <img
                                            v-if="imageOf(r.product.code)"
                                            :src="
                                                imageOf(r.product.code) ??
                                                undefined
                                            "
                                            alt=""
                                            class="size-7 shrink-0 rounded border bg-muted object-cover"
                                            loading="lazy"
                                        />
                                        Giỏ:
                                        <b class="truncate">{{
                                            r.product.label
                                        }}</b>
                                        <span class="text-muted-foreground"
                                            >({{
                                                {
                                                    video: 'theo video',
                                                    chosen: 'chọn riêng',
                                                    shared: 'sản phẩm chung',
                                                }[r.product.from]
                                            }})</span
                                        >
                                    </span>
                                    <span
                                        v-if="r.caption_from"
                                        class="block truncate text-xs font-normal text-muted-foreground"
                                        :title="r.caption ?? ''"
                                    >
                                        Caption
                                        {{
                                            r.caption_from === 'ai'
                                                ? 'AI viết'
                                                : 'anh đã viết'
                                        }}: {{ r.caption }}
                                    </span>
                                    <span
                                        v-if="r.cover"
                                        class="block text-xs font-normal text-muted-foreground"
                                        >Bìa: {{ r.cover.note }}</span
                                    >
                                    <span
                                        v-if="r.music?.rel"
                                        class="mt-0.5 flex items-center gap-1.5 text-xs font-normal text-muted-foreground"
                                        :data-testid="`fork-rieng-preview-music-${r.id}`"
                                    >
                                        <TrackPlayButton
                                            :dir="music.dir"
                                            :rel="r.music.rel"
                                        />
                                        Nhạc:
                                        <b class="truncate text-foreground">{{
                                            r.music.name
                                        }}</b>
                                        ({{
                                            music.mode === 'replace'
                                                ? 'thay tiếng gốc'
                                                : `trộn, nhỏ hơn ${-music.gain_db} dB`
                                        }})
                                    </span>
                                    <span
                                        v-else-if="r.music?.kind === 'folder'"
                                        class="block text-xs font-normal text-muted-foreground"
                                        :data-testid="`fork-rieng-preview-music-${r.id}`"
                                        >Nhạc: bốc ngẫu nhiên từ kho nhạc
                                        <b class="text-foreground">{{
                                            r.music.name
                                        }}</b>
                                        của thư mục video</span
                                    >
                                    <span
                                        v-else-if="r.music?.kind === 'none'"
                                        class="block text-xs font-normal text-muted-foreground"
                                        :data-testid="`fork-rieng-preview-music-${r.id}`"
                                        >Nhạc: không ghép</span
                                    >
                                </span>
                                <span class="tabular-nums">{{
                                    fmt(r.at)
                                }}</span>
                                <span
                                    :class="
                                        cn(
                                            'rounded-md px-2 py-0.5 text-xs font-medium',
                                            chip(r.status),
                                        )
                                    "
                                >
                                    {{
                                        {
                                            ok: 'Ổn',
                                            warn: 'Cần xem lại',
                                            error: 'Không hẹn được',
                                            skip: 'Để lại',
                                        }[r.status]
                                    }}
                                </span>
                            </div>
                            <p v-if="r.duplicate" class="text-xs text-warning">
                                {{ r.duplicate }}
                            </p>
                            <p
                                v-for="m in r.messages"
                                :key="m"
                                class="text-xs text-muted-foreground"
                            >
                                {{ m }}
                            </p>
                        </li>
                    </ul>
                </template>

                <!-- BƯỚC 3: kết quả -->
                <template v-else-if="step === 'result' && plan">
                    <Callout
                        :tone="
                            (plan.failed ?? 0) > 0 || (plan.done ?? 0) === 0
                                ? 'warn'
                                : 'success'
                        "
                        data-testid="fork-rieng-result"
                    >
                        Đã hẹn giờ {{ plan.done ?? 0 }} video{{
                            plan.channel ? ` cho ${plan.channel}` : ''
                        }}.
                        <template v-if="(plan.failed ?? 0) > 0">
                            Lỗi {{ plan.failed }} video (đã trả về
                            kho).</template
                        >
                        <template v-if="plan.left > 0">
                            Còn {{ plan.left }} video chưa có giờ
                            trống.</template
                        >
                    </Callout>
                    <ul
                        class="flex flex-col divide-y rounded-lg border text-sm"
                    >
                        <li
                            v-for="r in plan.rows"
                            :key="r.id"
                            class="flex flex-col gap-1 p-3"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <ClipThumb
                                    :id="r.id"
                                    :duration="durationOf(r.id)"
                                    :name="nameOf(r)"
                                    class="w-9"
                                    @zoom="
                                        zoomVideo({
                                            id: r.id,
                                            file_name: nameOf(r),
                                        })
                                    "
                                />
                                <span
                                    class="min-w-0 flex-1 truncate font-medium"
                                    >{{ nameOf(r) }}</span
                                >
                                <span class="tabular-nums">{{
                                    r.result === 'done' ? fmt(r.at) : ''
                                }}</span>
                                <span
                                    :class="
                                        cn(
                                            'rounded-md px-2 py-0.5 text-xs font-medium',
                                            chip(
                                                r.result === 'done'
                                                    ? 'ok'
                                                    : r.result === 'skip'
                                                      ? 'skip'
                                                      : 'error',
                                            ),
                                        )
                                    "
                                >
                                    {{
                                        r.result === 'done'
                                            ? 'Đã hẹn giờ'
                                            : r.result === 'skip'
                                              ? 'Để lại'
                                              : 'Lỗi'
                                    }}
                                </span>
                            </div>
                            <p
                                v-if="r.error"
                                class="text-xs text-destructive-text"
                            >
                                {{ r.error }}
                            </p>
                            <p
                                v-for="m in r.result === 'error' && !r.error
                                    ? r.messages
                                    : []"
                                :key="m"
                                class="text-xs text-muted-foreground"
                            >
                                {{ m }}
                            </p>
                        </li>
                    </ul>
                </template>
            </div>

            <div
                class="flex shrink-0 flex-wrap items-center justify-end gap-2 border-t bg-background px-5 py-3.5 sm:px-6"
            >
                <template v-if="step === 'form'">
                    <Button variant="outline" @click="close">Đóng</Button>
                    <Button
                        :disabled="busy || !usable.length"
                        data-testid="fork-rieng-preview-btn"
                        @click="preview"
                    >
                        {{ busy ? 'Đang kiểm tra…' : 'Xem trước lịch' }}
                    </Button>
                </template>
                <template v-else-if="step === 'preview'">
                    <Button
                        variant="outline"
                        :disabled="busy"
                        @click="step = 'form'"
                        >Quay lại sửa</Button
                    >
                    <Button
                        :disabled="busy || okCount === 0"
                        data-testid="fork-rieng-confirm"
                        @click="confirm"
                    >
                        {{
                            busy
                                ? 'Đang hẹn giờ…'
                                : hasWarn
                                  ? 'Vẫn hẹn'
                                  : `Hẹn giờ ${okCount} video`
                        }}
                    </Button>
                </template>
                <Button v-else @click="close">Xong</Button>
            </div>
        </DialogContent>

        <MediaLightbox
            :open="lightbox !== null"
            :kind="lightbox?.kind ?? 'image'"
            :src="lightbox?.src ?? null"
            :title="lightbox?.title"
            :poster="lightbox?.poster"
            @update:open="(v: boolean) => !v && (lightbox = null)"
        />
    </Dialog>
</template>
