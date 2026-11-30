export interface Metric {
    key: 'users' | 'clients' | 'products' | 'orders' | 'branches';
    title: string;
    value: number;
}

export interface MonthlySeries {
    categories: string[];
    data: number[];
}

export interface LabelledSeries {
    labels: string[];
    data: number[];
}

export interface RecentOrder {
    id: number;
    order_number: string;
    customer: string | null;
    total: string;
    status: string | null;
    tone: 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';
    date: string | null;
    url: string | null;
}

export interface RecentOrders {
    url: string | null;
    rows: RecentOrder[];
}

/** Something that needs attention now (DashboardService::alerts). */
export interface Alert {
    key: 'pending_orders' | 'low_stock';
    title: string;
    value: number;
    /** The list that shows them; null while the page is not available. */
    url: string | null;
}

