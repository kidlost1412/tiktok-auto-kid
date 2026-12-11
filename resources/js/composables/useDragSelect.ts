// Chọn nhiều thẻ video: nhấn chuột rồi kéo quét qua các thẻ (khung chọn), không cần Shift hay chế độ "Chọn".
// Dùng chung cho Kho riêng và Kho Xưởng. Thẻ trong lưới phải có `data-card-id`; vùng không được bắt đầu quét: `data-no-band`.
// Chuột: kéo quá ~6px mới tính là kéo (bấm thường vẫn mở/chọn như cũ). Cảm ứng: nhấn giữ ~0,35 giây rồi kéo.
// Bắt đầu từ thẻ chưa chọn = thêm vào; bắt đầu từ thẻ đã chọn = quét bỏ chọn. Esc huỷ, về như trước khi kéo.
// Cũng gắn phím tắt: Ctrl/Cmd+A chọn tất cả, Esc bỏ chọn (không chạy khi đang gõ chữ hoặc có hộp thoại khác mở).
import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue';

const DRAG_THRESHOLD = 6;
const HOLD_MS = 350;
const EDGE = 90;

interface Drag<V> {
    ax: number; // điểm bắt đầu theo toạ độ trang (đã cộng cuộn)
    ay: number;
    cx: number; // con trỏ hiện tại theo màn hình
    cy: number;
    on: boolean;
    base: Record<number, V>;
    active: boolean; // false = mới nhấn, chưa vượt ngưỡng
    touch: boolean;
}

export interface DragSelectOptions<V> {
    grid: Ref<HTMLElement | null>;
    picked: Ref<Record<number, V>>;
    /** Giá trị lưu khi chọn thẻ `id` ở trang đang xem; null = thẻ không chọn được. */
    entry: (id: number) => V | null;
    /** Phần tử gốc của trang (để biết hộp thoại nào là của trang khác). */
    root?: Ref<HTMLElement | null>;
    /** Phím tắt chỉ chạy khi đang ở chế độ chọn hoặc đã có video được chọn. */
    shortcutsActive: () => boolean;
    selectAll: () => void;
    /** Esc (ngoài lúc đang kéo): bỏ chọn, hoặc thoát chế độ chọn nếu chưa chọn gì. */
    escape: () => void;
}

export function useDragSelect<V>(o: DragSelectOptions<V>) {
    let drag: Drag<V> | null = null;
    let hold: {
        x: number;
        y: number;
        id: number;
        timer: ReturnType<typeof setTimeout>;
    } | null = null;
    let raf = 0;
    let suppress = false;

    /** Khung chọn đang vẽ (toạ độ màn hình, position: fixed). */
    const band = ref<{
        left: number;
        top: number;
        width: number;
        height: number;
    } | null>(null);
    /** Thẻ đang được nhấn giữ (cảm ứng) để nháy báo hiệu sắp vào chế độ kéo. */
    const holdingId = ref<number | null>(null);

    const cardIdAt = (el: Element | null): number | null => {
        const c = el?.closest?.('[data-card-id]') as HTMLElement | null;

        return c ? Number(c.dataset.cardId) : null;
    };

    const updateBand = () => {
        if (!drag?.active) {
            band.value = null;

            return;
        }

        const x1 = drag.ax - window.scrollX;
        const y1 = drag.ay - window.scrollY;

        band.value = {
            left: Math.min(x1, drag.cx),
            top: Math.min(y1, drag.cy),
            width: Math.abs(drag.cx - x1),
            height: Math.abs(drag.cy - y1),
        };
    };

    // Chọn mọi thẻ chạm khung (cộng/trừ vào tập chọn ban đầu).
    const applyBand = () => {
        if (!drag?.active || !o.grid.value || !band.value) {
            return;
        }

        const b = band.value;
        const next = { ...drag.base };

        for (const el of o.grid.value.querySelectorAll<HTMLElement>(
            '[data-card-id]',
        )) {
            const r = el.getBoundingClientRect();

            if (
                r.right < b.left ||
                r.left > b.left + b.width ||
                r.bottom < b.top ||
                r.top > b.top + b.height
            ) {
                continue;
            }

            const id = Number(el.dataset.cardId);
            const v = o.entry(id);

            if (v === null) {
                continue;
            }

            if (drag.on) {
                next[id] = v;
            } else {
                delete next[id];
            }
        }

        o.picked.value = next;
    };

    const refresh = () => {
        updateBand();
        applyBand();
    };

    // Tự cuộn khi con trỏ gần mép trên/dưới; càng sát mép càng nhanh.
    const tick = () => {
        raf = 0;

        if (!drag?.active) {
            return;
        }

        const top = EDGE - drag.cy;
        const bottom = drag.cy - (window.innerHeight - EDGE);
        const speed =
            top > 0
                ? -Math.min(28, 4 + top * 0.25)
                : bottom > 0
                  ? Math.min(28, 4 + bottom * 0.25)
                  : 0;

        if (speed) {
            window.scrollBy(0, speed);
            refresh();
        }

        raf = requestAnimationFrame(tick);
    };

    const removeListeners = () => {
        window.removeEventListener('pointermove', onMove);
        window.removeEventListener('pointerup', endDrag);
        window.removeEventListener('pointercancel', endDrag);
        window.removeEventListener('keydown', onKey);
        document.documentElement.classList.remove('rieng-dragging');
    };

    const swallowClick = (e: MouseEvent) => {
        e.stopPropagation();
        e.preventDefault();
    };

    function endDrag() {
        removeListeners();

        if (hold) {
            clearTimeout(hold.timer);
            hold = null;
        }

        holdingId.value = null;

        if (raf) {
            cancelAnimationFrame(raf);
            raf = 0;
        }

        const wasActive = drag?.active ?? false;

        drag = null;
        band.value = null;

        // Vừa kéo xong: nuốt cú click đi kèm (mở video, bấm nút trên thẻ) để không làm gì ngoài ý muốn.
        if (wasActive) {
            suppress = true;
            window.addEventListener('click', swallowClick, true);
            setTimeout(() => {
                suppress = false;
                window.removeEventListener('click', swallowClick, true);
            }, 0);
        }
    }

    function onKey(e: KeyboardEvent) {
        if (e.key === 'Escape' && drag) {
            if (drag.active) {
                o.picked.value = drag.base;
            }

            endDrag();
        }
    }

    const activate = () => {
        if (!drag || drag.active) {
            return;
        }

        drag.active = true;
        document.documentElement.classList.add('rieng-dragging');
        window.getSelection()?.removeAllRanges();
        holdingId.value = null;
        raf = requestAnimationFrame(tick);
    };

    function onMove(e: PointerEvent) {
        if (!drag) {
            return;
        }

        drag.cx = e.clientX;
        drag.cy = e.clientY;

        if (!drag.active) {
            const moved = Math.hypot(
                e.clientX - (drag.ax - window.scrollX),
                e.clientY - (drag.ay - window.scrollY),
            );

            if (drag.touch) {
                // Vuốt trước khi nhấn giữ đủ lâu = đang cuộn trang, bỏ.
                if (moved > 10) {
                    endDrag();
                }

                return;
            }

            if (moved < DRAG_THRESHOLD) {
                return;
            }

            activate();
        }

        refresh();
    }

    /**
     * Nơi được bắt đầu quét chọn: trên thẻ video (kể cả nút trên thẻ: kéo đi thì không bấm nút) hoặc khoảng trống
     * ngang hàng lưới (lề hai bên, khe giữa thẻ). Không bắt đầu trong ô nhập, link, hộp thoại hay thanh lọc.
     */
    const canStartBand = (t: HTMLElement, e: PointerEvent): boolean => {
        const g = o.grid.value;

        if (
            !g ||
            t.closest(
                'input, select, textarea, a, [contenteditable], [role="dialog"], [data-no-band], header, nav',
            )
        ) {
            return false;
        }

        if (g.contains(t)) {
            return true;
        }

        if (
            t.closest(
                'button, [role="button"], [role="menu"], [role="listbox"]',
            )
        ) {
            return false;
        }

        // Lề ngoài lưới: chỉ khi ngang hàng lưới (để không nhầm với phần trên/dưới trang).
        const r = g.getBoundingClientRect();

        return e.clientY >= r.top && e.clientY <= r.bottom;
    };

    const onPointerDown = (e: PointerEvent) => {
        const t = e.target as HTMLElement;
        const id = cardIdAt(t);

        if (!canStartBand(t, e)) {
            return;
        }

        if (
            e.pointerType === 'mouse' &&
            (e.button !== 0 ||
                e.shiftKey ||
                e.ctrlKey ||
                e.metaKey ||
                e.altKey)
        ) {
            return;
        }

        // Điểm bắt đầu: trên thẻ chưa chọn = thêm; trên thẻ đã chọn = quét bỏ; ở khe giữa các thẻ = thêm.
        const startsOnPicked = id !== null && id in o.picked.value;
        const touch = e.pointerType !== 'mouse';

        drag = {
            ax: e.clientX + window.scrollX,
            ay: e.clientY + window.scrollY,
            cx: e.clientX,
            cy: e.clientY,
            on: !startsOnPicked,
            base: { ...o.picked.value },
            active: false,
            touch,
        };

        if (touch) {
            if (id === null) {
                drag = null;

                return;
            }

            holdingId.value = id;
            hold = {
                x: e.clientX,
                y: e.clientY,
                id,
                timer: setTimeout(() => {
                    hold = null;
                    activate();
                    refresh();
                }, HOLD_MS),
            };
        }

        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', endDrag);
        window.addEventListener('pointercancel', endDrag);
        window.addEventListener('keydown', onKey);
    };

    // Đang kéo bằng ngón tay thì chặn trang cuộn theo.
    const onTouchMove = (e: TouchEvent) => {
        if (drag?.active && e.cancelable) {
            e.preventDefault();
        }
    };

    // Chặn kéo ảnh gốc của trình duyệt và menu chuột phải/nhấn giữ khi đang kéo chọn.
    const onDragStart = (e: Event) => e.preventDefault();
    const onContextMenu = (e: Event) => {
        if (drag || hold) {
            e.preventDefault();
        }
    };

    const otherDialogOpen = () =>
        [
            ...document.querySelectorAll(
                '[role="dialog"], [role="alertdialog"]',
            ),
        ].some((d) => !o.root?.value || !d.contains(o.root.value));

    const onShortcut = (e: KeyboardEvent) => {
        if (drag || e.defaultPrevented || !o.shortcutsActive()) {
            return;
        }

        const t = e.target as HTMLElement | null;

        if (
            t?.closest?.(
                'input, textarea, select, [contenteditable="true"], [contenteditable=""]',
            ) ||
            otherDialogOpen()
        ) {
            return;
        }

        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'a') {
            e.preventDefault();
            o.selectAll();
        } else if (e.key === 'Escape') {
            o.escape();
        }
    };

    onMounted(() => {
        document.addEventListener('keydown', onShortcut);
        // Quét chọn bắt đầu được cả ở lề ngoài lưới (khi thẻ phủ kín màn hình vẫn kéo được).
        document.addEventListener('pointerdown', onPointerDown);
    });

    // Lưới được dựng lại khi chuyển giữa khung xương / video / trang trống: gắn lại bộ bắt cảm ứng mỗi lần.
    watch(
        o.grid,
        (el, old) => {
            old?.removeEventListener('touchmove', onTouchMove);
            el?.addEventListener('touchmove', onTouchMove, { passive: false });
        },
        { flush: 'post' },
    );

    onBeforeUnmount(() => {
        document.removeEventListener('keydown', onShortcut);
        document.removeEventListener('pointerdown', onPointerDown);
        o.grid.value?.removeEventListener('touchmove', onTouchMove);
        endDrag();
    });

    return {
        band,
        holdingId,
        onDragStart,
        onContextMenu,
        /** Đang kéo (dùng để tạm dừng tự làm mới). */
        dragging: () => drag !== null,
        /** Vừa kéo xong: bỏ qua cú click đi kèm. */
        suppressed: () => suppress,
    };
}
