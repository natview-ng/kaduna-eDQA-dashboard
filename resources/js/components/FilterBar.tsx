import { useEffect, useId, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { useAnnounce } from '@/components/Announcer';
import { filterQuery } from '@/lib/filterQuery';
import { formatCount } from '@/lib/format';
import { useTranslate, useTranslationList } from '@/lib/i18n';
import type { Cadence, FilterOptions, Filters, Summary } from '@/types/shell';

export type FilterBarProps = {
    filters: Filters;
    options: FilterOptions;
    /** The page's path, without the query string. */
    path: string;
    /** Whether the URL holds any filter, so Clear filters has something to clear. */
    clearable?: boolean;
};

const CADENCES: Cadence[] = ['quarterly', 'monthly'];
const QUARTERS = [1, 2, 3, 4];
const MONTHS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
const DEBOUNCE_MS = 300;

type Round = FilterOptions['rounds'][number];

function isSummary(value: unknown): value is Summary {
    return typeof value === 'object' && value !== null && 'facilities' in value && 'overall' in value;
}

const isMonthly = (round: Round): boolean => round.month !== null;

/**
 * The global filters (ARCHITECTURE.md §9.1): native selects with visible labels.
 *
 * The Duration (D-102) is Quarterly or Monthly: the two eDQA exercises are independent and are
 * never shown together. The next select is the period, Q1–Q4 or January–December of the chosen
 * year; periods with no round are listed but cannot be chosen. There is no "all" period: changing
 * the Duration or the year opens on that cadence's latest round in it.
 *
 * A change waits 300 ms (arrow keys change a select once per press), then reloads the page's props
 * in place: the URL is replaced, scroll and focus stay where they are, and the announcer reads out
 * how many facilities and the average now in view. The options come from the server.
 */
export default function FilterBar({ filters, options, path, clearable = false }: FilterBarProps) {
    const t = useTranslate();
    const announce = useAnnounce();
    const monthNames = useTranslationList('common.months');
    const id = useId();
    const [values, setValues] = useState<Filters>(filters);
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const durationSelect = useRef<HTMLSelectElement>(null);

    // The server's resolved filters win after every visit (a cleaned URL, Clear filters): when
    // they change, the selects follow (React's "adjust state when a prop changes").
    const filtersKey = JSON.stringify(filters);
    const [seenKey, setSeenKey] = useState(filtersKey);
    if (seenKey !== filtersKey) {
        setSeenKey(filtersKey);
        setValues(filters);
    }

    useEffect(
        () => () => {
            if (timer.current !== null) {
                clearTimeout(timer.current);
            }
        },
        [],
    );

    const monthly = values.cadence === 'monthly';
    const ofCadence = options.rounds.filter((round) => isMonthly(round) === monthly);
    // The cadence's years; with none yet, every year that has a round, so the selects still open
    // and show what can be chosen once results are published.
    const cadenceYears = [...new Set(ofCadence.map((round) => round.year))];
    const years = cadenceYears.length > 0 ? cadenceYears : [...new Set(options.rounds.map((round) => round.year))];
    const shownYear = values.year ?? years[0] ?? null;
    const periodOf = (round: Round): number => (monthly ? (round.month ?? 0) : round.quarter);
    const available = new Set(ofCadence.filter((round) => round.year === shownYear).map(periodOf));

    const visit = (query: Record<string, string>) => {
        router.get(path, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onSuccess: (page) => {
                const summary = page.props.summary;
                if (!isSummary(summary)) {
                    return;
                }
                announce(
                    summary.facilities === 0
                        ? t('dashboard.filters.announce_none')
                        : t('dashboard.filters.announce', { count: formatCount(summary.facilities), average: summary.overall.display }),
                );
            },
        });
    };

    const apply = (next: Filters, query: Record<string, string> = filterQuery(next)) => {
        setValues(next);
        if (timer.current !== null) {
            clearTimeout(timer.current);
        }
        timer.current = setTimeout(() => visit(query), DEBOUNCE_MS);
    };

    const changeCadence = (cadence: Cadence) => {
        // The new cadence opens on its latest round: the period is left to the server.
        const latest = options.rounds.find((round) => isMonthly(round) === (cadence === 'monthly'));
        const next: Filters = {
            ...values,
            cadence,
            year: latest?.year ?? null,
            quarter: latest === undefined ? null : latest.quarter,
            month: latest?.month ?? null,
        };
        apply(next, filterQuery({ ...next, year: null, quarter: null, month: null }));
    };

    const changeYear = (year: number) => {
        // The cadence's latest round in that year (rounds come newest first).
        const latest = ofCadence.find((round) => round.year === year);
        apply({ ...values, year, quarter: latest?.quarter ?? null, month: latest?.month ?? null });
    };

    const changePeriod = (period: number) => {
        // A month's quarter comes from its round, never worked out here (no client-side maths).
        const round = ofCadence.find((r) => r.year === shownYear && periodOf(r) === period);
        apply(monthly ? { ...values, month: period, quarter: round?.quarter ?? null } : { ...values, quarter: period, month: null });
    };

    const change = (key: 'lga' | 'level' | 'owner', value: string) => apply({ ...values, [key]: value === '' ? null : value });

    const period = monthly ? values.month : values.quarter;
    const periodLabel = (value: number): string => (monthly ? (monthNames[value - 1] ?? String(value)) : t('dashboard.filters.quarter_option', { quarter: value }));
    // D-89: each filter is a compact field, its visible label inside the border; a set one is tinted.
    const field = (set: boolean, extra = '') => `field w-full sm:w-auto ${set ? 'field-set' : ''} ${extra}`;

    return (
        <form role="search" aria-label={t('dashboard.filters.label')} className="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto sm:flex-wrap sm:items-center sm:justify-end" onSubmit={(event) => event.preventDefault()}>
            <div className={field(monthly)}>
                <label htmlFor={`${id}-duration`}>{t('dashboard.filters.duration')}</label>
                <select id={`${id}-duration`} ref={durationSelect} value={values.cadence} onChange={(event) => changeCadence(event.target.value as Cadence)}>
                    {CADENCES.map((cadence) => (
                        <option key={cadence} value={cadence}>
                            {t(`enums.round_cadence.${cadence}`)}
                        </option>
                    ))}
                </select>
            </div>
            <div className={field(false)}>
                <label htmlFor={`${id}-year`}>{t('dashboard.filters.year')}</label>
                <select id={`${id}-year`} value={shownYear === null ? '' : String(shownYear)} onChange={(event) => changeYear(Number(event.target.value))}>
                    {years.length === 0 && <option value="">{t('dashboard.filters.no_rounds')}</option>}
                    {years.map((year) => (
                        <option key={year} value={String(year)}>
                            {year}
                        </option>
                    ))}
                </select>
            </div>
            <div className={field(false)}>
                <label htmlFor={`${id}-period`}>{monthly ? t('dashboard.filters.month') : t('dashboard.filters.quarter')}</label>
                {/* Always every quarter or month, so the list can be opened; those with no published round are greyed out. */}
                <select id={`${id}-period`} value={period === null ? '' : String(period)} onChange={(event) => changePeriod(Number(event.target.value))}>
                    {period === null && (
                        <option value="" disabled>
                            {t('dashboard.filters.no_rounds')}
                        </option>
                    )}
                    {(monthly ? MONTHS : QUARTERS).map((value) => (
                        <option key={value} value={String(value)} disabled={!available.has(value)}>
                            {available.has(value) ? periodLabel(value) : t('dashboard.filters.no_results', { period: periodLabel(value) })}
                        </option>
                    ))}
                </select>
            </div>
            <div className={field(values.lga !== null)}>
                <label htmlFor={`${id}-lga`}>{t('dashboard.filters.lga')}</label>
                <select id={`${id}-lga`} value={values.lga ?? ''} onChange={(event) => change('lga', event.target.value)}>
                    <option value="">{t('dashboard.filters.all_lgas')}</option>
                    {options.lgas.map((lga) => (
                        <option key={lga.code} value={lga.code}>
                            {lga.name}
                        </option>
                    ))}
                </select>
            </div>
            <div className={field(values.level !== null)}>
                <label htmlFor={`${id}-level`}>{t('dashboard.filters.level')}</label>
                <select id={`${id}-level`} value={values.level ?? ''} onChange={(event) => change('level', event.target.value)}>
                    <option value="">{t('dashboard.filters.all_levels')}</option>
                    {options.levels.map((level) => (
                        <option key={level.value} value={level.value}>
                            {level.label}
                        </option>
                    ))}
                </select>
            </div>
            <div className={field(values.owner !== null, 'col-span-2 sm:col-span-1')}>
                <label htmlFor={`${id}-owner`}>{t('dashboard.filters.owner')}</label>
                <select id={`${id}-owner`} value={values.owner ?? ''} onChange={(event) => change('owner', event.target.value)}>
                    <option value="">{t('dashboard.filters.all_owners')}</option>
                    {options.owners.map((owner) => (
                        <option key={owner.value} value={owner.value}>
                            {owner.label}
                        </option>
                    ))}
                </select>
            </div>
            {clearable && (
                <Link
                    href={path}
                    preserveScroll
                    preserveState
                    replace
                    className="btn btn-quiet btn-sm self-center"
                    onSuccess={() => {
                        // The link goes away with the filters: put focus somewhere useful.
                        durationSelect.current?.focus();
                        announce(t('dashboard.filters.cleared'));
                    }}
                >
                    {t('dashboard.filters.clear')}
                </Link>
            )}
        </form>
    );
}
