import { act, fireEvent, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FilterBar from '@/components/FilterBar';
import SyncStatusBar from '@/components/SyncStatusBar';
import { axeCheck, renderUi, testTranslations } from '@/test/render';
import type { FilterOptions, Filters, ShellStatus, SyncStatus } from '@/types/shell';

const routerGet = vi.fn();

vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@inertiajs/react')>();

    return { ...actual, router: { ...actual.router, get: (...args: unknown[]) => routerGet(...args) } };
});

const translations = {
    ...testTranslations,
    // The per-source status bar is the admin layout's (admin.sync).
    admin: {
        sync: {
            label: 'Data sources',
            not_configured: ':source is not configured',
            disabled: ':source is switched off',
            not_connected: ':source: no pull has finished yet',
            healthy: ':source: last pull :minutes min ago',
            stale: ':source: last successful pull :minutes min ago, more than :limit minutes',
            failed: ':source: last pull failed at :time (:error); last success :success',
            failed_no_error: ':source: last pull failed at :time; last success :success',
            auth_failed: ":source refused the portal's credentials at :time; it is not pulling until they are fixed. Last success :success",
            never_succeeded: 'never',
            counts: ':assessments assessments · :quarantined in quarantine',
            none: 'No data source is set up.',
        },
    },
    enums: { round_cadence: { quarterly: 'Quarterly', monthly: 'Monthly' } },
    dashboard: {
        filters: {
            label: 'Filters', year: 'Year', quarter: 'Quarter', month: 'Month', lga: 'LGA', level: 'Level', owner: 'Owner',
            all_lgas: 'All LGAs', all_levels: 'All levels', all_owners: 'Public and private',
            quarter_option: 'Q:quarter', clear: 'Clear filters', duration: 'Duration', no_rounds: 'No results yet', no_results: ':period (no results yet)',
            cleared: 'Filters cleared.', announce: 'Showing :count facilities. Average :average.', announce_none: 'No facilities match these filters.',
        },
    },
};

const source = (overrides: Partial<SyncStatus> = {}): SyncStatus => ({
    key: 'odk',
    name: 'ODK Central',
    state: 'healthy',
    lastSuccessAt: null,
    minutesSinceSuccess: 4,
    sinceSuccess: null,
    lastFailedAt: null,
    lastError: null,
    lastErrorClass: null,
    lastErrorHttpStatus: null,
    lastSourceErrorCode: null,
    lastSourceErrorMessage: null,
    staleAfterMinutes: 30,
    ...overrides,
});

const shell = (...sources: SyncStatus[]): ShellStatus => ({ assessments: 2184, quarantined: 12, sources });

describe('SyncStatusBar', () => {
    it.each([
        [{ state: 'not_configured', minutesSinceSuccess: null }, 'ODK Central is not configured'],
        [{ state: 'disabled', minutesSinceSuccess: null }, 'ODK Central is switched off'],
        [{ state: 'not_connected', minutesSinceSuccess: null }, 'ODK Central: no pull has finished yet'],
        [{ state: 'healthy' }, 'ODK Central: last pull 4 min ago'],
        [{ state: 'stale', minutesSinceSuccess: 45 }, 'ODK Central: last successful pull 45 min ago, more than 30 minutes'],
        [
            { state: 'failed', lastFailedAt: '2026-10-15T08:05:00Z', lastSuccessAt: '2026-10-15T07:40:00Z', lastError: 'OdkUnreachable: ODK Central could not be reached', lastErrorClass: 'OdkUnreachable' },
            'ODK Central: last pull failed at 15 Oct 2026, 09:05 WAT (OdkUnreachable); last success 15 Oct 2026, 08:40 WAT',
        ],
        [{ state: 'failed', lastFailedAt: '2026-10-15T08:05:00Z', minutesSinceSuccess: null }, 'ODK Central: last pull failed at 15 Oct 2026, 09:05 WAT; last success never'],
        [
            { state: 'auth_failed', lastFailedAt: '2026-10-15T08:05:00Z', lastErrorClass: 'OdkAuthFailed' },
            "ODK Central refused the portal's credentials at 15 Oct 2026, 09:05 WAT; it is not pulling until they are fixed. Last success never",
        ],
    ] as const)('says the %o state in words, as a status, with the counts', async (overrides, text) => {
        const { container } = renderUi(<SyncStatusBar status={shell(source(overrides))} />, translations);

        const bar = screen.getByRole('status', { name: 'Data sources' });
        expect(bar.textContent).toContain(text);
        expect(bar.textContent).toContain('2,184 assessments · 12 in quarantine');
        expect(await axeCheck(container)).toHaveNoViolations();
    });

    it('names every source in the order given (worst first); the bar stays neutral and each mark takes its state (D-89)', () => {
        renderUi(
            <SyncStatusBar status={shell(source({ key: 'kobo', name: 'KoboToolbox', state: 'auth_failed', lastFailedAt: '2026-10-15T08:05:00Z' }), source({ state: 'healthy' }))} />,
            translations,
        );

        const bar = screen.getByRole('status');
        const text = bar.textContent ?? '';
        expect(text.indexOf('KoboToolbox refused')).toBeGreaterThanOrEqual(0);
        expect(text.indexOf('KoboToolbox refused')).toBeLessThan(text.indexOf('ODK Central: last pull 4 min ago'));
        expect(bar.className).not.toMatch(/bg-bad/);
        const marks = [...bar.querySelectorAll('svg')].map((mark) => mark.getAttribute('class') ?? '');
        expect(marks[0]).toMatch(/text-bad/);
        expect(marks[1]).toMatch(/text-ok/);
    });

    it.each(['not_configured', 'disabled', 'not_connected'] as const)('shows %s in the neutral style, not as a failure or a warning', (state) => {
        renderUi(<SyncStatusBar status={shell(source({ state, minutesSinceSuccess: null }), source({ key: 'kobo', name: 'KoboToolbox', state: 'not_configured' }))} />, translations);

        expect(screen.getByRole('status').className).not.toMatch(/text-(bad|warn)/);
    });

    it('says so when there is no source at all', () => {
        renderUi(<SyncStatusBar status={shell()} />, translations);

        expect(screen.getByRole('status').textContent).toContain('No data source is set up.');
    });
});

describe('FilterBar', () => {
    // Newest first, as the server lists them: quarterly rounds have no month (D-102).
    const options: FilterOptions = {
        rounds: [
            { year: 2026, quarter: 2, month: null },
            { year: 2026, quarter: 2, month: 5 },
            { year: 2026, quarter: 2, month: 4 },
            { year: 2026, quarter: 1, month: null },
            { year: 2025, quarter: 4, month: null },
        ],
        lgas: [{ code: 'KDN', name: 'Kaduna North' }, { code: 'ZAR', name: 'Zaria' }],
        levels: [{ value: 'primary', label: 'Primary' }],
        owners: [{ value: 'public', label: 'Public' }, { value: 'private', label: 'Private' }],
    };
    const q2: Filters = { cadence: 'quarterly', year: 2026, quarter: 2, month: null, lga: null, level: null, owner: null };
    const may: Filters = { ...q2, cadence: 'monthly', month: 5 };

    const settle = () =>
        act(() => {
            vi.advanceTimersByTime(300);
        });

    beforeEach(() => {
        routerGet.mockClear();
        vi.useFakeTimers();
    });
    afterEach(() => {
        vi.useRealTimers();
    });

    it('labels every select and has no axe violations', async () => {
        vi.useRealTimers();
        const { container } = renderUi(<FilterBar filters={q2} options={options} path="/dashboard/home" />, translations);

        const form = screen.getByRole('search', { name: 'Filters' });
        for (const label of ['Duration', 'Year', 'Quarter', 'LGA', 'Level', 'Owner']) {
            expect(within(form).getByLabelText(label).tagName).toBe('SELECT');
        }
        expect(await axeCheck(container)).toHaveNoViolations();
    });

    it('offers Quarterly and Monthly, and no "all" period', () => {
        renderUi(<FilterBar filters={q2} options={options} path="/dashboard/home" />, translations);

        expect(within(screen.getByLabelText('Duration')).getAllByRole('option').map((o) => o.textContent)).toEqual(['Quarterly', 'Monthly']);
        expect(within(screen.getByLabelText('Year')).getAllByRole('option').map((o) => o.textContent)).toEqual(['2026', '2025']);
    });

    it('lists Q1 to Q4 for Quarterly, the ones with no round shown but not choosable', () => {
        renderUi(<FilterBar filters={q2} options={options} path="/dashboard/home" />, translations);

        const quarters = within(screen.getByLabelText('Quarter')).getAllByRole('option') as HTMLOptionElement[];
        expect(quarters.map((o) => o.textContent)).toEqual(['Q1', 'Q2', 'Q3 (no results yet)', 'Q4 (no results yet)']);
        expect(quarters.map((o) => o.disabled)).toEqual([false, false, true, true]);
        expect((screen.getByLabelText('Quarter') as HTMLSelectElement).value).toBe('2');
    });

    it('lists January to December for Monthly, only the months with a monthly round choosable', () => {
        renderUi(<FilterBar filters={may} options={options} path="/dashboard/home" />, translations);

        const months = within(screen.getByLabelText('Month')).getAllByRole('option') as HTMLOptionElement[];
        expect(months).toHaveLength(12);
        expect(months[0]?.textContent).toBe('January (no results yet)');
        expect(months.filter((o) => !o.disabled).map((o) => o.textContent)).toEqual(['April', 'May']);
        expect((screen.getByLabelText('Month') as HTMLSelectElement).value).toBe('5');
        // The monthly exercise has no 2025 round: only 2026 is offered.
        expect(within(screen.getByLabelText('Year')).getAllByRole('option').map((o) => o.textContent)).toEqual(['2026']);
    });

    it('switches to Monthly on its latest month, leaving the period to the server', () => {
        renderUi(<FilterBar filters={{ ...q2, lga: 'ZAR' }} options={options} path="/dashboard/home" />, translations);

        fireEvent.change(screen.getByLabelText('Duration'), { target: { value: 'monthly' } });
        settle();

        expect(routerGet).toHaveBeenLastCalledWith('/dashboard/home', { cadence: 'monthly', lga: 'ZAR' }, expect.anything());
        expect((screen.getByLabelText('Month') as HTMLSelectElement).value).toBe('5');
    });

    it('sends a quarter as year and quarter, and a month as cadence, year and month', () => {
        const { unmount } = renderUi(<FilterBar filters={q2} options={options} path="/dashboard/home" />, translations);
        fireEvent.change(screen.getByLabelText('Quarter'), { target: { value: '1' } });
        settle();
        expect(routerGet).toHaveBeenLastCalledWith('/dashboard/home', { year: '2026', quarter: '1' }, expect.anything());
        unmount();

        renderUi(<FilterBar filters={may} options={options} path="/dashboard/home" />, translations);
        fireEvent.change(screen.getByLabelText('Month'), { target: { value: '4' } });
        settle();
        expect(routerGet).toHaveBeenLastCalledWith('/dashboard/home', { cadence: 'monthly', year: '2026', month: '4' }, expect.anything());
    });

    it('opens a new year on its latest round of the cadence', () => {
        renderUi(<FilterBar filters={q2} options={options} path="/dashboard/home" />, translations);

        fireEvent.change(screen.getByLabelText('Year'), { target: { value: '2025' } });
        settle();

        expect(routerGet).toHaveBeenLastCalledWith('/dashboard/home', { year: '2025', quarter: '4' }, expect.anything());
    });

    it('waits 300 ms, then reloads in place with the new query, keeping state, scroll and history', () => {
        renderUi(<FilterBar filters={q2} options={options} path="/dashboard/lga" />, translations);

        fireEvent.change(screen.getByLabelText('LGA'), { target: { value: 'ZAR' } });
        fireEvent.change(screen.getByLabelText('Level'), { target: { value: 'primary' } });
        act(() => {
            vi.advanceTimersByTime(299);
        });
        expect(routerGet).not.toHaveBeenCalled();

        act(() => {
            vi.advanceTimersByTime(1);
        });
        expect(routerGet).toHaveBeenCalledTimes(1);
        expect(routerGet).toHaveBeenCalledWith('/dashboard/lga', { year: '2026', quarter: '2', lga: 'ZAR', level: 'primary' }, expect.objectContaining({ preserveState: true, preserveScroll: true, replace: true }));
    });

    it('still lists January to December when Monthly has no round yet, greyed out, with the years that have rounds', () => {
        renderUi(<FilterBar filters={{ ...q2, cadence: 'monthly', year: null, quarter: null }} options={{ ...options, rounds: [{ year: 2026, quarter: 2, month: null }] }} path="/dashboard/home" />, translations);

        const month = screen.getByLabelText('Month') as HTMLSelectElement;
        expect(month.disabled).toBe(false);
        const months = within(month).getAllByRole('option') as HTMLOptionElement[];
        expect(months.map((o) => o.textContent)).toEqual(['No results yet', ...['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'].map((m) => `${m} (no results yet)`)]);
        expect(months.every((o) => o.disabled)).toBe(true);
        expect((screen.getByLabelText('Year') as HTMLSelectElement).disabled).toBe(false);
        expect(within(screen.getByLabelText('Year')).getAllByRole('option').map((o) => o.textContent)).toEqual(['2026']);
    });

    it('has no Clear filters link when the URL holds no filter', () => {
        renderUi(<FilterBar filters={q2} options={options} path="/dashboard/home" />, translations);

        expect(screen.queryByRole('link', { name: 'Clear filters' })).toBeNull();
    });

    it('offers Clear filters, to the bare page, when the URL holds a filter', () => {
        renderUi(<FilterBar filters={{ ...q2, owner: 'private' }} options={options} path="/dashboard/home" clearable />, translations);

        expect(screen.getByRole('link', { name: 'Clear filters' }).getAttribute('href')).toBe('/dashboard/home');
    });
});
