<script setup>
defineProps({
    variant: {
        type: String,
        default: 'neutral',
        validator: (value) => ['neutral', 'primary', 'success', 'warning', 'danger', 'info'].includes(value),
    },
    size: {
        type: String,
        default: 'md',
        validator: (value) => ['sm', 'md'].includes(value),
    },
});
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5 font-medium rounded-md border text-xs whitespace-nowrap"
        :class="[
            size === 'sm' ? 'px-2 py-0.5' : 'px-2.5 py-1',
            variant === 'neutral' && 'bg-raised text-ink-secondary border-hairline',
            variant === 'primary' && 'bg-accent-soft text-accent border-accent-border',
            variant === 'success' && 'bg-semantic-success-soft text-semantic-success border-semantic-success-border',
            variant === 'warning' && 'bg-semantic-warning-soft text-semantic-warning-strong border-semantic-warning-border',
            variant === 'danger' && 'bg-semantic-danger-soft text-semantic-danger border-semantic-danger-border',
            variant === 'info' && 'bg-semantic-info-soft text-semantic-info border-semantic-info-border',
        ]"
    >
        <span
            class="w-1.5 h-1.5 rounded-[50%] shrink-0"
            :class="[
                variant === 'neutral' && 'bg-ink-muted',
                variant === 'primary' && 'bg-accent',
                variant === 'success' && 'bg-semantic-success',
                variant === 'warning' && 'bg-semantic-warning',
                variant === 'danger' && 'bg-semantic-danger',
                variant === 'info' && 'bg-semantic-info',
            ]"
        ></span>
        <slot />
    </span>
</template>

