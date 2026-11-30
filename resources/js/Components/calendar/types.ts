/** A kind of date on the system calendar, with its colors and the source it belongs to. */
export interface CalendarType {
    key: string;
    label: string;
    color: string;
    tint: string;
    /** The source title ("Sales Orders"): the filter chips are grouped by it. */
    group: string;
}

/** Null without the permission or without any source the user may see (CalendarService::payloadFor). */
export interface CalendarPayload {
    /** JSON events for a date range (?start=&end=). */
    url: string;
    /** The calendar page. */
    page: string;
    types: CalendarType[];
}

export interface CalendarEvent {
    id: string;
    type: string;
    /** Y-m-d */
    date: string;
    title: string;
    reference: string;
    label: string;
    party: string | null;
    url: string | null;
}
