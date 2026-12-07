<script>
let nextModalId = 0;
</script>

<script setup>
import { ref, watch, nextTick, onMounted } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    show: {
        type: Boolean,
        required: true,
    },
    title: {
        type: String,
        default: '',
    },
    maxWidth: {
        type: String,
        default: 'lg',
        validator: (value) => ['sm', 'md', 'lg', 'xl', '2xl'].includes(value),
    },
    closeable: {
        type: Boolean,
        default: true,
    },
});

const emit = defineEmits(['close']);

const dialogRef = ref(null);
const pointerStartedOnBackdrop = ref(false);
const titleId = `gov-modal-title-${++nextModalId}`;

const MAX_WIDTH_CLASSES = {
    sm: 'max-w-sm',
    md: 'max-w-md',
    lg: 'max-w-lg',
    xl: 'max-w-xl',
    '2xl': 'max-w-2xl',
};

async function syncDialog(open) {
    await nextTick();
    const el = dialogRef.value;
    if (!el) return;
    if (open) {
        if (!el.open) el.showModal();
    } else if (el.open) {
        el.close();
    }
}

watch(() => props.show, syncDialog);

onMounted(() => {
    if (props.show) {
        syncDialog(true);
    }
});

function requestClose() {
    if (props.closeable) {
        emit('close');
    }
}

function handleNativeCancel(event) {
    event.preventDefault();
    requestClose();
}

function handlePointerDown(event) {
    pointerStartedOnBackdrop.value = event.target === dialogRef.value;
}

function handleBackdropClick(event) {
    if (pointerStartedOnBackdrop.value && event.target === dialogRef.value) {
        requestClose();
    }
    pointerStartedOnBackdrop.value = false;
}
</script>

<template>
    <dialog
        ref="dialogRef"
        :aria-labelledby="title || $slots.header ? titleId : undefined"
        class="w-[calc(100vw-2rem)] max-h-[90dvh] overflow-y-auto rounded-xl bg-surface text-ink border border-hairline p-0 shadow-floating backdrop:bg-ink/40"
        :class="MAX_WIDTH_CLASSES[maxWidth] || MAX_WIDTH_CLASSES.lg"
        @cancel="handleNativeCancel"
        @pointerdown="handlePointerDown"
        @click="handleBackdropClick"
    >
        <div class="flex flex-col">
            <div
                v-if="title || $slots.header || closeable"
                class="px-6 py-4 bg-surface border-b border-hairline flex items-center justify-between gap-3 sticky top-0 z-10"
            >
                <div :id="titleId" class="min-w-0 flex-1">
                    <slot name="header">
                        <h2 class="text-base font-semibold text-ink truncate">
                            {{ title }}
                        </h2>
                    </slot>
                </div>

                <button
                    v-if="closeable"
                    type="button"
                    aria-label="Tutup modal"
                    class="min-w-[44px] min-h-[44px] sm:min-w-0 sm:min-h-0 sm:w-8 sm:h-8 inline-flex items-center justify-center rounded-lg text-ink-muted hover:text-ink hover:bg-raised focus:outline-none focus-visible:ring-2 focus-visible:ring-accent transition-colors duration-150 ease-unslop shrink-0"
                    @click="requestClose"
                >
                    <X class="w-4 h-4" :stroke-width="1.5" />
                </button>
            </div>

            <div class="p-6">
                <slot />
            </div>

            <div
                v-if="$slots.footer"
                class="px-6 py-4 bg-canvas border-t border-hairline flex flex-wrap items-center justify-end gap-2.5"
            >
                <slot name="footer" />
            </div>
        </div>
    </dialog>
</template>
