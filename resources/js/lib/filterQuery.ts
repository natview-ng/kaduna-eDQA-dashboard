import type { Filters } from '@/types/shell';

/**
 * The query string for a set of filters, as the server's ReportFilter::toQuery writes it (D-102):
 * cadence only when Monthly, the quarter for a quarterly period and the month for a monthly one,
 * and nothing that is not set. Pages that change one filter in place (the LGA tiles) use it, so
 * their links match the filter bar's and the server never has to clean them.
 */
export function filterQuery(filters: Filters): Record<string, string> {
    const monthly = filters.cadence === 'monthly';
    const entries: [string, number | string | null][] = [
        ['cadence', monthly ? 'monthly' : null],
        ['year', filters.year],
        [monthly ? 'month' : 'quarter', monthly ? filters.month : filters.quarter],
        ['lga', filters.lga],
        ['level', filters.level],
        ['owner', filters.owner],
    ];

    return Object.fromEntries(entries.flatMap(([key, value]) => (value === null ? [] : [[key, String(value)]])));
}
