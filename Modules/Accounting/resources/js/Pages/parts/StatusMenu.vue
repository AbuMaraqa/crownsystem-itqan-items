<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

import Badge from '@/Components/ui/Badge.vue';
import DropdownItem from '@/Components/ui/DropdownItem.vue';
import DropdownMenu from '@/Components/ui/DropdownMenu.vue';
import { confirm } from '@/lib/confirm';
import { t } from '@/lib/i18n';
import { ChevronDown } from '@/lib/icons';

import type { StatusBadge, StatusStep } from './statusBadge';

/**
 * A document's status in a list. When the row may move on (`StatusBadge::steps()` on the server), the badge
 * opens a menu of the next statuses; picking one asks first, then posts to its route.
 */
const props = withDefaults(defineProps<{ status: StatusBadge | null; steps?: StatusStep[]; title: string }>(), { steps: () => [] });

const busy = ref(false);

async function change(step: StatusStep): Promise<void> {
    const confirmed = await confirm({
        title: t('Change the status of :name to «:status»?', { name: props.title, status: step.label }),
        confirmLabel: t('Change Status'),
        tone: step.tone === 'danger' ? 'danger' : 'primary',
    });

    if (confirmed) {
        router.post(step.url, {}, { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) });
    }
}
</script>

<template>
    <DropdownMenu v-if="status && steps.length" align="start" content-class="w-52">
        <template #trigger="{ open }">
            <button type="button" class="inline-flex rounded-md transition-opacity hover:opacity-80 disabled:opacity-50" :disabled="busy" :aria-label="t('Change Status')" :title="t('Change Status')">
                <Badge :tone="status.tone" dot>
                    {{ status.label }}
                    <ChevronDown class="-me-0.5 size-3 transition-transform" :class="{ 'rotate-180': open }" />
                </Badge>
            </button>
        </template>
        <p class="px-2.5 pt-1 pb-2 text-xs text-muted">{{ t('Change status to') }}</p>
        <DropdownItem v-for="step in steps" :key="step.url" @select="change(step)">
            <Badge :tone="step.tone" dot>{{ step.label }}</Badge>
        </DropdownItem>
    </DropdownMenu>
    <Badge v-else-if="status" :tone="status.tone" dot>{{ status.label }}</Badge>
</template>
