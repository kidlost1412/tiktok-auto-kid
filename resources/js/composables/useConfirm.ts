// Hộp xác nhận dùng chung, thay cho window.confirm. Gọi `confirm({...})` trả về Promise<boolean>;
// <ConfirmHost /> (gắn một lần trong AppLayout) vẽ hộp thoại.
import { reactive } from 'vue';

export type ConfirmOptions = {
    title: string;
    description?: string;
    confirmText?: string;
    cancelText?: string;
    destructive?: boolean;
    /** Ô tick kèm theo (mặc định bỏ tick); tick thì hộp đổi sang nội dung `checked` (và luôn là cảnh báo đỏ). */
    option?: {
        label: string;
        checked: { title: string; description?: string; confirmText?: string };
    };
};

type ConfirmState = ConfirmOptions & {
    open: boolean;
    resolve: ((ok: boolean) => void) | null;
    ticked: boolean;
};

const state = reactive<ConfirmState>({
    open: false,
    title: '',
    resolve: null,
    ticked: false,
});

let lastTicked = false;

function settle(ok: boolean): void {
    lastTicked = state.ticked;
    const resolve = state.resolve;
    state.resolve = null;
    state.open = false;
    resolve?.(ok);
}

export function confirm(options: ConfirmOptions): Promise<boolean> {
    // Đang có hộp mở thì coi như hộp cũ bị huỷ.
    settle(false);

    return new Promise<boolean>((resolve) => {
        state.title = options.title;
        state.description = options.description;
        state.confirmText = options.confirmText;
        state.cancelText = options.cancelText;
        state.destructive = options.destructive ?? false;
        state.option = options.option;
        state.ticked = false;
        state.resolve = resolve;
        state.open = true;
    });
}

/** Như confirm() nhưng có ô tick: trả về anh bấm đồng ý không và ô có được tick không. */
export async function confirmWithOption(
    options: ConfirmOptions,
): Promise<{ ok: boolean; ticked: boolean }> {
    const ok = await confirm(options);

    return { ok, ticked: ok && lastTicked };
}

export function useConfirm() {
    return { confirm };
}

export function useConfirmState() {
    return { state, settle };
}
