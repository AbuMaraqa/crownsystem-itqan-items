<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref, type Component } from 'vue';

import { fallbackNavIcon, navIcons, type NavEntry } from '@/Components/layout/navIcons';
import { useNavigation } from '@/Components/layout/useNavigation';
import { t } from '@/lib/i18n';
import { Bolt, Plus, Search, X } from '@/lib/icons';
import { matchesSearch } from '@/lib/searchText';

import WidgetCard from './WidgetCard.vue';

/**
 * A button for every page in the system, built from the sidebar the server already sent (so the same
 * permissions and the same titles, nothing listed twice). "Create" pages come first, then the pages the
 * user opens most from here, then every sidebar group.
 */
interface Shortcut {
    key: string;
    title: string;
    group: string | null;
    href: string;
    icon: Component;
    creates: boolean;
}

const USAGE_KEY = 'home.quick-access.usage';
const FREQUENT = 6;

const { entries, hrefOf } = useNavigation();
const query = ref('');

const usage = ref<Record<string, number>>(readUsage());

function readUsage(): Record<string, number> {
    try {
        const value = JSON.parse(localStorage.getItem(USAGE_KEY) ?? '{}');

        return value && typeof value === 'object' ? value : {};
    } catch {
        return {};
    }
}

function remember(shortcut: Shortcut): void {
    usage.value = { ...usage.value, [shortcut.key]: (usage.value[shortcut.key] ?? 0) + 1 };

    try {
        localStorage.setItem(USAGE_KEY, JSON.stringify(usage.value));
    } catch {
        // Private mode: nothing is kept.
    }
}

const isCreate = (route: string): boolean => /\.(add|create)$/.test(route);

function shortcut(entry: NavEntry, parent: NavEntry | null): Shortcut {
    const route = entry.route as string;

    return {
        key: route,
        title: t(entry.title),
        group: parent ? t(parent.title) : null,
        href: hrefOf(entry),
        icon: navIcons[entry.icon] ?? navIcons[parent?.icon ?? ''] ?? fallbackNavIcon,
        creates: isCreate(route),
    };
}

/** The sidebar groups in their order; single links (other than Home) gather under "General". */
const groups = computed(() => {
    const general: Shortcut[] = [];
    const list: { title: string; icon: Component; items: Shortcut[] }[] = [];

    for (const entry of entries.value) {
        if (entry.type === 'group') {
            const items = (entry.children ?? []).filter((child) => child.route).map((child) => shortcut(child, entry));
            if (items.length) list.push({ title: t(entry.title), icon: navIcons[entry.icon] ?? fallbackNavIcon, items });
        } else if (entry.route && entry.route !== 'home' && entry.route !== 'dashboard') {
            general.push(shortcut(entry, null));
        }
    }

    return general.length ? [{ title: t('General'), icon: navIcons['solar-widget-add-bold-duotone'] ?? fallbackNavIcon, items: general }, ...list] : list;
});

const all = computed(() => groups.value.flatMap((group) => group.items));

const creates = computed(() => all.value.filter((item) => item.creates));

const frequent = computed(() =>
    all.value
        .filter((item) => (usage.value[item.key] ?? 0) > 0)
        .sort((a, b) => (usage.value[b.key] ?? 0) - (usage.value[a.key] ?? 0))
        .slice(0, FREQUENT),
);

const searching = computed(() => query.value.trim() !== '');

const results = computed(() => all.value.filter((item) => matchesSearch(`${item.title} ${item.group ?? ''}`, query.value)));
</script>

<template>
    <WidgetCard v-if="groups.length" :title="t('Quick Access')" :description="t('Every page you can open, one click away.')">
        <template #actions>
            <label class="relative block w-64 max-w-full">
                <Search class="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-gray-400" />
                <input
                    v-model="query"
                    type="search"
                    :placeholder="t('Find a page…')"
                    class="h-control w-full rounded-control border border-line bg-card ps-8 pe-8 text-sm text-ink placeholder:text-gray-400 focus:border-brand-300 focus:shadow-focus-ring focus:outline-none dark:focus:border-brand-800"
                    @keydown.esc="query = ''"
                />
                <button v-if="searching" type="button" class="absolute end-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600" :aria-label="t('Clear')" @click="query = ''">
                    <X class="size-4" />
                </button>
            </label>
        </template>

        <!-- Searching: one flat list of matches. -->
        <div v-if="searching">
            <div v-if="results.length" class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                <Link
                    v-for="item in results"
                    :key="item.key"
                    :href="item.href"
                    class="group flex items-center gap-3 rounded-lg border border-line p-2.5 transition-colors hover:border-brand-200 hover:bg-brand-50/50 dark:hover:border-brand-500/30 dark:hover:bg-brand-500/5"
                    @click="remember(item)"
                >
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-500 transition-colors group-hover:bg-brand-500 group-hover:text-white dark:bg-white/5 dark:text-gray-400 [&>svg]:size-5">
                        <component :is="item.icon" />
                    </span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-medium text-ink">{{ item.title }}</span>
                        <span v-if="item.group" class="block truncate text-xs text-muted">{{ item.group }}</span>
                    </span>
                </Link>
            </div>
            <p v-else class="py-6 text-center text-sm text-muted">{{ t('No page matches «:query».', { query }) }}</p>
        </div>

        <div v-else class="space-y-6">
            <div v-if="creates.length || frequent.length" class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <section v-if="creates.length">
                    <h4 class="mb-2 flex items-center gap-1.5 text-xs font-semibold text-muted"><Plus class="size-4" />{{ t('Create new') }}</h4>
                    <div class="flex flex-wrap gap-2">
                        <Link
                            v-for="item in creates"
                            :key="item.key"
                            :href="item.href"
                            class="inline-flex h-control items-center gap-1.5 rounded-control bg-brand-50 px-3 text-[13px] font-medium text-brand-700 transition-colors hover:bg-brand-500 hover:text-white dark:bg-brand-500/15 dark:text-brand-300 dark:hover:bg-brand-500 dark:hover:text-white"
                            @click="remember(item)"
                        >
                            <Plus class="size-4" />{{ item.title }}
                        </Link>
                    </div>
                </section>

                <section v-if="frequent.length">
                    <h4 class="mb-2 flex items-center gap-1.5 text-xs font-semibold text-muted"><Bolt class="size-4" />{{ t('Used most') }}</h4>
                    <div class="flex flex-wrap gap-2">
                        <Link
                            v-for="item in frequent"
                            :key="item.key"
                            :href="item.href"
                            class="inline-flex h-control items-center gap-1.5 rounded-control border border-line px-3 text-[13px] font-medium text-gray-700 transition-colors hover:border-brand-300 hover:text-brand-700 dark:text-gray-200 dark:hover:text-brand-300 [&>svg]:size-4"
                            @click="remember(item)"
                        >
                            <component :is="item.icon" />{{ item.title }}
                        </Link>
                    </div>
                </section>
            </div>

            <!-- Every sidebar group as a block of buttons; columns so short and long groups pack together. -->
            <div class="columns-1 gap-4 sm:columns-2 xl:columns-3 2xl:columns-4">
                <section v-for="group in groups" :key="group.title" class="mb-4 break-inside-avoid rounded-xl border border-line bg-surface/40 p-3">
                    <h4 class="mb-2.5 flex items-center gap-2 text-sm font-semibold text-ink">
                        <span class="flex size-7 items-center justify-center rounded-md bg-brand-50 text-brand-600 dark:bg-brand-500/15 dark:text-brand-400 [&>svg]:size-4">
                            <component :is="group.icon" />
                        </span>
                        {{ group.title }}
                        <span class="tabular ms-auto text-xs font-normal text-muted">{{ group.items.length }}</span>
                    </h4>
                    <div class="flex flex-wrap gap-1.5">
                        <Link
                            v-for="item in group.items"
                            :key="item.key"
                            :href="item.href"
                            class="inline-flex items-center gap-1.5 rounded-md border border-line bg-card px-2.5 py-1.5 text-[13px] text-gray-700 transition-colors hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700 dark:text-gray-200 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300"
                            @click="remember(item)"
                        >
                            <Plus v-if="item.creates" class="size-3.5" />
                            {{ item.title }}
                        </Link>
                    </div>
                </section>
            </div>
        </div>
    </WidgetCard>
</template>
