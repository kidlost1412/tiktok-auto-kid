import { toast } from 'vue-sonner';

import type { Tone } from '@/components/fork/shared/status';
import dayjs from '@/dayjs';

export interface Readiness {
    code: string;
    severity: 'ok' | 'warn' | 'error' | 'muted';
    reason: string;
    next_slot: string | null;
}

export interface KhoVideo {
    id: number;
    /** Đường dẫn file trên máy (cho nút "Mở thư mục"). */
    path?: string | null;
    file_name: string;
    product: string | null;
    product_code: string | null;
    quy_cach: string | null;
    goc: string | null;
    ngay_lam: string | null;
    status: string;
    legacy: boolean;
    /** Nguồn: rieng = Kho riêng, còn lại = video AI (Xưởng Video). */
    source?: string | null;
    /** Video AI đã "Bỏ xếp lịch" để sửa: bộ xếp lịch tự động tạm không lấy. */
    held?: boolean;
    caption: string | null;
    /** Caption do chủ app tự nhập (hub không ghi đè). */
    caption_owner?: boolean;
    hashtags: string[];
    cart_name: string | null;
    channel: string | null;
    scheduled_for: string | null;
    posted_at: string | null;
    reason: string | null;
    /** Kho Xưởng: chọn được (bấm / kéo / "Chọn tất cả"). */
    selectable?: boolean;
    /** Anh đã "Đánh dấu đã đăng" (đăng tay ở chỗ khác). */
    marked_posted?: boolean;
    /** Bài lỗi chắc chắn chưa lên TikTok: hiện nút "Thử lại". */
    can_retry?: boolean;
    /** Bài không đăng được: lý do tiếng Việt + việc làm được (khung đỏ trong khung xem). */
    failure?: import('@/components/fork/auto/types').PostFailure | null;
    readiness: Readiness | null;
    has_cover: boolean;
    duration: number | null;
    tiktok_link: string | null;
    can_preview: boolean;
    /** Bài đã hẹn sẵn trên TikTok : chưa tới giờ đăng. */
    on_tiktok_schedule?: boolean;
    /** Video đã xếp đang ở đâu: tiktok | uploading | direct | in_app (ScheduleState.php). */
    schedule_state?: ScheduleWhere | null;
    product_image?: string | null;
    channel_avatar?: string | null;
    /** Tên file bản nhạc đã ghép vào bài đăng (null = không ghép nhạc). */
    music?: string | null;
    stats?: {
        views: number | null;
        likes: number | null;
        comments: number | null;
        shares: number | null;
        views_24h: number | null;
        saves?: number | null;
        views_72h?: number | null;
        avg_watch_s?: number | null;
        finish_rate?: number | null;
        new_followers?: number | null;
        traffic?: { key: string; value: number }[];
        collected_at?: string | null;
    } | null;
    /** Video của Kho riêng (không áp kiểm tra sản phẩm hub). */
    rieng?: boolean;
    rieng_selectable?: boolean;
    duplicate?: import('@/components/fork/kho/rieng').Duplicate | null;
    rieng_product?: import('@/components/fork/kho/rieng').RiengProduct | null;
    folder?: string | null;
    comments?: {
        total: number;
        buy: number;
        rows: {
            id: number;
            text: string;
            author: string | null;
            likes: number;
            at: string | null;
            buy: boolean;
        }[];
    };
}

/** Mức độ của lý do sẵn sàng → tông màu chung của khu Tự động đăng. */
export const severityTone: Record<string, Tone> = {
    ok: 'success',
    warn: 'warn',
    error: 'danger',
    muted: 'neutral',
};

export const fmtTime = (iso: string | null): string =>
    iso ? dayjs(iso).format('HH:mm DD/MM') : '—';

export const fmtDuration = (s: number | null): string => {
    if (!s) {
        return '';
    }

    const total = Math.round(s);

    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
};

/** Dung lượng đọc được: "850 MB", "1,2 GB". */
export const fmtBytes = (b: number): string =>
    b >= 1024 ** 3
        ? `${(b / 1024 ** 3).toLocaleString('vi-VN', { maximumFractionDigits: 1 })} GB`
        : `${Math.max(1, Math.round(b / 1024 ** 2)).toLocaleString('vi-VN')} MB`;

export const coverUrl = (id: number): string => `/auto/kho/video/${id}/cover`;
export const videoUrl = (id: number): string => `/auto/kho/video/${id}`;

export type ScheduleWhere = 'tiktok' | 'uploading' | 'direct' | 'in_app';

/** Nhãn ngắn cho video đã xếp: đã lên TikTok chưa (sửa / xoá thoải mái khi chưa lên). */
export const whereLabel: Record<ScheduleWhere, string> = {
    tiktok: 'Đã hẹn trên TikTok',
    uploading: 'Đang gửi lên TikTok',
    direct: 'Đăng thẳng (chưa lên TikTok)',
    in_app: 'Chưa lên TikTok',
};

/** Dòng tóm tắt hiện dưới thẻ video. */
export const cardLine = (
    v: KhoVideo,
): { text: string; tone: Tone; channel?: string | null } => {
    if (v.status === 'scheduled' || v.status === 'reserved') {
        const where = v.schedule_state
            ? `${whereLabel[v.schedule_state]} · `
            : '';

        return {
            text: v.scheduled_for
                ? `${where}Đăng ${fmtTime(v.scheduled_for)}`
                : 'Đang giữ chỗ',
            tone: v.schedule_state === 'tiktok' ? 'success' : 'info',
            channel: v.scheduled_for ? v.channel : null,
        };
    }

    if (v.status === 'posted') {
        return {
            text: `Đã đăng ${fmtTime(v.posted_at)}`,
            tone: 'success',
            channel: v.channel,
        };
    }

    if (v.status === 'failed' || v.status === 'skipped') {
        return {
            text: v.reason ?? 'Không rõ lý do',
            tone: v.status === 'failed' ? 'danger' : 'warn',
        };
    }

    if (v.readiness) {
        return {
            text: v.readiness.reason,
            tone: severityTone[v.readiness.severity] ?? 'neutral',
        };
    }

    return { text: v.reason ?? 'Chờ xếp lịch', tone: 'neutral' };
};

/** Ngày dùng để gom nhóm: ngày đăng, ngày hẹn hoặc ngày làm video. */
export const dayKey = (v: KhoVideo): string => {
    const iso =
        v.status === 'posted'
            ? v.posted_at
            : v.status === 'scheduled' || v.status === 'reserved'
              ? v.scheduled_for
              : null;

    return iso ? dayjs(iso).format('YYYY-MM-DD') : (v.ngay_lam ?? '');
};

/** Gom video theo ngày: mỗi ngày đúng một nhóm (kể cả khi danh sách không xếp theo ngày), nhóm theo thứ tự gặp đầu tiên. */
export const groupByDay = (
    videos: KhoVideo[],
): { key: string; label: string; items: KhoVideo[] }[] => {
    const map = new Map<
        string,
        { key: string; label: string; items: KhoVideo[] }
    >();

    for (const v of videos) {
        const key = dayKey(v);
        const group = map.get(key);

        if (group) {
            group.items.push(v);
        } else {
            map.set(key, { key, label: dayLabel(key), items: [v] });
        }
    }

    return [...map.values()];
};

export const dayLabel = (key: string): string => {
    if (!key) {
        return 'Chưa rõ ngày';
    }

    const d = dayjs(key);
    const diff = d.startOf('day').diff(dayjs().startOf('day'), 'day');
    const text = d.format('DD/MM/YYYY');

    if (diff === 0) {
        return `Hôm nay · ${text}`;
    }

    if (diff === 1) {
        return `Ngày mai · ${text}`;
    }

    if (diff === -1) {
        return `Hôm qua · ${text}`;
    }

    return text;
};

/** Ngày dạng DD/MM/YYYY (như dòng nhóm ngày); rỗng thì trả null. */
export const fmtDate = (d: string | null): string | null =>
    d ? dayjs(d).format('DD/MM/YYYY') : null;

export const captionText = (v: KhoVideo): string =>
    [v.caption, v.hashtags.join(' ')].filter(Boolean).join('\n\n');

/** Chép caption + hashtag vào bộ nhớ tạm và báo bằng thông báo (toast). */
export const copyCaption = async (v: KhoVideo): Promise<boolean> => {
    const text = captionText(v);

    if (!text) {
        toast.error('Video này chưa có caption để chép.');

        return false;
    }

    try {
        await navigator.clipboard.writeText(text);
        toast.success('Đã chép caption và hashtag.');

        return true;
    } catch {
        toast.error('Không chép được, hãy chép thủ công.');

        return false;
    }
};
