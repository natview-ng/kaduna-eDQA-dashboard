import type { ScoreValue } from '@/types/score';
import type { SyncStatus } from '@/types/shell';

/** One open round's counts so far: accepted and flagged assessments, open quarantine records. */
export type OpenRoundCounts = { id: number; year: number; quarter: number; label: string; accepted: number; flagged: number; quarantined: number };

/** One source's entry in GET /api/sources and the Data sources page's `sources` prop (SourcesPayload). */
export type SourceEntry = {
    key: string;
    name: string;
    type: 'odk_central' | 'kobo';
    configured: boolean;
    /** Env keys to set (never values). */
    problems: string[];
    enabled: boolean;
    reachable: { ok: boolean; status: string; message: string | null; checked_at: string } | null;
    cursor: { last_pulled_at: string | null; last_edit_at: string | null; last_instance_id: string | null; backfill_skip: number; submission_count: number } | null;
    last_reconciled_at: string | null;
    running_run_id: number | null;
    running_reconcile_run_id: number | null;
    last_run: (PullCounters & { id: number; outcome: string | null; finished_at: string | null; parsed: number; cross_source_duplicates: number }) | null;
    status: SyncStatus;
    /** This source's own counts in each open round. */
    open_rounds: OpenRoundCounts[];
};

/** The Deleted at source tab (D-62): an assessment whose submission its source no longer returns. */
export type DeletedAssessmentRow = {
    submission_id: number;
    source: { key: string; name: string } | null;
    instance_id: string;
    source_url: string | null;
    deleted_at: string;
    assessment: { id: number; status: 'accepted' | 'flagged' | 'withdrawn' };
    facility: { id: number; code: string; name: string };
    lga: string;
    round: { id: number; year: number; quarter: number; label: string; open: boolean };
    reviewed: { at: string; by: string | null } | null;
};

/** A submission its source no longer returns (DeletionsAtSourceQuery): flagged for review, never applied (D-62). */
export type DeletionRow = {
    submission_id: number;
    source: { key: string; name: string } | null;
    instance_id: string;
    deleted_at: string;
    /** What the portal holds for it: the assessment built from it, or its quarantine record. */
    facility: { id: number; code: string; name: string } | null;
    round: RoundRef | null;
    assessment: { id: number; status: string } | null;
    quarantined_record_id: number | null;
    source_url: string | null;
    /** Marked reviewed by an administrator (D-62): who and when; null while it waits. */
    reviewed: { at: string; by: string | null } | null;
};

export type PullCounters = {
    fetched: number;
    accepted: number;
    flagged: number;
    quarantined: number;
    duplicates: number;
};

export type PullOutcomeValue = 'succeeded' | 'failed' | 'skipped_not_configured' | 'running';

/** GET /api/pulls/{run} (PullRunResource). */
export type PullRun = PullCounters & {
    run_id: number;
    /** The source's key (odk, kobo). */
    source: string | null;
    cross_source_duplicates: number;
    deletions_detected: number;
    trigger: string;
    status: PullOutcomeValue;
    started_at: string;
    finished_at: string | null;
    parsed: number;
    error: string | null;
};

/** One row of the pull history (PullHistoryQuery), every source's. */
export type PullHistoryRow = PullCounters & {
    id: number;
    source: { key: string; name: string } | null;
    started_at: string;
    trigger: 'scheduled' | 'manual' | 'webhook' | 'backfill' | 'reconcile';
    cross_source_duplicates: number;
    deletions_detected: number;
    triggered_by: string | null;
    parsed: number;
    duration: { minutes: number; seconds: number } | null;
    outcome: PullOutcomeValue;
    error: string | null;
};

/** Laravel's paginator as Inertia serialises it. */
export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
};

export type BackfillStatus = {
    /** Each configured source's last backfill and checkpoint, in config order. */
    sources: {
        key: string;
        name: string;
        run: { id: number; outcome: string | null; started_at: string; finished_at: string | null; fetched: number; accepted: number; flagged: number; quarantined: number; duplicates: number } | null;
        checkpoint: { position: number; page: number; page_size: number };
    }[];
    /** The newest backfill report: one file covers every source. */
    report: { file: string; at: string; url: string } | null;
};

/** POST /api/facility-list/export-cascade. */
export type CascadeExport = {
    filename: string;
    lgas: number;
    wards: number;
    facilities: number;
    url: string;
    expires_at: string;
};

/** The Data issues page (D-57). */
/** hard: quarantined records; soft: flagged accepted assessments; deleted: assessments deleted at source (D-62). */
export type IssueTab = 'hard' | 'soft' | 'deleted';
export type IssueState = 'open' | 'resolved' | 'rejected' | 'superseded';

export type DataIssuesFilters = {
    tab: IssueTab;
    state: IssueState;
    rule: string | null;
    lga: string | null;
    round: number | null;
    source: string | null;
};

export type RuleSummary = {
    code: string;
    severity: 'hard' | 'soft';
    name: string;
    why: string;
    open: number;
};

export type Failure = { code: string; severity: string; name: string; detail: string; field: string | null };

/** A round by id, with its label ("Q2 2026", or "July 2026" for a monthly round: D-102). */
export type RoundRef = { id: number; year: number; quarter: number; label: string };

export type CorrectableField = 'lga_ref' | 'ward_ref' | 'facility_ref' | 'raw_start' | 'raw_end' | 'round_year' | 'round_quarter';

/** DataIssueRowResource. */
export type DataIssueRow = {
    id: number;
    instance_id: string;
    submission_id: number;
    failures: Failure[];
    facility_ref: string | null;
    facility_name: string | null;
    lga_ref: string | null;
    round: RoundRef | null;
    received_at: string | null;
    status: 'open' | 'resolved';
    resolution: 'reprocessed' | 'rejected' | 'superseded' | null;
    resolution_note: string | null;
    resolved_at: string | null;
    corrections: Partial<Record<CorrectableField, string | number | null>>;
    current: Record<CorrectableField, string | number | null>;
    /** The submission's source, and a link to it there (null while its link settings are not configured). */
    source: { key: string; name: string } | null;
    source_url: string | null;
    /** DUPLICATE_ASSESSMENT: the accepted assessment it repeats, from whichever source (null for any other record, or once that assessment is gone). */
    /** The accepted assessment this record repeats (§5.8), side by side with this submission. */
    duplicate_of: {
        assessment_id: number;
        facility_id: number;
        source: { key: string; name: string } | null;
        instance_id: string;
        url: string | null;
        submitted_at?: string | null;
        assessor?: string | null;
        /** The overall each scores under the current rule version (never stored). */
        overall?: ScoreValue | null;
        this?: { submitted_at: string | null; assessor: string | null; overall: ScoreValue | null };
    } | null;
};

/** DataIssueDetailResource: the row plus what the drawer shows. */
export type DataIssueDetail = DataIssueRow & {
    parsed: Record<string, unknown>;
    payload: Record<string, unknown>;
    history: {
        id: number;
        event: string;
        at: string | null;
        by: string | null;
        reason: string | null;
        old: Record<string, unknown>;
        new: Record<string, unknown>;
    }[];
};

/** FlaggedAssessmentResource. */
export type FlaggedRow = {
    id: number;
    facility: { id: number; code: string; name: string };
    lga: { code: string; name: string } | null;
    round: RoundRef;
    assessor: string;
    started_at: string;
    flags: { code: string; name: string }[];
    source: { key: string; name: string } | null;
};

/** QuarantineResolutionResource: what a resolve or bulk resolve answers per record. */
export type Resolution = {
    quarantined_record_id: number;
    instance_id: string;
    failures: Failure[];
    record_status: 'open' | 'resolved';
    /** The submission's status after: accepted, flagged, quarantined, rejected. */
    status: string;
    assessment_id: number | null;
    rescore_round: RoundRef | null;
};

/** One round on the Rounds page: every count is the server's. */
export type RoundRow = {
    id: number;
    year: number;
    quarter: number;
    /** D-102: a quarterly round, or a monthly round with its month (1–12). */
    cadence: "quarterly" | "monthly";
    month: number | null;
    label: string;
    window_start: string;
    window_end: string;
    status: 'open' | 'closed';
    closed_at: string | null;
    /** The administrator who closed it; null while open (or closed before this was kept). */
    closed_by: string | null;
    /** The version number pinned at close (D-32); null while open. */
    rule_version: number | null;
    /** The version number its scores are read under now; null when none is published. */
    reads_rule_version: number | null;
    reopened_reason: string | null;
    assessments: { total: number; by_source: { key: string | null; name: string; count: number }[] };
    issues: { quarantine: number; deletions: number; cross_source: number };
};

/** A source that can be reconciled before a close: configured and switched on. */
export type ReconcilableSource = { key: string; name: string; running_reconcile_run_id: number | null };

/** A rescore and its progress (GET /api/rescores/{batchId}). */
export type RescoreRunData = {
    run_id: number;
    batch_id: string;
    round_id: number;
    status: 'running' | 'succeeded' | 'failed';
    assessments: { total: number; processed: number; unscorable: number };
    changed_scores: number;
};

/** Whether the facility media file is out of date (CascadeStatusQuery). */
export type CascadeStatus = { out_of_date: boolean; changed_at: string | null; exported_at: string | null };

/** One facility of the master list on the Facility list page (step 5): every count is the server's. */
export type FacilityListRow = {
    id: number;
    code: string;
    name: string;
    ward: { id: number; name: string };
    lga: { id: number; code: string; name: string };
    level: 'primary' | 'secondary' | 'tertiary';
    ownership: 'public' | 'private';
    active: boolean;
    lat: string | null;
    lng: string | null;
    /** Accepted and flagged assessments. */
    visits: number;
    /** Of them, in an open round: what deactivating would strand. */
    open_round_visits: number;
    /** An assessment holds the code, so it cannot change. */
    code_locked: boolean;
    latest: { round: string; score: import('@/types/score').ScoreValue } | null;
};

export type LgaWithWards = { id: number; code: string; name: string; wards: { id: number; name: string }[] };

export type FacilityListFilters = { q: string | null; lga: string | null; ward: number | null; level: string | null; ownership: string | null; active: string | null; page: number };

/** A scoring rule version's config (ARCHITECTURE.md §7). */
export type RuleConfigData = {
    bands: { strong: number; acceptable: number; review: number };
    item_weights: Record<string, number>;
    na_policy: string;
    choice_map: Record<string, string>;
};

/** One rule version on the Scoring rules page. */
export type RuleVersionRow = {
    id: number;
    version: number;
    status: 'draft' | 'current' | 'published';
    config: RuleConfigData;
    created_by: string | null;
    created_at: string | null;
    published_at: string | null;
    published_by: string | null;
    published_reason: string | null;
};

export type ScoredItem = { key: string; dimension: string; code: string; label: string };

type BandChange = { before: import('@/types/score').ScoreValue; after: import('@/types/score').ScoreValue };

/** One open round in the publish preview (RuleVersionPreviewAggregator): every number is the server's. */
export type RoundPreviewData = {
    round_id: number;
    year: number;
    quarter: number;
    /** "Q2 2026", or "July 2026" for a monthly round (D-102). */
    label: string;
    assessments: number;
    skipped: number;
    facilities_changing_band: ({ facility_id: number; code: string; name: string; lga_id: number } & BandChange)[];
    lgas_changing_band: ({ lga_id: number; code: string; name: string } & BandChange)[];
    facilities_changing_count: number;
    lgas_changing_count: number;
    state_overall_before: import('@/types/score').ScoreValue;
    state_overall_after: import('@/types/score').ScoreValue;
};
