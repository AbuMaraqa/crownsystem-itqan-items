<script setup lang="ts">
import StatCard from '@/Components/dashboard/StatCard.vue';
import { Package, ShoppingCart, Store, UserRound, UsersRound } from '@/lib/icons';

import type { Metric } from './types';

defineProps<{ metrics: Metric[] }>();

const icons = { users: UsersRound, clients: UserRound, products: Package, orders: ShoppingCart, branches: Store };
const tones = { users: 'brand', clients: 'info', products: 'warning', orders: 'success', branches: 'brand' } as const;
</script>

<template>
    <div class="grid grid-cols-2 gap-4 md:grid-cols-3 md:gap-6 xl:grid-cols-5">
        <StatCard v-for="metric in metrics" :key="metric.key" :label="metric.title" :value="metric.value.toLocaleString('en')" :tone="tones[metric.key]">
            <template #icon><component :is="icons[metric.key]" /></template>
        </StatCard>
    </div>
</template>
