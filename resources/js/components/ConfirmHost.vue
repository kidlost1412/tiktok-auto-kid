<script setup lang="ts">
// Vẽ hộp xác nhận của useConfirm(). Gắn đúng một lần trong AppLayout.
import { IconAlertTriangle, IconHelp } from '@tabler/icons-vue';
import { computed, nextTick, ref } from 'vue';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useConfirmState } from '@/composables/useConfirm';

const { state, settle } = useConfirmState();

// Ô tick "xoá hẳn luôn": tick thì hộp đổi sang cảnh báo đỏ.
const shown = computed(() =>
    state.option && state.ticked
        ? { ...state.option.checked, destructive: true }
        : {
              title: state.title,
              description: state.description,
              confirmText: state.confirmText,
              destructive: state.destructive,
          },
);

const cancelBtn = ref<InstanceType<typeof Button> | null>(null);
const okBtn = ref<InstanceType<typeof Button> | null>(null);

// Việc nguy hiểm thì mặc định dừng ở nút Huỷ để Enter không lỡ tay.
function focusDefault(ev: Event): void {
    ev.preventDefault();
    void nextTick(() => {
        const target = shown.value.destructive ? cancelBtn.value : okBtn.value;
        (target?.$el as HTMLElement | undefined)?.focus();
    });
}

function onOpenChange(open: boolean): void {
    if (!open) settle(false);
}
</script>

<template>
    <Dialog :open="state.open" @update:open="onOpenChange">
        <DialogContent
            class="sm:max-w-md"
            :show-close-button="false"
            :fullscreen-on-mobile="false"
            data-testid="confirm-dialog"
            @open-auto-focus="focusDefault"
        >
            <DialogHeader>
                <div class="flex items-start gap-3">
                    <span
                        class="grid size-10 shrink-0 place-items-center rounded-full"
                        :class="
                            shown.destructive
                                ? 'bg-critical-subtle text-critical'
                                : 'bg-secondary text-muted-foreground'
                        "
                        aria-hidden="true"
                    >
                        <IconAlertTriangle
                            v-if="shown.destructive"
                            class="size-5"
                        />
                        <IconHelp v-else class="size-5" />
                    </span>
                    <div class="flex min-w-0 flex-1 flex-col gap-1.5 text-left">
                        <DialogTitle>{{ shown.title }}</DialogTitle>
                        <DialogDescription
                            v-if="shown.description"
                            class="text-sm break-words whitespace-pre-line text-muted-foreground"
                        >
                            {{ shown.description }}
                        </DialogDescription>
                    </div>
                </div>
            </DialogHeader>
            <label
                v-if="state.option"
                class="flex cursor-pointer items-start gap-2 text-sm"
                data-testid="confirm-option"
            >
                <input
                    v-model="state.ticked"
                    type="checkbox"
                    class="mt-0.5 size-4 accent-primary"
                    data-testid="confirm-option-input"
                />
                <span :class="state.ticked ? 'text-destructive-text' : ''">{{
                    state.option.label
                }}</span>
            </label>
            <DialogFooter>
                <Button
                    ref="cancelBtn"
                    type="button"
                    variant="ghost"
                    @click="settle(false)"
                >
                    {{ state.cancelText ?? 'Huỷ' }}
                </Button>
                <Button
                    ref="okBtn"
                    type="button"
                    :variant="shown.destructive ? 'destructive' : 'default'"
                    @click="settle(true)"
                >
                    {{ shown.confirmText ?? 'Đồng ý' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
