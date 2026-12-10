<script setup lang="ts">
import SelectBox from '@/Components/form/SelectBox.vue';
import { t } from '@/lib/i18n';
import type { TableFilter } from '@/types/table';

const props = defineProps<{
    filter: TableFilter;
    values: Record<string, string>;
}>();

const emit = defineEmits<{ change: [key: string, value: string] }>();

const control = 'h-control w-full rounded-control border border-line bg-card px-2 text-sm outline-none focus:border-brand';

function value(key: string): string {
    return props.values[key] ?? '';
}

/** A select filter: the empty choice ("All") is '' in the link. */
function choose(key: string, picked: string | number | null | undefined): void {
    emit('change', key, picked === null || picked === undefined ? '' : String(picked));
}

function update(key: string, event: Event): void {
    emit('change', key, (event.target as HTMLInputElement).value);
}
</script>

<template>
    <fieldset class="min-w-0">
        <legend class="mb-1 text-sm font-medium">{{ filter.label }}</legend>

        <SelectBox
            v-if="!filter.type || filter.type === 'select'"
            size="compact"
            trigger-class="h-control"
            :options="filter.options"
            :placeholder="t('All')"
            :model-value="value(filter.key)"
            :aria-label="filter.label"
            @update:model-value="choose(filter.key, $event)"
        />

        <!-- Three fixed choices: the same control, without a search box. -->
        <SelectBox
            v-else-if="filter.type === 'boolean'"
            size="compact"
            trigger-class="h-control"
            :searchable="false"
            :options="[
                { value: '1', label: filter.trueLabel ?? t('Yes') },
                { value: '0', label: filter.falseLabel ?? t('No') },
            ]"
            :placeholder="t('All')"
            :model-value="value(filter.key)"
            :aria-label="filter.label"
            @update:model-value="choose(filter.key, $event)"
        />

        <input v-else-if="filter.type === 'text'" type="text" :class="control" :value="value(filter.key)" :placeholder="filter.placeholder" :aria-label="filter.label" @change="update(filter.key, $event)" />

        <div v-else class="grid grid-cols-2 gap-2">
            <input
                :type="filter.type === 'date-range' ? 'date' : 'number'"
                :class="control"
                :value="value(`${filter.key}_from`)"
                :aria-label="`${filter.label}: ${t('From')}`"
                :placeholder="t('From')"
                @change="update(`${filter.key}_from`, $event)"
            />
            <input
                :type="filter.type === 'date-range' ? 'date' : 'number'"
                :class="control"
                :value="value(`${filter.key}_to`)"
                :aria-label="`${filter.label}: ${t('To')}`"
                :placeholder="t('To')"
                @change="update(`${filter.key}_to`, $event)"
            />
        </div>
    </fieldset>
</template>
