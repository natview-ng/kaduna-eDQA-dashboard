import type { ScoreValue } from '@/types/score';

/**
 * Shared props for the shell, mirroring HandleInertiaRequests (`shell`) and ShareDashboardContext
 * (`filters`, `filterOptions`, `summary`, dashboard pages only).
 */
/** A source's sync state (SourceStatusAggregator); worst first: auth_failed, failed, stale, not_connected, healthy, disabled, not_configured. */
export type SyncState = 'not_configured' | 'disabled' | 'not_connected' | 'healthy' | 'stale' | 'failed' | 'auth_failed';

export type SyncStatus = {
    /** The source's key (odk, kobo) and its name as administrators see it. */
    key: string;
    name: string;
    state: SyncState;
    lastSuccessAt: string | null;
    minutesSinceSuccess: number | null;
    sinceSuccess: { value: number; unit: 'minutes' | 'hours' | 'days' } | null;
    lastFailedAt: string | null;
    lastError: string | null;
    /** The failed pull's error class, e.g. KoboUnreachable: what the bar names. */
    lastErrorClass: string | null;
    lastErrorHttpStatus: number | null;
    /** The server's own error code and message (ODK Central's JSON "code" and "message"), when it sent one. */
    lastSourceErrorCode: string | null;
    lastSourceErrorMessage: string | null;
    staleAfterMinutes: number;
};

export type ShellStatus = {
    assessments: number;
    /** Every source, worst state first. */
    sources: SyncStatus[];
    quarantined: number;
};

/** The admin pages' shared prop (HandleInertiaRequests, D-55). */
export type AdminShell = {
    /** Open quarantine records plus unreviewed deletions at source: the Data issues tab's badge (cached on the server). */
    openIssueCount: number;
    /** SECURITY.md §12: a round is open and these enabled sources have had no successful pull for `hours` (or ever). */
    staleIngestion: {
        stale: boolean;
        hours: number;
        round: { year: number; quarter: number; label: string } | null;
        sources: { key: string; name: string; lastSuccessAt: string | null }[];
    };
};

/** D-102: monthly and quarterly eDQA are independent exercises with their own rounds. */
export type Cadence = 'quarterly' | 'monthly';

/**
 * The filters in view. The Duration is a cadence and one period of it: year and quarter, or year
 * and month (1–12). The period in view is always given, chosen or defaulted to the latest round;
 * it is null only when no round of the cadence can be seen.
 */
export type Filters = {
    cadence: Cadence;
    year: number | null;
    quarter: number | null;
    month: number | null;
    lga: string | null;
    level: string | null;
    owner: string | null;
};

export type FilterKey = keyof Filters;

export type FilterOptions = {
    /** Every round the visitor can see, newest first; month is null for a quarterly round. */
    rounds: { year: number; quarter: number; month: number | null }[];
    lgas: { code: string; name: string }[];
    levels: { value: string; label: string }[];
    owners: { value: string; label: string }[];
};

export type Summary = {
    facilities: number;
    lgas: number;
    overall: ScoreValue;
};
