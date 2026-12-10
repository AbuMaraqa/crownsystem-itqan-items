<script setup lang="ts">
import { computed } from 'vue';

import { t } from '@/lib/i18n';
import { MinusSmall, MoreVertical, Palette, PlusSmall } from '@/lib/icons';

import type { TreeCategory, TreeGroupItem } from './types';
import { useItemTree } from './useItemTree';

/**
 * A category of the items tree with its number and name, as in the old system. Colour comes before
 * the item: under a category its sub-categories, then its colours (category × colour, with their kg
 * stock; the kg price on hover), each opening on its colour items, then the items in none of its
 * colours. Right-click or the ⋮ button opens the node's menu; a double click opens its card (a
 * colour item: its item's card, on the colours; a colour: its category's page).
 */
defineOptions({ name: 'ItemTreeCategory' });

const props = defineProps<{ node: TreeCategory; level: number }>();

const { tree, actions } = useItemTree();

const expanded = computed(() => tree.expandedCategories.value.has(props.node.id));
const branch = computed(() => tree.children.get(props.node.id));
const indent = (level: number): Record<string, string> => ({ paddingInlineStart: `${0.375 + level * 1.1}rem` });

const rowClass = (key: string): string[] => [
    'group flex cursor-pointer items-center gap-1.5 rounded-md px-1.5 select-none transition-colors outline-none focus-visible:ring-2 focus-visible:ring-brand-300',
    tree.activeNode.value === key ? 'bg-brand-500 text-white' : 'text-ink hover:bg-brand-50 dark:hover:bg-brand-500/10',
];

/** A colour item is edited on its item's card (colours tab); a profile of «بلا لون» on its own. */
function openGroupItem(item: TreeGroupItem): void {
    if (item.parent_id) actions.openItemCard(item.parent_id, 'variations');
    else actions.openItemCard(item.id);
}

function onKey(event: KeyboardEvent, open: () => void, card: () => void): void {
    if (event.key === 'Enter') card();
    else if (event.key === ' ') {
        event.preventDefault();
        open();
    } else if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
        event.preventDefault();
        (event.currentTarget as HTMLElement).querySelector<HTMLButtonElement>('[data-node-menu]')?.click();
    }
}
</script>

<template>
    <div role="treeitem" :aria-expanded="expanded" :aria-level="level + 1">
        <div
            :class="[rowClass(`c${node.id}`), 'py-1']"
            :style="indent(level)"
            tabindex="0"
            :title="t('Double-click to open the card')"
            @click="tree.toggleCategory(node.id)"
            @dblclick="actions.openCategoryNode(node.id)"
            @contextmenu.prevent.stop="actions.openMenu($event, 'category', node.id)"
            @keydown="onKey($event, () => tree.toggleCategory(node.id), () => actions.openCategoryNode(node.id))"
        >
            <span class="inline-flex size-4 shrink-0 items-center justify-center rounded-sm border border-current/30 opacity-70">
                <span v-if="tree.loading.value.has(`c${node.id}`)" class="size-2.5 animate-spin rounded-full border border-current border-e-transparent" />
                <MinusSmall v-else-if="expanded" class="size-3.5" />
                <PlusSmall v-else class="size-3.5" />
            </span>
            <bdi v-if="node.code" class="shrink-0 font-mono text-xs opacity-70" dir="ltr">{{ node.code }}</bdi>
            <span class="min-w-0 flex-1 truncate">{{ node.name }}</span>
            <button
                type="button"
                data-node-menu
                class="inline-flex size-6 shrink-0 items-center justify-center rounded opacity-60 hover:bg-black/10 hover:opacity-100 focus-visible:opacity-100 sm:opacity-0 sm:group-hover:opacity-70"
                :aria-label="t('Actions')"
                @click.stop="actions.openMenu($event, 'category', node.id)"
            >
                <MoreVertical class="size-4" />
            </button>
        </div>

        <div v-if="expanded && branch" role="group">
            <ItemTreeCategory v-for="child in branch.categories" :key="`c${child.id}`" :node="child" :level="level + 1" />

            <!-- The category's colours, then under each the colour items of that colour. -->
            <div v-for="colour in branch.colours" :key="`g${colour.id}`">
                <div
                    :class="[rowClass(`g${colour.id}`), 'py-0.5', { 'opacity-60': !colour.is_active }]"
                    :style="indent(level + 1)"
                    tabindex="0"
                    role="treeitem"
                    :aria-expanded="tree.expandedGroups.value.has(colour.id)"
                    :title="`${t('Kg price')}: ${colour.price}`"
                    @click="tree.toggleGroup(colour.id, node.id)"
                    @dblclick="actions.openGroupPage(node.id)"
                    @contextmenu.prevent.stop="actions.openMenu($event, 'group', colour.id)"
                    @keydown="onKey($event, () => tree.toggleGroup(colour.id, node.id), () => actions.openGroupPage(node.id))"
                >
                    <span class="inline-flex size-4 shrink-0 items-center justify-center rounded-sm border border-current/30 opacity-70">
                        <span v-if="tree.loading.value.has(`g${colour.id}`)" class="size-2.5 animate-spin rounded-full border border-current border-e-transparent" />
                        <MinusSmall v-else-if="tree.expandedGroups.value.has(colour.id)" class="size-3.5" />
                        <PlusSmall v-else class="size-3.5" />
                    </span>
                    <Palette class="size-4 shrink-0 opacity-70" />
                    <bdi class="shrink-0 font-mono text-xs opacity-70" dir="ltr">{{ colour.code }}</bdi>
                    <span class="min-w-0 flex-1 truncate font-medium">{{ colour.name }}</span>
                    <span class="shrink-0 text-[11px] tabular-nums opacity-70">{{ colour.weight }} {{ t('kg') }}</span>
                    <button
                        type="button"
                        data-node-menu
                        class="inline-flex size-6 shrink-0 items-center justify-center rounded opacity-60 hover:bg-black/10 hover:opacity-100 focus-visible:opacity-100 sm:opacity-0 sm:group-hover:opacity-70"
                        :aria-label="t('Actions')"
                        @click.stop="actions.openMenu($event, 'group', colour.id)"
                    >
                        <MoreVertical class="size-4" />
                    </button>
                </div>

                <template v-if="tree.expandedGroups.value.has(colour.id) && tree.groupItems.get(colour.id)">
                    <div
                        v-for="item in tree.groupItems.get(colour.id)!.items"
                        :key="`gi${item.id}`"
                        :class="[rowClass(`p${item.id}`), 'py-0.5 text-[13px]']"
                        :style="indent(level + 2)"
                        tabindex="0"
                        role="treeitem"
                        :title="t('Double-click to open the item card')"
                        @click="tree.selectProduct(item.id, { groupId: colour.id, categoryId: node.id })"
                        @dblclick="openGroupItem(item)"
                        @contextmenu.prevent.stop="actions.openMenu($event, 'product', item.id)"
                        @keydown="onKey($event, () => tree.selectProduct(item.id, { groupId: colour.id, categoryId: node.id }), () => openGroupItem(item))"
                    >
                        <span class="w-4 shrink-0 text-center opacity-40" aria-hidden="true">┄</span>
                        <bdi class="shrink-0 font-mono text-xs opacity-70" dir="ltr">{{ item.sku }}</bdi>
                        <span class="min-w-0 flex-1 truncate">{{ item.name }}</span>
                        <button
                            type="button"
                            data-node-menu
                            class="inline-flex size-6 shrink-0 items-center justify-center rounded opacity-60 hover:bg-black/10 hover:opacity-100 focus-visible:opacity-100 sm:opacity-0 sm:group-hover:opacity-70"
                            :aria-label="t('Actions')"
                            @click.stop="actions.openMenu($event, 'product', item.id)"
                        >
                            <MoreVertical class="size-4" />
                        </button>
                    </div>
                    <p v-if="!tree.groupItems.get(colour.id)!.items.length" class="py-0.5 text-xs text-muted" :style="indent(level + 2)">{{ t('No items in this colour yet.') }}</p>
                    <button v-if="tree.groupItems.get(colour.id)!.has_more" type="button" class="block py-0.5 text-xs font-medium text-brand-600 hover:underline dark:text-brand-400" :style="{ paddingInlineStart: `${0.375 + (level + 2) * 1.1 + 1.4}rem` }" @click="tree.showMoreInGroup(colour.id)">
                        {{ t('Show more') }}
                    </button>
                </template>
            </div>

            <div v-for="product in branch.products" :key="`p${product.id}`">
                <div
                    :class="[rowClass(`p${product.id}`), 'py-0.5']"
                    :style="indent(level + 1)"
                    tabindex="0"
                    role="treeitem"
                    :aria-expanded="product.has_colours ? tree.expandedProducts.value.has(product.id) : undefined"
                    :title="t('Double-click to open the item card')"
                    @click="product.has_colours ? tree.toggleProduct(product.id, node.id) : tree.selectProduct(product.id, { categoryId: node.id })"
                    @dblclick="actions.openItemCard(product.id)"
                    @contextmenu.prevent.stop="actions.openMenu($event, 'product', product.id)"
                    @keydown="onKey($event, () => (product.has_colours ? tree.toggleProduct(product.id, node.id) : tree.selectProduct(product.id, { categoryId: node.id })), () => actions.openItemCard(product.id))"
                >
                    <span v-if="product.has_colours" class="inline-flex size-4 shrink-0 items-center justify-center rounded-sm border border-current/30 opacity-70">
                        <span v-if="tree.loading.value.has(`p${product.id}`)" class="size-2.5 animate-spin rounded-full border border-current border-e-transparent" />
                        <MinusSmall v-else-if="tree.expandedProducts.value.has(product.id)" class="size-3.5" />
                        <PlusSmall v-else class="size-3.5" />
                    </span>
                    <span v-else class="w-4 shrink-0 text-center opacity-40" aria-hidden="true">┄</span>
                    <bdi class="shrink-0 font-mono text-xs opacity-70" dir="ltr">{{ product.sku }}</bdi>
                    <span class="min-w-0 flex-1 truncate" :class="{ 'font-medium': product.has_colours }">{{ product.name }}</span>
                    <button
                        type="button"
                        data-node-menu
                        class="inline-flex size-6 shrink-0 items-center justify-center rounded opacity-60 hover:bg-black/10 hover:opacity-100 focus-visible:opacity-100 sm:opacity-0 sm:group-hover:opacity-70"
                        :aria-label="t('Actions')"
                        @click.stop="actions.openMenu($event, 'product', product.id)"
                    >
                        <MoreVertical class="size-4" />
                    </button>
                </div>

                <!-- The colour items under their item; a colour is edited on its item's card. -->
                <template v-if="tree.expandedProducts.value.has(product.id)">
                    <div
                        v-for="colour in tree.colours.get(product.id) ?? []"
                        :key="`s${colour.id}`"
                        :class="[rowClass(`p${colour.id}`), 'py-0.5 text-[13px]']"
                        :style="indent(level + 2)"
                        tabindex="0"
                        role="treeitem"
                        :title="t('Double-click to open the item card')"
                        @click="tree.selectProduct(colour.id, { parentId: product.id })"
                        @dblclick="actions.openItemCard(product.id, 'variations')"
                        @contextmenu.prevent.stop="actions.openMenu($event, 'product', colour.id)"
                        @keydown="onKey($event, () => tree.selectProduct(colour.id, { parentId: product.id }), () => actions.openItemCard(product.id, 'variations'))"
                    >
                        <span class="w-4 shrink-0 text-center opacity-40" aria-hidden="true">┄</span>
                        <bdi class="shrink-0 font-mono text-xs opacity-70" dir="ltr">{{ colour.sku }}</bdi>
                        <span class="min-w-0 flex-1 truncate">{{ colour.name }}</span>
                        <button
                            type="button"
                            data-node-menu
                            class="inline-flex size-6 shrink-0 items-center justify-center rounded opacity-60 hover:bg-black/10 hover:opacity-100 focus-visible:opacity-100 sm:opacity-0 sm:group-hover:opacity-70"
                            :aria-label="t('Actions')"
                            @click.stop="actions.openMenu($event, 'product', colour.id)"
                        >
                            <MoreVertical class="size-4" />
                        </button>
                    </div>
                </template>
            </div>

            <button v-if="branch.has_more" type="button" class="block py-0.5 text-xs font-medium text-brand-600 hover:underline dark:text-brand-400" :style="{ paddingInlineStart: `${0.375 + (level + 1) * 1.1 + 1.4}rem` }" @click="tree.showMoreInTree(node.id)">
                {{ t('Show more') }}
            </button>
        </div>
    </div>
</template>
