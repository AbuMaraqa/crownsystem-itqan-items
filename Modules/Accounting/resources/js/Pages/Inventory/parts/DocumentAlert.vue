<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

import { t } from '@/lib/i18n';
import { CircleAlert, X } from '@/lib/icons';

/**
 * Why the service refused the last action (InventoryDocumentPages::refused), every reason on its
 * own line: e.g. each item short of stock with what is available and what is required.
 * `messages` are the page's own reasons, when it stopped the action before it reached the server;
 * the user may close those, and they stay in view under the header while the page is scrolled
 * (the parent must be a flex column or a block: inside a grid row nothing can stick).
 */
const props = withDefaults(defineProps<{ messages?: string[] }>(), { messages: () => [] });

defineEmits<{ dismiss: [] }>();

const page = usePage();
const lines = computed(() => {
    const message = (page.props.errors as Record<string, string> | undefined)?.document;

    return [...props.messages, ...(message ? message.split('\n').filter(Boolean) : [])];
});
</script>

<template>
    <div
        v-if="lines.length"
        class="flex items-start gap-3 rounded-xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/30 dark:text-error-400"
        :class="messages.length ? 'sticky top-[calc(var(--spacing-header)+0.5rem)] z-20 shadow-theme-lg dark:bg-card' : 'dark:bg-error-500/10'"
        role="alert"
    >
        <CircleAlert class="mt-0.5 size-5 shrink-0" />
        <ul class="space-y-1" :class="{ 'max-h-40 overflow-y-auto': messages.length }">
            <li v-for="(line, index) in lines" :key="index" :class="index === 0 && lines.length > 1 ? 'font-semibold' : ''">{{ line }}</li>
        </ul>
        <button v-if="messages.length" type="button" class="ms-auto shrink-0 rounded outline-none focus-visible:shadow-focus-ring" :aria-label="t('Close')" :title="t('Close')" @click="$emit('dismiss')"><X class="size-4" /></button>
    </div>
</template>
