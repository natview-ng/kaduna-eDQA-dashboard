import type { AdminTableProps } from '@/components/AdminTable';
import { useTranslate } from '@/lib/i18n';
import type { DataIssueRow, Paginated, RoundRef } from '@/types/admin';

/**
 * The rules a bulk action would resolve ("LGA_UNKNOWN,SCORE_JUMP"), or null when bulk is not
 * allowed (D-57): every selected record must be open and fail the same set of rules, as the
 * server requires (BulkResolveQuarantine refuses mixed rule sets).
 */
export function bulkRule(rows: Pick<DataIssueRow, 'status' | 'failures'>[]): string | null {
    const rules = (row: Pick<DataIssueRow, 'failures'>) => [...new Set(row.failures.map((failure) => failure.code))].sort().join(',');
    const first = rows[0] === undefined ? '' : rules(rows[0]);
    if (first === '') {
        return null;
    }

    return rows.every((row) => row.status === 'open' && rules(row) === first) ? first : null;
}

/** A page of records as AdminTable's pager reads it. */
export function tableMeta(records: Paginated<unknown>): AdminTableProps['meta'] {
    return { page: records.current_page, lastPage: records.last_page, from: records.from ?? 0, to: records.to ?? 0, total: records.total };
}

/** The Data issues tables' pager wording. */
export function useTableLabels(): AdminTableProps['labels'] {
    const t = useTranslate();

    return {
        showing: (figures) => t('admin.issues.table.showing', figures),
        none: t('admin.issues.table.showing_none'),
        nav: t('admin.issues.table.pages'),
    };
}

/** "Q2 2026", or "No round" for a record no round could be read for. */
export function useRoundLabel(): (round: RoundRef | null) => string {
    const t = useTranslate();

    return (round) => (round === null ? t('admin.issues.table.no_round') : round.label);
}
