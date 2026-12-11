<script setup lang="ts">
// Trang riêng của bản Việt hoá: thư viện video (Xưởng Video) sẵn sàng đăng.
// Chữ trên trang viết thẳng bằng tiếng Việt (không qua lang/en).
import { Link, router } from '@inertiajs/vue3';
import {
    IconArchive,
    IconChecks,
    IconCircleCheck,
    IconChevronDown,
    IconFolder,
    IconFolderShare,
    IconLayoutList,
    IconRefresh,
    IconSearch,
    IconTable,
    IconTrash,
    IconVideoOff,
    IconX,
} from '@tabler/icons-vue';
import { useDebounceFn } from '@vueuse/core';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';

import { groupByDay, type KhoVideo } from '@/components/fork/kho/kho';
import KhoPager from '@/components/fork/kho/KhoPager.vue';
import KhoSwitch from '@/components/fork/kho/KhoSwitch.vue';
import MoveToRiengDialog from '@/components/fork/kho/MoveToRiengDialog.vue';
import {
    type BulkResult,
    bulkToast,
    callJson,
    postJson,
} from '@/components/fork/kho/rieng';
import VideoCard from '@/components/fork/kho/VideoCard.vue';
import AutoShell from '@/components/fork/shared/AutoShell.vue';
import Callout from '@/components/fork/shared/Callout.vue';
import EmptyState from '@/components/fork/shared/EmptyState.vue';
import ProductThumb from '@/components/fork/shared/ProductThumb.vue';
import SectionHeading from '@/components/fork/shared/SectionHeading.vue';
import {
    cardCls,
    tableWrapCls,
    tdCls,
    thCls,
    toneClasses,
} from '@/components/fork/shared/status';
import { useVisitLoading } from '@/components/fork/shared/useVisitLoading';
import { openVideo as openViewer } from '@/components/fork/viewer';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import {
    confirm as confirmDialog,
    confirmWithOption,
} from '@/composables/useConfirm';
import { useDragSelect } from '@/composables/useDragSelect';
import dayjs from '@/dayjs';
import { cn } from '@/lib/utils';

interface MatrixRow {
    code: string | null;
    name: string;
    image?: string | null;
    quy_cach: string | null;
    quy_cach_name: string | null;
    new: number;
    scheduled: number;
    posted: number;
    failed: number;
    skipped: number;
}

interface Blocker {
    code: string;
    severity: string;
    count: number;
    message: string;
    action: string;
    href: string | null;
    /** Đường dẫn lọc đúng nhóm video này (tab=cho&ly_do=...&product=...). */
    filter_href?: string | null;
    filter_count?: number;
    product_code?: string | null;
}

const props = defineProps<{
    kho: {
        path: string;
        done_path: string;
        error_path: string;
        exists: boolean;
        legacy_ra: boolean;
        waiting: number;
        error: number;
    };
    hub: {
        enabled: boolean;
        url: string;
        state: string;
        label: string;
        pending: number;
    };
    retention: { value: string; options: { value: string; label: string }[] };
    matrix: MatrixRow[];
    products: {
        code: string;
        name: string;
        image?: string | null;
        count: number;
    }[];
    filters: {
        tab: string;
        product: string;
        legacy: boolean;
        sort?: string;
        q?: string;
        day?: string;
        ly_do?: string;
    };
    days: string[];
    counts: Record<string, number>;
    /** Số video chọn được theo bộ lọc đang xem (cho "Chọn tất cả"). */
    selectable_count?: number;
    legacy_count: number;
    blockers: Blocker[];
    videos: {
        data: KhoVideo[];
        current_page: number;
        last_page: number;
        total: number;
    };
    updated_at: string;
    last_ingest_at: string | null;
}>();

const busy = ref('');
const advancedOpen = ref(false);
const techOpen = ref(false);
const { loading, callbacks } = useVisitLoading();

// Mở trang không chỉ định tab mà tab mặc định trống: tự chọn tab đầu tiên có video.
const AUTO_ORDER = ['cho', 'xep', 'loi', 'dang'];
const autoTarget = (): string | null => {
    if (typeof window === 'undefined') {
        return null;
    }

    const f = props.filters;

    if (
        new URLSearchParams(window.location.search).has('tab') ||
        f.tab !== 'cho' ||
        (props.counts.cho ?? 0) > 0
    ) {
        return null;
    }

    if (f.product || f.q || f.day || f.legacy) {
        return null;
    }

    return AUTO_ORDER.find((k) => (props.counts[k] ?? 0) > 0) ?? null;
};
const autoTab = autoTarget();
const autoPending = ref(autoTab !== null);
const autoNote = ref('');

const tabs = [
    { key: 'cho', label: 'Chờ đăng' },
    { key: 'xep', label: 'Đã hẹn giờ' },
    { key: 'dang', label: 'Đã đăng' },
    { key: 'loi', label: 'Lỗi và bỏ qua' },
    { key: 'all', label: 'Tất cả' },
];

const fmtClock = (iso: string | null) =>
    iso ? dayjs(iso).format('HH:mm DD/MM') : '—';

const opts = {
    preserveScroll: true,
    onFinish: () => (busy.value = ''),
};

const saveRetention = (value: string) => {
    busy.value = 'retention';
    router.patch('/auto/kho/settings', { retention: value }, opts);
};

const ping = () => {
    busy.value = 'ping';
    router.post('/auto/kho/ping', {}, opts);
};

const scan = () => {
    busy.value = 'scan';
    router.post('/auto/kho/scan', {}, opts);
};

type Patch = Partial<{
    tab: string;
    product: string;
    legacy: boolean;
    page: number;
    sort: string;
    q: string;
    day: string;
    ly_do: string;
}>;

// Tên ngắn của lý do chờ (chip lọc đang bật).
const LY_DO_LABEL: Record<string, string> = {
    no_caption: 'Thiếu caption',
    no_cart: 'Chưa chọn giỏ hàng',
    cart_broken: 'Giỏ hàng không dùng được',
    product_off: 'Sản phẩm đang tắt',
    channel_off: 'Kênh đang tắt',
    no_channel: 'Chưa có kênh tự động đăng',
    no_file: 'Chưa thấy file mp4',
    no_slot: 'Chưa có khung giờ trống',
    held: 'Đã bỏ xếp lịch để sửa',
};

// Bấm "Xem N video" ở khung vàng: lọc đúng nhóm video đó (đọc tab / ly_do / product từ filter_href).
const showBlocked = (b: Blocker) => {
    const q = new URLSearchParams((b.filter_href ?? '').split('?')[1] ?? '');
    const lyDo = q.get('ly_do') ?? b.code;

    go({ tab: 'cho', ly_do: lyDo, product: q.get('product') ?? '' });
};

const enableProduct = (code: string) => {
    router.patch(
        `/auto/products/${code}`,
        { enabled: true },
        { preserveScroll: true },
    );
};

// Lần tự làm mới đang bay: phải huỷ ngay khi người dùng đổi bộ lọc, kẻo dữ liệu của bộ lọc cũ ghi đè lưới mới.
let pollCancel: { cancel: () => void } | null = null;
let visiting = false;

// Chip sản phẩm sáng lên ngay khi bấm (không chờ máy chủ trả lưới mới); khi dữ liệu về thì theo filters thật.
const pickedProduct = ref<string | null>(null);

watch(
    () => props.filters.product,
    () => (pickedProduct.value = null),
);

const activeProduct = computed(
    () => pickedProduct.value ?? props.filters.product,
);

const pickProduct = (code: string) => {
    go({ product: activeProduct.value === code ? '' : code });
};

// Đổi trang / tab / bộ lọc: kéo về đầu lưới (mượt) để không bị kẹt ở cuối trang cũ.
const gridTop = ref<HTMLElement | null>(null);

const scrollToGrid = () => {
    const el = gridTop.value;

    if (el && el.getBoundingClientRect().top < 0) {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
};

const go = (patch: Patch) => {
    if ('product' in patch) {
        pickedProduct.value = patch.product ?? '';
    }

    pollCancel?.cancel();
    pollCancel = null;

    if ('tab' in patch) {
        autoNote.value = '';
    }

    // Đổi tab hay bộ lọc thì bỏ các video đang chọn (đổi trang hoặc cách sắp xếp thì giữ).
    if (Object.keys(patch).some((k) => k !== 'page' && k !== 'sort')) {
        clearPicked();
    }

    scrollToGrid();

    const next = {
        tab: props.filters.tab,
        product: props.filters.product,
        legacy: props.filters.legacy,
        sort: props.filters.sort ?? 'moi',
        q: props.filters.q ?? '',
        day: props.filters.day ?? '',
        ly_do: props.filters.ly_do ?? '',
        // Đổi tab thì bỏ lọc theo lý do chờ (chỉ có nghĩa ở tab "Chờ đăng").
        ...('tab' in patch && !('ly_do' in patch) ? { ly_do: '' } : {}),
        // Đổi tab thì ngày đang chọn không còn ý nghĩa (mỗi tab tính ngày theo cách khác).
        ...('tab' in patch && !('day' in patch) ? { day: '' } : {}),
        ...patch,
    };
    const query: Record<string, string | number> = { tab: next.tab };

    if (next.product) {
        query.product = next.product;
    }

    if (next.legacy) {
        query.legacy = 1;
    }

    if (next.sort && next.sort !== 'moi') {
        query.sort = next.sort;
    }

    if (next.q) {
        query.q = next.q;
    }

    if (next.day) {
        query.day = next.day;
    }

    if (next.ly_do) {
        query.ly_do = next.ly_do;
    }

    if (patch.page) {
        query.page = patch.page;
    }

    router.get('/auto/kho', query, {
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            visiting = true;
            callbacks.onStart();
        },
        onFinish: () => {
            visiting = false;
            pickedProduct.value = null;
            callbacks.onFinish();
        },
    });
};

// ----- Tìm kiếm trong caption / tên file (chờ người dùng gõ xong mới tải).
const search = ref(props.filters.q ?? '');
const runSearch = useDebounceFn((v: string) => go({ q: v.trim() }), 350);

watch(search, (v) => {
    if (v.trim() !== (props.filters.q ?? '')) {
        runSearch(v);
    }
});

const sort = computed(() => props.filters.sort ?? 'moi');

const filtered = computed(
    () =>
        props.filters.product !== '' ||
        (props.filters.q ?? '') !== '' ||
        (props.filters.day ?? '') !== '' ||
        (props.filters.ly_do ?? '') !== '' ||
        props.filters.legacy,
);

const clearFilters = () => {
    search.value = '';
    go({ product: '', q: '', legacy: false, day: '', ly_do: '' });
};

// ----- Nhóm theo ngày (nhớ lựa chọn của người dùng).
const grouped = ref(false);

onMounted(() => {
    try {
        grouped.value = localStorage.getItem('fork-kho-grouped') === '1';
    } catch {
        grouped.value = false;
    }
});

watch(grouped, (v) => {
    try {
        localStorage.setItem('fork-kho-grouped', v ? '1' : '0');
    } catch {
        // Trình duyệt chặn lưu trữ: bỏ qua, chỉ không nhớ được lựa chọn.
    }
});

// Mỗi ngày đúng một nhóm (không lặp tiêu đề ngày dù danh sách xếp theo cách khác).
const groups = computed(() =>
    grouped.value
        ? groupByDay(props.videos.data)
        : [{ key: '', label: '', items: props.videos.data }],
);

// Bấm thẻ video: mở khung xem dùng chung, ←/→ chuyển trong danh sách đang hiển thị.
const openVideo = (v: KhoVideo) =>
    openViewer(
        props.videos.data.map((x) => x.id),
        v.id,
        props.videos.data,
    );

// ----- Chọn nhiều video (như Kho riêng): bấm / kéo / Shift, "Chọn tất cả", rồi chuyển Kho riêng, thử lại, đánh dấu đã đăng, xoá.
// Nhớ cả khi sang trang khác: id -> thông tin đủ để biết làm được việc gì (không cần video còn ở trang đang xem).
interface Pick {
    file_name: string;
    status: string;
    source: string | null;
}

const SELECT_MAX = 1000;
const selectMode = ref(false);
const picked = ref<Record<number, Pick>>({});
const pickedIds = computed(() => Object.keys(picked.value).map(Number));
const retrying = ref(false);
const barVisible = computed(() => pickedIds.value.length > 0 || selectMode.value);
const grid = ref<HTMLElement | null>(null);
let lastIdx = -1;

const pickOf = (v: {
    file_name: string;
    status: string;
    source?: string | null;
}): Pick => ({
    file_name: v.file_name,
    status: v.status,
    source: v.source ?? null,
});

const clearPicked = () => {
    picked.value = {};
    lastIdx = -1;
};

const toggleSelectMode = () => {
    selectMode.value = !selectMode.value;
};

// Luôn gán một object MỚI cho `picked` (không sửa tại chỗ) để giao diện chắc chắn cập nhật.
const setPicked = (fn: (next: typeof picked.value) => void) => {
    const next = { ...picked.value };
    fn(next);
    picked.value = next;
};

// Bấm chọn / bỏ chọn; giữ Shift thì chọn cả đoạn từ video bấm trước đó.
const togglePick = (v: KhoVideo, shift: boolean) => {
    if (!v.selectable) {
        return;
    }

    const list = props.videos.data;
    const i = list.findIndex((x) => x.id === v.id);
    const on = !(v.id in picked.value);
    const range =
        shift && lastIdx >= 0 && lastIdx !== i
            ? list.slice(Math.min(lastIdx, i), Math.max(lastIdx, i) + 1)
            : [v];

    setPicked((next) => {
        for (const x of range) {
            if (!x.selectable) {
                continue;
            }

            if (on) {
                next[x.id] = pickOf(x);
            } else {
                delete next[x.id];
            }
        }
    });

    lastIdx = i;
};

// "Chọn tất cả" chọn mọi video chọn được theo bộ lọc hiện tại (mọi trang, tối đa 1000); danh sách chỉ tải khi anh bấm.
const selectableCount = computed(() => props.selectable_count ?? 0);
const capped = computed(() => selectableCount.value > SELECT_MAX);
const selectAllIds = ref<number[]>([]);
const selectingAll = ref(false);
const allSelected = computed(
    () =>
        selectAllIds.value.length > 0 &&
        selectAllIds.value.every((id) => id in picked.value),
);
const pagePlain = computed(() => props.videos.data.filter((v) => v.selectable));

// Đổi bộ lọc hoặc số lượng thì danh sách "Chọn tất cả" đã tải không còn đúng nữa.
watch(
    () => JSON.stringify([props.filters, props.selectable_count]),
    () => {
        selectAllIds.value = [];
    },
);

const selectAllQuery = (): string => {
    const f = props.filters;
    const q = new URLSearchParams({ tab: f.tab });

    if (f.product) {
        q.set('product', f.product);
    }

    if (f.legacy) {
        q.set('legacy', '1');
    }

    for (const k of ['q', 'day', 'ly_do'] as const) {
        if (f[k]) {
            q.set(k, f[k]);
        }
    }

    return q.toString();
};

// Ô "Chọn tất cả": để trình duyệt tự đổi dấu tick rồi đặt lại theo trạng thái thật sau khi chọn/bỏ chọn xong.
const onSelectAllChange = (e: Event) => {
    const el = e.target as HTMLInputElement;
    void toggleAll().finally(() => {
        el.checked = allSelected.value;
    });
};

const toggleAll = async () => {
    if (selectingAll.value) {
        return;
    }

    if (allSelected.value) {
        const ids = selectAllIds.value;

        setPicked((next) => {
            for (const id of ids) {
                delete next[id];
            }
        });

        return;
    }

    selectingAll.value = true;

    try {
        const r = await callJson<{
            total: number;
            max: number;
            capped: boolean;
            items: (Pick & { id: number })[];
        }>('GET', `/auto/kho/chon-tat-ca?${selectAllQuery()}`);

        if (!r.ok || !r.data) {
            toast.error('Chưa chọn được, anh thử lại');

            return;
        }

        selectAllIds.value = r.data.items.map((s) => s.id);
        setPicked((next) => {
            for (const s of r.data!.items) {
                next[s.id] = pickOf(s);
            }
        });

        if (!r.data.items.length) {
            toast.info('Không có video nào để chọn');
        } else if (r.data.capped) {
            toast.info(
                `Chỉ chọn tối đa ${r.data.max} video một lần (còn ${r.data.total - r.data.items.length} video nữa, làm xong anh chọn tiếp)`,
            );
        }
    } finally {
        selectingAll.value = false;
    }
};

// Chọn các video chọn được ngay trên trang đang xem.
const selectPage = () => {
    setPicked((next) => {
        for (const v of pagePlain.value) {
            next[v.id] = pickOf(v);
        }
    });
};

// Kéo để chọn, phím tắt Ctrl+A / Esc: dùng chung với Kho riêng.
const { band, holdingId, onDragStart, onContextMenu, dragging, suppressed } =
    useDragSelect({
        grid,
        picked,
        entry: (id) => {
            const x = props.videos.data.find((v) => v.id === id);

            return x?.selectable ? pickOf(x) : null;
        },
        shortcutsActive: () => selectMode.value || pickedIds.value.length > 0,
        selectAll: () => void toggleAll(),
        escape: () => {
            if (pickedIds.value.length) {
                clearPicked();
            } else {
                selectMode.value = false;
            }
        },
    });

const onCardToggle = (v: KhoVideo, shift: boolean) => {
    if (!suppressed()) {
        togglePick(v, shift);
    }
};

const onCardOpen = (v: KhoVideo) => {
    if (!suppressed()) {
        openVideo(v);
    }
};

// "Thử lại" cho video lỗi (máy chủ kiểm lại từng video); "Chuyển sang Kho riêng" cho video Xưởng làm.
const retryIds = computed(() =>
    Object.entries(picked.value)
        .filter(([, p]) => p.status === 'failed')
        .map(([id]) => Number(id)),
);
const moveIds = computed(() =>
    Object.entries(picked.value)
        .filter(([, p]) => p.source === 'hub')
        .map(([id]) => Number(id)),
);
const MOVE_MAX = 300;
const moveOpen = ref(false);

const moved = () => {
    clearPicked();
    router.reload();
};

const retryPicked = async () => {
    const ids = retryIds.value;

    if (!ids.length || retrying.value) {
        return;
    }

    retrying.value = true;

    let retried = 0;
    const refused: { id: number; reason: string }[] = [];
    let failed = false;

    // Máy chủ nhận tối đa 200 video mỗi lần.
    for (let i = 0; i < ids.length && !failed; i += 200) {
        const r = await postJson<{
            retried: number;
            refused: { id: number; reason: string }[];
        }>('/auto/kho/thu-lai-nhieu', { ids: ids.slice(i, i + 200) });

        if (r) {
            retried += r.retried;
            refused.push(...r.refused);
        } else {
            failed = true;
        }
    }

    retrying.value = false;

    if (failed && !retried && !refused.length) {
        toast.error('Chưa thử lại được, anh thử lại sau.');

        return;
    }

    if (retried > 0) {
        toast.success(
            `Đã đưa ${retried} video về kho. App sẽ xếp lịch đăng lại ở lượt kế tiếp.`,
        );
    }

    if (refused.length) {
        toast.warning(
            `${refused.length} video chưa thử lại được: ${refused[0].reason}`,
        );
    }

    clearPicked();
    // reload() giữ nguyên bộ lọc, trang đang xem và vị trí cuộn.
    router.reload();
};

const reloadVideos = () => router.reload();

const bulkCall = async (url: string, body: Record<string, unknown>) => {
    const r = await callJson<{ ok: boolean; results?: BulkResult[] }>(
        'POST',
        url,
        body,
    );

    if (!r.ok || !r.data?.results) {
        toast.error('Chưa làm được, anh thử lại');

        return null;
    }

    return r.data.results;
};

// "Đánh dấu đã đăng": video Xưởng anh đã đăng tay ở chỗ khác; app thôi không đăng, file ở yên.
const markPosted = async (ids: number[]) => {
    if (
        !(await confirmDialog({
            title: `Đánh dấu ${ids.length} video là đã đăng?`,
            description: `Đánh dấu ${ids.length} video là đã đăng? App sẽ không đăng các video này nữa. File video vẫn ở yên trong thư mục Xưởng.`,
            confirmText: 'Đánh dấu đã đăng',
        }))
    ) {
        return;
    }

    const results = await bulkCall('/auto/kho/danh-dau-da-dang', { ids });

    if (results) {
        bulkToast(results, (n) => `Đã đánh dấu ${n} video đã đăng`);
        clearPicked();
        reloadVideos();
    }
};

const unmarkPosted = async (ids: number[]) => {
    const results = await bulkCall('/auto/kho/bo-danh-dau-da-dang', { ids });

    if (results) {
        bulkToast(
            results,
            (n) => `Đã bỏ đánh dấu ${n} video, về lại Chờ đăng`,
        );
        reloadVideos();
    }
};

// Xoá video: vào thùng rác (khôi phục được), hoặc tick "xoá hẳn luôn" để xoá file mp4 trong thư mục Xưởng ngay.
const removeVideos = async (ids: number[]) => {
    const n = ids.length;
    const trashDays = (
        await callJson<{ days?: number }>('GET', '/auto/thung-rac/so-ngay')
    ).data?.days;
    const { ok, ticked } = await confirmWithOption({
        title: `Xoá ${n} video?`,
        description: `Xoá ${n} video? Video được chuyển vào thùng rác của app (khôi phục được trong ${trashDays ?? 30} ngày). File trong thư mục Xưởng không bị đụng tới.`,
        confirmText: 'Xoá',
        destructive: true,
        option: {
            label: 'Xoá hẳn luôn, không vào thùng rác (xoá file mp4 ngay)',
            checked: {
                title: 'Xoá vĩnh viễn?',
                description: `Xoá vĩnh viễn ${n} video? File mp4 trong thư mục Xưởng bị xoá, video trả về Xưởng. Không khôi phục được.`,
                confirmText: 'Xoá vĩnh viễn',
            },
        },
    });

    if (!ok) {
        return;
    }

    const results = await bulkCall('/auto/kho/xoa-video', {
        ids,
        permanent: ticked,
    });

    if (results) {
        bulkToast(
            results,
            (c) =>
                ticked ? `Đã xoá vĩnh viễn ${c} video` : `Đã xoá ${c} video`,
            'Có video đang chờ xoá trên TikTok, xong sẽ vào thùng rác.',
        );
        clearPicked();
        reloadVideos();
    }
};

// Không đọc số cũ: tự làm mới mỗi 30 giây khi tab đang mở (chỉ tải lại dữ liệu, không đặt lại bộ lọc hay hộp thoại).
// Chỉ xin phần đổi nhanh: bảng số lượng và chuẩn kho chỉ khi khung "Nâng cao" đang mở, lý do chặn chỉ ở tab "Chờ đăng",
// danh sách ngày và số video cũ đổi chậm nên chỉ tải lại khi anh đổi tab / bộ lọc.
let timer: ReturnType<typeof setInterval> | undefined;

const pollProps = (): string[] => [
    'filters',
    'videos',
    'counts',
    'selectable_count',
    'products',
    'hub',
    'updated_at',
    'last_ingest_at',
    ...(props.filters.tab === 'cho' ? ['blockers'] : []),
    ...(advancedOpen.value ? ['matrix', 'kho'] : []),
];

// Mở "Nâng cao" thì lấy số liệu mới ngay (lúc đóng, lần tự làm mới không tải chúng).
watch(advancedOpen, (open) => {
    if (open) {
        router.reload({ only: ['matrix', 'kho'] });
    }
});

onMounted(() => {
    if (autoTab) {
        const label = tabs.find((t) => t.key === autoTab)?.label ?? '';
        go({ tab: autoTab });
        autoNote.value = `Không có video chờ đăng — đang xem ${label}.`;
    }

    autoPending.value = false;

    // Liên kết từ tin Telegram: /auto/kho?video=<id> mở thẳng khung xem video đó.
    const wanted = Number(
        new URLSearchParams(window.location.search).get('video'),
    );

    if (Number.isInteger(wanted) && wanted > 0) {
        openViewer([wanted], wanted);
    }

    timer = setInterval(() => {
        // Bỏ qua nếu đang chuyển bộ lọc / đang có lần làm mới khác / đang thử lại hàng loạt; luôn tải đúng bộ lọc hiện tại (không dựa vào URL cũ).
        if (
            document.visibilityState !== 'visible' ||
            visiting ||
            pollCancel ||
            retrying.value ||
            dragging()
        ) {
            return;
        }

        const f = props.filters;
        const query: Record<string, string | number> = { tab: f.tab };

        if (f.product) {
            query.product = f.product;
        }

        if (f.legacy) {
            query.legacy = 1;
        }

        if (f.sort && f.sort !== 'moi') {
            query.sort = f.sort;
        }

        if (f.q) {
            query.q = f.q;
        }

        if (f.day) {
            query.day = f.day;
        }

        if (f.ly_do) {
            query.ly_do = f.ly_do;
        }

        if (props.videos.current_page > 1) {
            query.page = props.videos.current_page;
        }

        router.get('/auto/kho', query, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
            only: pollProps(),
            onCancelToken: (t) => (pollCancel = t),
            onFinish: () => (pollCancel = null),
        });
    }, 30000);
});

onBeforeUnmount(() => clearInterval(timer));

const hubOk = computed(() => !props.hub.enabled || props.hub.state === 'ok');

const description = computed(
    () =>
        `Video từ Xưởng Video chờ đăng. Cập nhật ${fmtClock(props.updated_at)} · quét kho lần cuối ${fmtClock(props.last_ingest_at)}.`,
);
</script>

<template>
    <AutoShell
        title="Kho Xưởng Video"
        :description="description"
        testid="fork-kho-page"
    >
        <template #actions>
            <span
                id="hub"
                class="inline-flex h-8 scroll-mt-24 items-center gap-2 rounded-lg border bg-card px-3 text-xs font-medium text-muted-foreground shadow-xs"
                data-testid="fork-kho-hub-status"
            >
                <span
                    :class="
                        cn(
                            'size-2 rounded-full',
                            toneClasses[hubOk ? 'success' : 'danger'].dot,
                        )
                    "
                />
                <template v-if="hub.enabled">Hub {{ hub.label }}</template>
                <template v-else>{{ hub.label }}</template>
                <template v-if="hub.pending">
                    · {{ hub.pending }} báo cáo chờ gửi</template
                >
            </span>
            <Button
                v-if="hub.enabled"
                size="sm"
                variant="outline"
                :disabled="busy === 'ping'"
                @click="ping"
            >
                {{ busy === 'ping' ? 'Đang kiểm tra…' : 'Kiểm tra kết nối' }}
            </Button>
            <Button size="sm" :disabled="busy === 'scan'" @click="scan">
                <IconRefresh
                    class="size-4"
                    :class="{ 'animate-spin': busy === 'scan' }"
                />
                {{ busy === 'scan' ? 'Đang quét…' : 'Quét kho ngay' }}
            </Button>
        </template>

        <KhoSwitch active="hub" />

        <!-- Vấn đề đang chặn video -->
        <Callout
            v-if="filters.tab === 'cho' && blockers.length"
            tone="warn"
            data-testid="fork-kho-blockers"
        >
            <div class="mb-1.5 font-semibold">
                Có video đang chờ vì chưa đủ điều kiện đăng
            </div>
            <ul class="flex flex-col gap-1.5">
                <li
                    v-for="b in blockers"
                    :key="b.code + b.message"
                    class="flex flex-wrap items-center justify-between gap-2"
                >
                    <span>{{ b.message }}</span>
                    <span class="flex flex-wrap items-center gap-1.5">
                    <Button
                        v-if="b.code === 'product_off' && b.product_code"
                        size="sm"
                        variant="outline"
                        class="bg-background"
                        data-testid="fork-kho-blocker-enable"
                        @click="enableProduct(b.product_code)"
                    >
                        Bật lại sản phẩm
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        class="bg-background"
                        data-testid="fork-kho-blocker-filter"
                        @click="showBlocked(b)"
                    >
                        Xem {{ b.filter_count ?? b.count }} video
                    </Button>
                    <Button
                        v-if="b.href"
                        as-child
                        size="sm"
                        variant="outline"
                        class="bg-background"
                    >
                        <Link :href="b.href">{{ b.action }}</Link>
                    </Button>
                    <span v-else class="text-xs opacity-80">{{
                        b.action
                    }}</span>
                    </span>
                </li>
            </ul>
        </Callout>

        <!-- Thanh lọc dính trên cùng khi cuộn (chỉ từ màn hình lớn; màn nhỏ cuộn theo trang cho đỡ chiếm chỗ) -->
        <section
            :class="
                cn(
                    cardCls,
                    'z-20 flex flex-col gap-3 bg-card p-3 lg:sticky lg:top-2',
                )
            "
            data-testid="fork-kho-filters"
            data-no-band
        >
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <div class="max-w-full overflow-x-auto">
                    <Tabs
                        :model-value="filters.tab"
                        @update:model-value="go({ tab: String($event) })"
                    >
                        <TabsList data-testid="fork-kho-tabs">
                            <TabsTrigger
                                v-for="t in tabs"
                                :key="t.key"
                                :value="t.key"
                            >
                                {{ t.label }}
                                <span
                                    class="rounded-md bg-foreground/10 px-1.5 text-xs tabular-nums"
                                >
                                    {{ counts[t.key] ?? 0 }}
                                </span>
                            </TabsTrigger>
                        </TabsList>
                    </Tabs>
                </div>

                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <div class="relative">
                        <IconSearch
                            class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            v-model="search"
                            type="search"
                            placeholder="Tìm trong caption, tên file…"
                            class="h-9 w-56 pl-9"
                            aria-label="Tìm video theo caption hoặc tên file"
                            data-testid="fork-kho-search"
                        />
                    </div>
                    <NativeSelect
                        :model-value="filters.day ?? ''"
                        aria-label="Lọc theo ngày"
                        data-testid="fork-kho-day"
                        @update:model-value="go({ day: String($event) })"
                    >
                        <option value="">Tất cả ngày</option>
                        <option v-for="d in days" :key="d" :value="d">
                            {{ dayjs(d).format('DD/MM/YYYY') }}
                        </option>
                    </NativeSelect>
                    <NativeSelect
                        :model-value="sort"
                        aria-label="Sắp xếp"
                        data-testid="fork-kho-sort"
                        @update:model-value="go({ sort: String($event) })"
                    >
                        <option value="moi">Mới nhất</option>
                        <option value="sap-dang">Sắp đăng</option>
                    </NativeSelect>
                    <Button
                        :variant="grouped ? 'secondary' : 'outline'"
                        :aria-pressed="grouped"
                        aria-label="Nhóm theo ngày"
                        title="Gom video theo ngày"
                        @click="grouped = !grouped"
                    >
                        <IconLayoutList class="size-4" />
                        <span class="max-2xl:sr-only">Nhóm theo ngày</span>
                    </Button>
                    <Button
                        :variant="selectMode ? 'default' : 'outline'"
                        :aria-pressed="selectMode"
                        aria-label="Chọn nhiều video"
                        title="Bật để bấm vào video là chọn, hoặc kéo ngón tay / chuột qua nhiều video để chọn cả loạt"
                        data-testid="fork-kho-select-mode"
                        @click="toggleSelectMode"
                    >
                        <IconChecks class="size-4" />
                        <span class="max-2xl:sr-only">{{
                            selectMode ? 'Đang chọn…' : 'Chọn'
                        }}</span>
                    </Button>
                </div>
            </div>

            <div
                class="-mx-1 flex items-center gap-1.5 overflow-x-auto px-1 pb-0.5"
                data-testid="fork-kho-products"
            >
                <Button
                    v-if="filters.ly_do"
                    size="sm"
                    variant="secondary"
                    class="h-8 shrink-0 gap-1 rounded-lg"
                    data-testid="fork-kho-ly-do-chip"
                    :title="'Bỏ lọc: ' + (LY_DO_LABEL[filters.ly_do] ?? filters.ly_do)"
                    @click="go({ ly_do: '' })"
                >
                    Chờ vì: {{ LY_DO_LABEL[filters.ly_do] ?? filters.ly_do }}
                    <IconX class="size-3.5" />
                </Button>
                <Button
                    size="sm"
                    :variant="activeProduct === '' ? 'default' : 'outline'"
                    :aria-pressed="activeProduct === ''"
                    class="h-8 shrink-0 rounded-lg"
                    @click="go({ product: '' })"
                >
                    Mọi sản phẩm
                    <span class="tabular-nums opacity-70">{{
                        counts[filters.tab] ?? 0
                    }}</span>
                </Button>
                <Button
                    v-for="p in products.filter(
                        (x) => x.count > 0 || x.code === filters.product,
                    )"
                    :key="p.code"
                    size="sm"
                    :variant="activeProduct === p.code ? 'default' : 'outline'"
                    :aria-pressed="activeProduct === p.code"
                    class="h-8 shrink-0 rounded-lg"
                    @click="pickProduct(p.code)"
                >
                    <ProductThumb :src="p.image" class="size-5 rounded" />
                    {{ p.name }}
                    <span class="tabular-nums opacity-70">{{ p.count }}</span>
                </Button>
                <label
                    v-if="legacy_count > 0"
                    class="ml-auto flex shrink-0 cursor-pointer items-center gap-2 pl-3 text-xs text-muted-foreground"
                >
                    <input
                        type="checkbox"
                        :checked="filters.legacy"
                        @change="
                            go({
                                legacy: ($event.target as HTMLInputElement)
                                    .checked,
                            })
                        "
                    />
                    Hiện {{ legacy_count }} video cũ
                </label>
                <Button
                    v-if="filtered"
                    size="sm"
                    variant="ghost"
                    class="h-8 shrink-0 gap-1 rounded-lg text-muted-foreground"
                    data-testid="fork-kho-clear-filters"
                    @click="clearFilters"
                >
                    <IconX class="size-3.5" /> Xoá bộ lọc
                </Button>
            </div>

            <div
                class="flex w-full flex-wrap items-center gap-x-3 gap-y-1 text-sm"
            >
                <label class="flex cursor-pointer items-center gap-2">
                    <input
                        type="checkbox"
                        class="size-5 cursor-pointer accent-[var(--primary)]"
                        :checked="allSelected"
                        :disabled="!selectableCount || selectingAll"
                        data-testid="fork-kho-select-all"
                        @change="onSelectAllChange"
                    />
                    Chọn tất cả {{ selectableCount }} video (mọi trang)
                </label>
                <button
                    v-if="pagePlain.length"
                    type="button"
                    class="text-primary underline-offset-2 hover:underline"
                    data-testid="fork-kho-select-page"
                    @click="selectPage"
                >
                    Chọn {{ pagePlain.length }} video trong trang này
                </button>
                <span
                    v-if="capped"
                    class="text-xs text-warning"
                    data-testid="fork-kho-select-cap"
                    >Chỉ chọn tối đa {{ SELECT_MAX }} video một lần</span
                >
            </div>
            <p
                v-if="selectMode"
                class="w-full text-xs text-muted-foreground"
                data-testid="fork-kho-hint"
            >
                Mẹo: giữ Shift để chọn một dãy, kéo chuột để quét chọn, Ctrl+A
                chọn tất cả, Esc bỏ chọn.
            </p>
        </section>

        <!-- Khung chọn khi kéo -->
        <div
            v-if="band"
            class="pointer-events-none fixed z-50 rounded-sm border border-primary bg-primary/15"
            :style="{
                left: band.left + 'px',
                top: band.top + 'px',
                width: band.width + 'px',
                height: band.height + 'px',
            }"
            data-testid="fork-kho-band"
        />

        <!-- Lưới video -->
        <section
            ref="gridTop"
            aria-live="polite"
            class="scroll-mt-4 lg:scroll-mt-40"
        >
            <p
                v-if="autoNote && !loading"
                class="mb-3 flex items-center gap-2 rounded-lg border bg-muted/40 px-3 py-1.5 text-sm text-muted-foreground"
                data-testid="fork-kho-auto-note"
            >
                <IconVideoOff class="size-4 shrink-0" />
                {{ autoNote }}
            </p>
            <div
                v-if="loading || autoPending"
                class="grid grid-cols-2 gap-4 sm:grid-cols-[repeat(auto-fill,minmax(232px,1fr))]"
                data-testid="fork-kho-skeleton"
            >
                <div v-for="i in 10" :key="i" class="flex flex-col gap-2">
                    <Skeleton class="aspect-[9/16] w-full rounded-xl" />
                    <Skeleton class="h-4 w-2/3" />
                    <Skeleton class="h-3 w-full" />
                </div>
            </div>

            <div
                v-else-if="videos.data.length"
                class="flex flex-col gap-6"
                data-testid="fork-kho-videos"
            >
                <KhoPager
                    :page="videos.current_page"
                    :last="videos.last_page"
                    :total="videos.total"
                    @go="(n: number) => go({ page: n })"
                />
                <div
                    ref="grid"
                    class="flex flex-col gap-6 select-none [-webkit-touch-callout:none]"
                    data-testid="fork-kho-grid"
                    @dragstart="onDragStart"
                    @contextmenu="onContextMenu"
                >
                    <div
                        v-for="g in groups"
                        :key="g.key"
                        class="flex flex-col gap-3"
                    >
                        <h3
                            v-if="grouped"
                            class="flex items-baseline gap-2 text-sm font-semibold"
                        >
                            {{ g.label }}
                            <span
                                class="text-xs font-normal text-muted-foreground"
                                >{{ g.items.length }} video</span
                            >
                        </h3>
                        <div
                            class="grid grid-cols-2 gap-4 sm:grid-cols-[repeat(auto-fill,minmax(232px,1fr))]"
                        >
                            <VideoCard
                                v-for="v in g.items"
                                :key="v.id"
                                :video="v"
                                pickable
                                :select-mode="selectMode"
                                :selected="v.id in picked"
                                :holding="holdingId === v.id"
                                @open="onCardOpen(v)"
                                @toggle="
                                    (shift: boolean) => onCardToggle(v, shift)
                                "
                                @mark-posted="markPosted([v.id])"
                                @unmark-posted="unmarkPosted([v.id])"
                                @remove="removeVideos([v.id])"
                            />
                        </div>
                    </div>
                </div>
            </div>

            <EmptyState
                v-else
                class="gap-2 py-6"
                :icon="IconVideoOff"
                :title="
                    filtered
                        ? 'Không có video nào khớp bộ lọc'
                        : filters.tab === 'cho'
                          ? 'Chưa có video nào đang chờ đăng'
                          : 'Không có video nào trong mục này'
                "
                :description="
                    filtered
                        ? 'Thử bỏ bộ lọc sản phẩm, từ khoá tìm kiếm hoặc video cũ.'
                        : filters.tab === 'cho'
                          ? 'Hãy sản xuất video trong Xưởng Video rồi quét kho để lấy video mới về.'
                          : 'Chuyển sang mục khác hoặc xem tất cả video.'
                "
                data-testid="fork-kho-empty"
            >
                <Button
                    v-if="filtered"
                    size="sm"
                    variant="outline"
                    @click="clearFilters"
                >
                    <IconX class="size-4" /> Xoá bộ lọc
                </Button>
                <Button
                    v-else-if="filters.tab === 'cho'"
                    size="sm"
                    :disabled="busy === 'scan'"
                    @click="scan"
                >
                    <IconRefresh class="size-4" /> Quét kho ngay
                </Button>
                <Button
                    v-else
                    size="sm"
                    variant="outline"
                    @click="go({ tab: 'all' })"
                >
                    Xem tất cả video
                </Button>
            </EmptyState>

            <KhoPager
                v-if="videos.last_page > 1"
                class="mt-6"
                :page="videos.current_page"
                :last="videos.last_page"
                :total="videos.total"
                @go="(n: number) => go({ page: n })"
            />
        </section>

        <!-- Thanh thao tác dính ở đáy: số video đã chọn + việc làm tiếp -->
        <div
            v-if="barVisible"
            class="sticky bottom-3 z-30 flex flex-wrap items-center gap-2 rounded-xl border bg-card/95 p-3 shadow-xl backdrop-blur"
            data-testid="fork-kho-bar"
            data-no-band
        >
            <div class="min-w-fit flex-1 text-sm whitespace-nowrap">
                <b
                    v-if="pickedIds.length"
                    class="tabular-nums"
                    data-testid="fork-kho-picked-count"
                    >Đã chọn {{ pickedIds.length }} video</b
                >
                <span v-else class="text-muted-foreground"
                    >Chạm hoặc kéo qua các video để chọn.</span
                >
            </div>
            <Button
                v-if="pickedIds.length"
                variant="ghost"
                size="sm"
                @click="clearPicked"
            >
                <IconX class="size-4" /> Bỏ chọn
            </Button>
            <Button
                v-if="selectMode && !pickedIds.length"
                variant="outline"
                size="sm"
                @click="selectMode = false"
                >Xong</Button
            >
            <template v-if="pickedIds.length">
                <Button
                    variant="outline"
                    size="sm"
                    data-testid="fork-kho-pick-mark"
                    @click="markPosted(pickedIds)"
                >
                    <IconCircleCheck class="size-4" /> Đánh dấu đã đăng
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    class="text-destructive-text"
                    data-testid="fork-kho-pick-delete"
                    @click="removeVideos(pickedIds)"
                >
                    <IconTrash class="size-4" /> Xoá video
                </Button>
            </template>
            <Button
                v-if="moveIds.length"
                variant="outline"
                size="sm"
                :disabled="moveIds.length > MOVE_MAX"
                :title="
                    moveIds.length > MOVE_MAX
                        ? `Chuyển tối đa ${MOVE_MAX} video một lần`
                        : undefined
                "
                data-testid="fork-kho-move-many"
                @click="moveOpen = true"
            >
                <IconFolderShare class="size-4" />
                Chuyển sang Kho riêng ({{ moveIds.length }})
            </Button>
            <Button
                v-if="retryIds.length"
                size="sm"
                :disabled="retrying"
                data-testid="fork-kho-retry-many"
                @click="retryPicked"
            >
                <IconRefresh
                    class="size-4"
                    :class="{ 'animate-spin': retrying }"
                />
                Thử lại ({{ retryIds.length }})
            </Button>
        </div>

        <MoveToRiengDialog v-model:open="moveOpen" :ids="moveIds" @done="moved" />

        <!-- Nâng cao -->
        <Collapsible v-model:open="advancedOpen">
            <CollapsibleTrigger as-child>
                <Button
                    variant="ghost"
                    size="sm"
                    class="gap-1.5"
                    data-testid="fork-kho-advanced-toggle"
                >
                    <IconChevronDown
                        class="size-4 transition"
                        :class="{ 'rotate-180': advancedOpen }"
                    />
                    Nâng cao
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent class="mt-3 flex flex-col gap-8">
                <!-- Lưu giữ -->
                <section
                    v-if="hub.enabled"
                    :class="cn(cardCls, 'p-5 sm:p-6')"
                    data-testid="fork-kho-hub-cleanup"
                >
                    <SectionHeading
                        :icon="IconArchive"
                        tone="neutral"
                        title="Lưu giữ video đã đăng"
                        description="Hub tự dọn file sau 30 ngày."
                    />
                </section>
                <section
                    v-else
                    :class="cn(cardCls, 'flex flex-col gap-4 p-5 sm:p-6')"
                >
                    <SectionHeading
                        :icon="IconArchive"
                        tone="neutral"
                        title="Lưu giữ video đã đăng"
                    />
                    <div class="flex flex-wrap items-center gap-3">
                        <NativeSelect
                            :model-value="retention.value"
                            class="max-w-sm"
                            data-testid="fork-kho-retention"
                            :disabled="busy === 'retention'"
                            @update:model-value="saveRetention(String($event))"
                        >
                            <option
                                v-for="o in retention.options"
                                :key="o.value"
                                :value="o.value"
                            >
                                {{ o.label }}
                            </option>
                        </NativeSelect>
                        <span class="text-xs text-muted-foreground">
                            File kết quả luôn được giữ. Mỗi ngày app xoá video
                            và json quá hạn.
                        </span>
                    </div>
                </section>

                <!-- Số lượng -->
                <section :class="cn(cardCls, 'flex flex-col gap-4 p-5 sm:p-6')">
                    <SectionHeading
                        :icon="IconTable"
                        tone="neutral"
                        title="Số lượng theo sản phẩm và quy cách"
                    />
                    <div :class="tableWrapCls">
                        <table
                            class="w-full border-separate border-spacing-0 text-sm"
                            data-testid="fork-kho-matrix"
                        >
                            <thead>
                                <tr>
                                    <th :class="thCls">Sản phẩm</th>
                                    <th :class="thCls">Quy cách</th>
                                    <th :class="cn(thCls, 'text-right')">
                                        Mới
                                    </th>
                                    <th :class="cn(thCls, 'text-right')">
                                        Đã hẹn giờ
                                    </th>
                                    <th :class="cn(thCls, 'text-right')">
                                        Đã đăng
                                    </th>
                                    <th :class="cn(thCls, 'text-right')">
                                        Lỗi
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="tabular-nums [&>tr:hover>td]:bg-accent/60 [&>tr:last-child>td]:border-b-0"
                            >
                                <tr
                                    v-for="r in matrix"
                                    :key="`${r.code}|${r.quy_cach}`"
                                >
                                    <td :class="cn(tdCls, 'font-medium')">
                                        <span class="flex items-center gap-3">
                                            <ProductThumb :src="r.image" />
                                            {{ r.name }}
                                        </span>
                                    </td>
                                    <td :class="tdCls">
                                        {{ r.quy_cach_name ?? '—' }}
                                    </td>
                                    <td :class="cn(tdCls, 'text-right')">
                                        {{ r.new }}
                                    </td>
                                    <td :class="cn(tdCls, 'text-right')">
                                        {{ r.scheduled }}
                                    </td>
                                    <td :class="cn(tdCls, 'text-right')">
                                        {{ r.posted }}
                                    </td>
                                    <td :class="cn(tdCls, 'text-right')">
                                        {{ r.failed }}
                                    </td>
                                </tr>
                                <tr v-if="!matrix.length">
                                    <td
                                        colspan="6"
                                        class="p-6 text-center text-muted-foreground"
                                    >
                                        Chưa có video nào trong kho
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Chuẩn kho (chỉ khi dùng thư mục hub): chữ kỹ thuật nên gập sẵn -->
                <section
                    v-if="!hub.enabled"
                    :class="cn(cardCls, 'p-5 sm:p-6')"
                    data-testid="fork-kho-standard"
                >
                    <Collapsible v-model:open="techOpen">
                        <CollapsibleTrigger as-child>
                            <Button
                                variant="ghost"
                                size="sm"
                                class="-ml-2 gap-1.5"
                                data-testid="fork-kho-standard-toggle"
                            >
                                <IconChevronDown
                                    class="size-4 transition"
                                    :class="{ 'rotate-180': techOpen }"
                                />
                                <IconFolder class="size-4" />
                                Dành cho kỹ thuật viên
                            </Button>
                        </CollapsibleTrigger>
                        <CollapsibleContent class="mt-3">
                            <div
                                class="rounded-xl border bg-muted/50 p-4 text-sm leading-relaxed"
                            >
                                <p>
                                    Hub bỏ video sẵn sàng đăng vào
                                    <code class="rounded bg-muted px-1">{{
                                        kho.path
                                    }}</code>
                                    (thẳng trong thư mục, hoặc trong thư mục con
                                    theo mã sản phẩm). Mỗi
                                    <code class="rounded bg-muted px-1"
                                        >X.mp4</code
                                    >
                                    phải có
                                    <code class="rounded bg-muted px-1"
                                        >X.json</code
                                    >
                                    cùng tên ghi <em>ma</em>, <em>quy_cach</em>,
                                    <em>goc</em>, <em>giong</em>,
                                    <em>loi_thoai</em>, <em>ngay_lam</em>,
                                    <em>phien_ban</em>. App chỉ nhặt khi có đủ
                                    cả hai file, json đúng và mp4 đã ghi xong
                                    (kích thước không đổi).
                                </p>
                                <p class="mt-2">
                                    Video lỗi được chuyển vào
                                    <code class="rounded bg-muted px-1">{{
                                        kho.error_path
                                    }}</code>
                                    kèm file <em>.loi.txt</em> ghi lý do. Video
                                    đã đăng chuyển sang
                                    <code class="rounded bg-muted px-1">{{
                                        kho.done_path
                                    }}</code>
                                    cùng file kết quả (<em>.ket-qua.json</em>).
                                </p>
                                <p class="mt-2 text-muted-foreground">
                                    Thư mục kho:
                                    {{ kho.exists ? 'có' : 'chưa có' }} · đang
                                    chờ nhặt: {{ kho.waiting }} · trong _loi:
                                    {{ kho.error }}
                                    <template v-if="kho.legacy_ra">
                                        · vẫn nhặt kiểu cũ
                                        ra/&lt;ngày&gt;</template
                                    >
                                </p>
                            </div>
                        </CollapsibleContent>
                    </Collapsible>
                </section>
            </CollapsibleContent>
        </Collapsible>
    </AutoShell>
</template>
