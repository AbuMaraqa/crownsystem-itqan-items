<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { defineAsyncComponent } from 'vue';

import CalendarFilters from '@/Components/calendar/CalendarFilters.vue';
import type { CalendarPayload } from '@/Components/calendar/types';
import UpcomingEvents from '@/Components/calendar/UpcomingEvents.vue';
import Button from '@/Components/ui/Button.vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { t } from '@/lib/i18n';
import { ArrowRightUp } from '@/lib/icons';

import AlertCards from './parts/AlertCards.vue';
import MetricsGrid from './parts/MetricsGrid.vue';
import NewUsersChart from './parts/NewUsersChart.vue';
import OrdersByStatusChart from './parts/OrdersByStatusChart.vue';
import OrdersPerMonthChart from './parts/OrdersPerMonthChart.vue';
import QuickAccess from './parts/QuickAccess.vue';
import RecentOrdersTable from './parts/RecentOrdersTable.vue';
import type { Alert, LabelledSeries, Metric, MonthlySeries, RecentOrders } from './parts/types';
import UsersByRoleChart from './parts/UsersByRoleChart.vue';
import WelcomeBanner from './parts/WelcomeBanner.vue';
import WidgetCard from './parts/WidgetCard.vue';

// FullCalendar is heavy: loaded only for those who see the calendar.
const EventCalendar = defineAsyncComponent(() => import('@/Components/calendar/EventCalendar.vue'));

defineOptions({ layout: AdminLayout });

/** A widget the user has no permission for is null; quick access comes from the sidebar (shared prop). */
defineProps<{
    metrics: Metric[];
    ordersPerMonth: MonthlySeries | null;
    usersByRole: LabelledSeries | null;
    newUsersPerMonth: MonthlySeries | null;
    ordersByStatus: LabelledSeries | null;
    recentOrders: RecentOrders | null;
    /** What needs attention now; each only with its permission. */
    alerts: Alert[];
    calendar: CalendarPayload | null;
}>();
</script>

<template>
    <Head :title="t('Home')" />

    <div class="space-y-4 md:space-y-6">
        <WelcomeBanner :calendar-url="calendar?.page ?? null" />

        <AlertCards v-if="alerts.length" :alerts="alerts" />

        <MetricsGrid v-if="metrics.length" :metrics="metrics" />

        <QuickAccess />

        <div v-if="calendar" class="grid grid-cols-12 gap-4 md:gap-6">
            <div class="col-span-12 xl:col-span-8">
                <WidgetCard :title="t('Calendar')" :description="t('Deliveries, due dates, cheques and production, by day.')">
                    <template #actions>
                        <Button :href="calendar.page" size="sm" variant="ghost">{{ t('Open the calendar') }}<ArrowRightUp class="rtl:-scale-x-100" /></Button>
                    </template>
                    <div class="space-y-4">
                        <CalendarFilters :types="calendar.types" flat />
                        <EventCalendar :calendar="calendar" compact />
                    </div>
                </WidgetCard>
            </div>
            <div class="col-span-12 xl:col-span-4">
                <WidgetCard :title="t('Coming 7 days')">
                    <UpcomingEvents :calendar="calendar" :days="7" :limit="10" />
                </WidgetCard>
            </div>
        </div>

        <div v-if="ordersPerMonth || usersByRole" class="grid grid-cols-12 gap-4 md:gap-6">
            <div v-if="ordersPerMonth" class="col-span-12" :class="{ 'xl:col-span-8': usersByRole }">
                <OrdersPerMonthChart :chart="ordersPerMonth" />
            </div>
            <div v-if="usersByRole" class="col-span-12" :class="{ 'xl:col-span-4': ordersPerMonth }">
                <UsersByRoleChart :chart="usersByRole" />
            </div>
        </div>

        <NewUsersChart v-if="newUsersPerMonth" :chart="newUsersPerMonth" />

        <div v-if="ordersByStatus || recentOrders" class="grid grid-cols-12 gap-4 md:gap-6">
            <div v-if="ordersByStatus" class="col-span-12" :class="{ 'xl:col-span-5': recentOrders }">
                <OrdersByStatusChart :chart="ordersByStatus" />
            </div>
            <div v-if="recentOrders" class="col-span-12" :class="{ 'xl:col-span-7': ordersByStatus }">
                <RecentOrdersTable :orders="recentOrders" />
            </div>
        </div>
    </div>
</template>
