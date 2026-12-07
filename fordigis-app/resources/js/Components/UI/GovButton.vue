<script setup>
import { Loader2 } from 'lucide-vue-next';

defineProps({
    as: {
        type: String,
        default: 'button',
        validator: (value) => ['button', 'a'].includes(value),
    },
    href: {
        type: String,
        default: undefined,
    },
    target: {
        type: String,
        default: undefined,
    },
    rel: {
        type: String,
        default: undefined,
    },
    variant: {
        type: String,
        default: 'primary',
        validator: (value) => ['primary', 'highlight', 'secondary', 'danger', 'success', 'ghost'].includes(value),
    },
    size: {
        type: String,
        default: 'md',
        validator: (value) => ['sm', 'md', 'lg'].includes(value),
    },
    disabled: {
        type: Boolean,
        default: false,
    },
    loading: {
        type: Boolean,
        default: false,
    },
});
</script>

<template>
    <component
        :is="as"
        :href="as === 'a' ? href : undefined"
        :target="as === 'a' ? target : undefined"
        :rel="as === 'a' ? rel : undefined"
        :disabled="as === 'button' ? (disabled || loading) : undefined"
        :aria-disabled="as === 'a' && (disabled || loading) ? 'true' : undefined"
        class="inline-flex items-center justify-center font-medium rounded-lg transition-[background-color,border-color,color,transform] duration-150 ease-unslop focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 active:scale-[0.98] disabled:opacity-50 disabled:cursor-not-allowed select-none"
        :class="[
            size === 'sm' && 'min-h-[44px] sm:min-h-0 sm:h-8 px-3 text-xs gap-1.5',
            size === 'md' && 'h-10 px-4 text-sm gap-2',
            size === 'lg' && 'h-11 px-5 text-sm gap-2',
            as === 'a' && (disabled || loading) && 'opacity-50 pointer-events-none',

            // Variants
            variant === 'primary' && 'bg-accent text-white hover:bg-accent-hover focus-visible:ring-accent shadow-subtle',
            variant === 'highlight' && 'bg-highlight-strong text-white hover:bg-highlight-hover focus-visible:ring-highlight shadow-subtle',
            variant === 'secondary' && 'bg-surface text-ink border border-hairline hover:bg-raised focus-visible:ring-accent shadow-subtle',
            variant === 'danger' && 'bg-semantic-danger text-white hover:bg-semantic-danger-hover focus-visible:ring-semantic-danger shadow-subtle',
            variant === 'success' && 'bg-semantic-success text-white hover:bg-semantic-success-hover focus-visible:ring-semantic-success shadow-subtle',
            variant === 'ghost' && 'text-ink-secondary hover:bg-raised hover:text-ink focus-visible:ring-accent'
        ]"
    >
        <Loader2
            v-if="loading"
            class="w-4 h-4 motion-safe:animate-spin shrink-0"
            :stroke-width="1.5"
        />
        <slot />
    </component>
</template>

