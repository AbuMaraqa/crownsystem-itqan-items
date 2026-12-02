<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

import { t } from '@/lib/i18n';
import { FileText, Upload, X } from '@/lib/icons';

import { type Attachment, ATTACHMENT_EXTENSIONS, MAX_ATTACHMENTS } from './attachments';

/**
 * The attachments of a document: pick or drop images and files, see the saved ones (an image as a
 * picture, any other file as its type), open, remove or drag them into order. Nothing is stored
 * until the document is saved (`submitWithAttachments`).
 */
const props = defineProps<{
    existing?: Attachment[];
    readonly?: boolean;
    /** The form's errors; those of `attachments` are shown here. */
    errors?: Record<string, string>;
}>();

const files = defineModel<File[]>('files', { required: true });
const removed = defineModel<number[]>('removed', { required: true });
const order = defineModel<number[]>('order', { required: true });

const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

const list = ref<HTMLElement>();
const dragging = ref(false);
const tooMany = ref(false);
const previews = new Map<File, string>();

const accept = ATTACHMENT_EXTENSIONS.map((extension) => `.${extension}`).join(',');

const kept = computed(() => {
    const position = (file: Attachment): number => {
        const index = order.value.indexOf(file.id);

        return index === -1 ? Number.MAX_SAFE_INTEGER : index;
    };

    return (props.existing ?? []).filter((file) => !removed.value.includes(file.id)).sort((a, b) => position(a) - position(b));
});

const added = computed(() =>
    files.value.map((file) => ({ file, url: preview(file), extension: file.name.includes('.') ? (file.name.split('.').pop() ?? '') : '' })),
);

const messages = computed(() => [
    ...new Set(
        Object.entries(props.errors ?? {})
            .filter(([key]) => key === 'attachments' || key.startsWith('attachments.'))
            .map(([, message]) => message),
    ),
]);

/** Only an image has a preview. */
function preview(file: File): string | null {
    if (!IMAGE_TYPES.includes(file.type)) return null;

    if (!previews.has(file)) previews.set(file, URL.createObjectURL(file));

    return previews.get(file) ?? null;
}

/** Frees the previews of files that were removed or saved. */
watch(files, (current) => {
    for (const [file, url] of previews) {
        if (current.includes(file)) continue;

        URL.revokeObjectURL(url);
        previews.delete(file);
    }
});

function add(chosen: FileList | null | undefined): void {
    const all = [...files.value, ...Array.from(chosen ?? [])];

    tooMany.value = all.length > MAX_ATTACHMENTS;
    files.value = all.slice(0, MAX_ATTACHMENTS);
}

function picked(event: Event): void {
    const input = event.target as HTMLInputElement;

    add(input.files);
    input.value = '';
}

function dropped(event: DragEvent): void {
    dragging.value = false;
    add(event.dataTransfer?.files);
}

function removeNew(file: File): void {
    files.value = files.value.filter((item) => item !== file);
    tooMany.value = false;
}

function removeSaved(id: number): void {
    removed.value = [...removed.value, id];
}

function size(bytes: number): string {
    return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

let sortable: { destroy: () => void } | null = null;

onMounted(async () => {
    if (props.readonly || !list.value) return;

    const { default: Sortable } = await import('sortablejs');

    if (!list.value) return;

    sortable = Sortable.create(list.value, {
        draggable: '[data-saved-file]',
        filter: 'button',
        preventOnFilter: false,
        animation: 150,
        onEnd: ({ item, from, oldDraggableIndex: oldIndex, newDraggableIndex: newIndex }) => {
            if (oldIndex === undefined || newIndex === undefined || oldIndex === newIndex) return;

            // Vue owns these nodes: put the file back and let the new order re-render the list.
            from.removeChild(item);
            from.insertBefore(item, from.children[oldIndex] ?? null);

            const ids = kept.value.map((file) => file.id);
            ids.splice(newIndex, 0, ...ids.splice(oldIndex, 1));
            order.value = ids;
        },
    });
});

onBeforeUnmount(() => {
    previews.forEach((url) => URL.revokeObjectURL(url));
    sortable?.destroy();
});

const cardClass = 'relative flex min-w-0 flex-col overflow-hidden rounded-control border bg-card';
const thumbClass = 'flex aspect-video w-full flex-col items-center justify-center gap-1 bg-gray-50 text-muted dark:bg-white/5';
const removeClass = 'absolute end-1 top-1 rounded bg-card/90 p-0.5 text-ink hover:text-danger';
</script>

<template>
    <div class="grid gap-4">
        <label
            v-if="!readonly"
            class="flex cursor-pointer flex-col items-center justify-center gap-1.5 rounded-control border border-dashed px-4 py-6 text-center text-sm transition-colors hover:border-brand-500"
            :class="dragging ? 'border-brand-500 bg-brand-50 dark:bg-brand-500/10' : 'border-line'"
            @dragover.prevent="dragging = true"
            @dragleave.prevent="dragging = false"
            @drop.prevent="dropped"
        >
            <Upload class="size-6 text-muted" />
            <span class="font-medium text-ink">{{ t('Drop images or files here, or click to choose') }}</span>
            <span class="text-xs text-muted">{{ t('Images, PDF, Word, Excel, drawings and compressed files; up to 20 MB each. They are stored when the order is saved.') }}</span>
            <input type="file" class="sr-only" multiple :accept="accept" @change="picked" />
        </label>

        <p v-for="message in messages" :key="message" class="text-sm text-danger" role="alert">{{ message }}</p>
        <p v-if="tooMany" class="text-sm text-danger" role="alert">{{ t('Only :count files can be added in one save. Save the order, then add the rest.', { count: MAX_ATTACHMENTS }) }}</p>

        <div v-show="kept.length || added.length" ref="list" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
            <div v-for="file in kept" :key="file.id" data-saved-file :class="[cardClass, 'border-line', readonly ? '' : 'cursor-grab']">
                <a :href="file.url" target="_blank" rel="noopener" draggable="false" class="block" :title="file.name">
                    <img v-if="file.is_image" :src="file.url" :alt="file.name" draggable="false" class="aspect-video w-full object-cover" />
                    <span v-else :class="thumbClass"><FileText class="size-7" /><bdi class="text-xs font-semibold uppercase">{{ file.extension }}</bdi></span>
                    <span class="block px-2 py-1.5">
                        <bdi class="block truncate text-xs font-medium text-ink">{{ file.name }}</bdi>
                        <bdi class="text-[11px] text-muted" dir="ltr">{{ file.size }}</bdi>
                    </span>
                </a>
                <button v-if="!readonly" type="button" :class="removeClass" :aria-label="t('Remove')" :title="t('Remove')" @click="removeSaved(file.id)"><X class="size-4" /></button>
            </div>

            <!-- Not saved yet. -->
            <div v-for="(item, index) in added" :key="`new-${index}-${item.file.name}`" :class="[cardClass, 'border-brand-500']" :title="item.file.name">
                <img v-if="item.url" :src="item.url" :alt="item.file.name" class="aspect-video w-full object-cover" />
                <span v-else :class="thumbClass"><FileText class="size-7" /><bdi class="text-xs font-semibold uppercase">{{ item.extension }}</bdi></span>
                <span class="block px-2 py-1.5">
                    <bdi class="block truncate text-xs font-medium text-ink">{{ item.file.name }}</bdi>
                    <span class="text-[11px] text-muted"><bdi dir="ltr">{{ size(item.file.size) }}</bdi> · {{ t('Not saved yet') }}</span>
                </span>
                <button type="button" :class="removeClass" :aria-label="t('Remove')" :title="t('Remove')" @click="removeNew(item.file)"><X class="size-4" /></button>
            </div>
        </div>

        <p v-if="readonly && !kept.length" class="text-sm text-muted">{{ t('No attachments.') }}</p>
    </div>
</template>
