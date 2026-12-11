// Kiểu dữ liệu + hàm gọi máy chủ dùng chung của trang Kho riêng.

import { toast } from 'vue-sonner';

import type { BatchAccount } from '@/components/fork/kho/BatchDialog.vue';
import type { ScheduleWhere } from '@/components/fork/kho/kho';

/** Video trùng nội dung với một video đã có: `text` là câu hiển thị sẵn (do máy chủ ghép). */
export interface Folder {
    id: number;
    name: string;
    path: string;
    exists: boolean;
    count: number;
    music?: FolderMusic;
    /** Kênh TikTok thư mục này đăng lên (một thư mục gốc = một kênh); null = chưa chọn. */
    account_id?: string | null;
    /** Kiểu đăng từng ngày: {"YYYY-MM-DD": "mix" | mã sản phẩm}; thiếu ngày = trộn. */
    day_plan?: Record<string, string>;
}

export interface TiktokAccount {
    id: string;
    name: string;
    avatar_url?: string | null;
}

export interface PlanInfo {
    /** Sản phẩm bật có video đang chờ trong thư mục. */
    products: { code: string; name: string; waiting: number }[];
    /** Số bài mỗi ngày của kênh thư mục; null = chưa chọn kênh. */
    per_day: number | null;
}

/** Kho nhạc (chung, hoặc riêng của một thư mục con): replace = tắt hẳn tiếng video; mix = trộn, nhạc nhỏ đi gain_db. */
export interface FolderMusic {
    enabled?: boolean;
    dir: string | null;
    mode: 'replace' | 'mix';
    gain_db: number;
}

/** Kết quả của GET /auto/kho/rieng/chon-tat-ca. */
export interface SelectAllResult {
    ok: boolean;
    total: number;
    max: number;
    capped: boolean;
    items: Selectable[];
}

export interface Selectable {
    id: number;
    file_name: string;
    duration?: number | null;
    duplicate: string | null;
}

/** Bộ lọc đang xem của Kho riêng (dùng cho bàn Thủ kho). */
export interface RiengLoc {
    folder: number;
    status: string;
    day: string;
    page?: number;
    q?: string;
    sort?: string;
}

/** Props của trang Kho riêng (và của KhoRiengBody dùng chung với bàn Thủ kho). */
export type RiengPageProps = {
    folders: Folder[];
    tiktok_accounts?: TiktokAccount[];
    plan_info?: PlanInfo | null;
    filters: {
        folder: number;
        /** Thư mục con đang lọc: '' = tất cả, ':' = ngay thư mục gốc. */
        sub?: string;
        status: string;
        day: string;
        q?: string;
        sort?: string;
    };
    counts: Record<string, number>;
    /** Thư mục con của thư mục đang xem ('' = ngay thư mục gốc). */
    subfolders?: { dir: string; count: number; music?: FolderMusic | null }[];
    days: string[];
    videos: {
        data: RiengVideo[];
        current_page: number;
        last_page: number;
        total: number;
    };
    /** Số video chọn được (chưa đăng) theo bộ lọc hiện tại, mọi trang. Danh sách chi tiết lấy khi anh bấm "Chọn tất cả". */
    selectable_count?: number;
    queue: QueueItem[];
    scan_sig: string;
    accounts: BatchAccount[];
    hashtag_suggestions?: { tag: string; uses: number }[];
    limits: {
        min_lead_minutes: number;
        gap_minutes: number;
        caption_max: number;
    };
    last_scan_at: string | null;
};

export interface Duplicate {
    id: number;
    where: 'hub' | 'rieng' | 'gone' | 'print';
    state: string;
    text: string;
    link: string | null;
    /** Video gốc đã nằm trên TikTok (hẹn giờ hoặc đã đăng): thẻ hiện "Đã đăng trên @kênh · giờ" và không tự đăng lại. */
    sent?: boolean;
    channel?: string | null;
    at?: string | null;
}

export interface RiengProduct {
    code: string;
    name: string;
    image: string | null;
}

export interface RiengVideo {
    id: number;
    path?: string | null;
    /** Video đã xếp đang ở đâu: tiktok | uploading | direct | in_app (ScheduleState.php). */
    schedule_state?: ScheduleWhere | null;
    file_name: string;
    folder: string;
    rel_path: string | null;
    file_date: string | null;
    file_time: string | null;
    duration: number | null;
    status: string;
    gone: boolean;
    /** "thư mục / đường dẫn cũ" khi app vừa thấy anh dời file sang chỗ khác (3 ngày). */
    moved_from?: string | null;
    channel: string | null;
    scheduled_for: string | null;
    posted_at: string | null;
    tiktok_link: string | null;
    reason: string | null;
    can_retry: boolean;
    selectable: boolean;
    can_preview: boolean;
    /** Dung lượng file (byte), nếu biết. */
    size?: number | null;
    /** Anh tự đánh dấu "đã đăng" (không có kênh, không có link). */
    marked_posted?: boolean;
    duplicate: Duplicate | null;
    /** Trùng video đã lên TikTok, chờ anh bấm "Vẫn đăng" (huy hiệu "Trùng · chờ anh"). */
    dup_held?: boolean;
    /** Anh đã bấm "Vẫn đăng" cho video trùng này. */
    dup_ok?: boolean;
    product: RiengProduct | null;
    /** Tên file bản nhạc đã ghép vào bài đăng (null = không ghép nhạc). */
    music?: string | null;
    /** Video sẽ được ghép nhạc khi đăng (anh chọn riêng, hoặc nằm trong thư mục "ghép nhạc"). */
    wants_music?: boolean;
    /** Anh đã chọn riêng cho video này: true/false; null = theo thư mục. */
    music_own?: boolean | null;
    /** Chỉ số lần đọc gần nhất (video đã đăng). */
    stats?: {
        views: number | null;
        likes: number | null;
        comments: number | null;
        shares: number | null;
        saves: number | null;
        collected_at: string | null;
    } | null;
    /** Kho riêng tự đăng theo khung (AI xem video, sản phẩm, caption, kênh). */
    auto?: RiengAuto | null;
}

export interface RiengAuto {
    ai_state: 'ok' | 'unsure' | 'error' | 'gave_up' | null;
    ai_product: string | null;
    ai_sure: 'cao' | 'vua' | 'thap' | null;
    ai_reason: string | null;
    ai_summary: string | null;
    ai_caption: string | null;
    ai_hashtags: string[];
    ai_error: string | null;
    ai_tries: number;
    ai_next_try_at: string | null;
    /** Hashtag chủ app tự sửa (null = dùng hashtag AI). */
    kid_hashtags: string[] | null;
    /** AI đang xem: bậc mấy / tổng, việc gì. */
    ai_progress: {
        buoc: number;
        tong: number;
        viec: string;
        tu: string;
        luc: string;
    } | null;
    /** Các bậc AI đã thử lần gần nhất. */
    ai_steps: { buoc: string; ket_qua: string }[];
    /** Lời nói app nghe được trong video. */
    ai_heard: string | null;
    ai_at: string | null;
    approved: boolean;
    product_by: 'kid' | 'ai' | null;
    product_code: string | null;
    quy_cach: string | null;
    kid_caption: string | null;
    final_caption: string | null;
    channels: string[];
    effective_channels: string[];
    dup_ok: boolean;
    /** Lý do chưa tự đăng chỉ là video trùng (khung "Trùng video" đã nói rồi, ô tự đăng không lặp lại). */
    dup_hold?: boolean;
    auto_error: string | null;
    ready: boolean;
    blocker: string | null;
}

export interface AutoSettings {
    enabled: boolean;
    caption_mode: 'ai' | 'kid';
    empty_caption_ok: boolean;
    approve_first: boolean;
    duplicates: 'ask' | 'allow';
    model: string;
    effort: string;
    fast: boolean;
}

/** Một model ChatGPT trong Codex CLI. */
export interface AutoModel {
    name: string;
    note: string;
    efforts: string[];
    /** Có chế độ Fast (chỉ biết khi lấy từ tài khoản; gói free không có). */
    fast?: boolean;
}

/** Trạng thái cài ChatGPT CLI (Codex) của app. */
export interface CliStatus {
    installed: boolean;
    installing: boolean;
    node: boolean;
    error: string | null;
}

export interface ChatGptAccount {
    id: string;
    email: string | null;
    plan: string | null;
    ready: boolean;
    logging_in: boolean;
    cooldown_until: string | null;
    last_error: string | null;
    last_used_at: string | null;
    uses: number;
}

export interface AutoPayload {
    settings: AutoSettings;
    models: Record<string, AutoModel>;
    /** true: danh sách model lấy từ tài khoản ChatGPT thật của anh. */
    models_from_accounts: boolean;
    /** Model app thật sự dùng khi model đã chọn không có ở tài khoản nào. */
    model_effective: string | null;
    ai_paused: boolean;
    efforts: Record<string, string>;
    codex_installed: boolean;
    cli: CliStatus;
    /** Bộ nghe lời nói (Whisper trên máy). */
    speech: {
        python: boolean;
        installed: boolean;
        installing: boolean;
        error: string | null;
    };
    chatgpt: ChatGptAccount[];
    channels: {
        id: string;
        name: string;
        avatar_url: string | null;
        auto_enabled: boolean;
    }[];
    folders: { id: number; name: string }[];
    products: {
        code: string;
        name: string;
        quy_cach: { ma: string; ten: string }[];
    }[];
    counts: Record<string, number>;
}

/** Một mục trong "Giỏ chờ đăng". */
export interface QueueItem {
    id: number;
    file_name: string;
    duration: number | null;
    duplicate: string | null;
}

/** Video đưa vào hộp thoại đăng: kèm cờ trùng để hộp thoại cảnh báo. */
export interface BatchItem {
    id: number;
    file_name: string;
    /** Thời lượng (giây) để hiện trên hình nhỏ; không có cũng được. */
    duration?: number | null;
    duplicate?: string | null;
}

export const xsrf = (): string =>
    decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');

/**
 * Gọi JSON tới máy chủ với method bất kỳ; trả { ok, data } (data là JSON trả về kể cả khi máy chủ báo lỗi 422).
 */
/** Dòng trạng thái "AI xem video" (GET /auto/kho/rieng/tu-dong/ai-trang-thai). */
export interface AiStatus {
    tone: 'info' | 'warn' | 'success';
    title: string;
    detail: string | null;
    fix?: 'settings';
    can_run: boolean;
    paused: boolean;
    running: {
        id: number;
        file_name: string;
        buoc: number;
        tong: number;
        viec: string;
    } | null;
    queued: number;
    waiting: number;
    next_try_at: string | null;
    last_error: string | null;
    gave_up: number;
    unsure: number;
    last_run: {
        luc: string;
        dang?: boolean;
        note?: string;
        video?: number;
    } | null;
}

export async function callJson<T = Record<string, unknown>>(
    method: 'GET' | 'POST' | 'PATCH' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<{ ok: boolean; data: T | null }> {
    try {
        const r = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            credentials: 'same-origin',
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const data = (await r.json().catch(() => null)) as T | null;

        return { ok: r.ok, data };
    } catch {
        return { ok: false, data: null };
    }
}

/** POST JSON tới máy chủ; trả null nếu lỗi mạng hoặc máy chủ báo lỗi. */
export async function postJson<T = Record<string, unknown>>(
    url: string,
    body: unknown = {},
): Promise<T | null> {
    try {
        const r = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });

        return r.ok ? ((await r.json()) as T) : null;
    } catch {
        return null;
    }
}

export type BulkResult = { id: number; ok: boolean; state: string; message: string };

// Tóm tắt kết quả từng video: "Đã ... N video" + lý do các video bị bỏ qua.
export const bulkToast = (
    results: BulkResult[],
    doneText: (n: number) => string,
    pendingText = '',
) => {
    const done = results.filter((r) => r.ok && r.state === 'done').length;
    const pending = results.filter((r) => r.ok && r.state !== 'done');
    const skipped = results.filter((r) => !r.ok);
    const reasons = [...new Set(skipped.map((r) => r.message))].join('; ');
    const lines = [
        done ? doneText(done) : '',
        pending.length && pendingText ? pendingText : '',
        skipped.length ? `Bỏ qua ${skipped.length} video: ${reasons}` : '',
    ].filter(Boolean);

    if (!done && !pending.length) {
        toast.error(lines.join('. ') || 'Chưa làm được, anh thử lại');
    } else if (skipped.length) {
        toast.warning(lines.join('. '));
    } else {
        toast.success(lines.join('. '));
    }
};
