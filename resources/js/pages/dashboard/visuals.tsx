import { Deferred, router, usePage } from '@inertiajs/react';
import { useId } from 'react';
import { useAnnounce } from '@/components/Announcer';
import Panel from '@/components/Panel';
import PanelHeader from '@/components/PanelHeader';
import RankedBars from '@/components/RankedBars';
import ScoreGroupFigure from '@/components/ScoreGroupFigure';
import ScoreTag from '@/components/ScoreTag';
import SegmentedControl from '@/components/SegmentedControl';
import Skeleton from '@/components/Skeleton';
import { useTranslate } from '@/lib/i18n';
import { sortRows } from '@/lib/sortRows';
import type { LgaRow, OwnerView, TrendPoint, VisualsProps } from '@/types/dashboard';

const VIEWS: OwnerView[] = ['all', 'public', 'private'];
const MEASURES = ['overall', 'availability', 'consistency', 'validity'] as const;

/**
 * Visuals (ARCHITECTURE.md §9.2.5): an Overall / Public / Private view (?owner_view=, apart from
 * the global owner filter, and locked to it while that filter is set), every round of the
 * Duration's cadence with its three dimensions and overall (every quarter, or every month: D-102,
 * never both), and the four LGA rankings for the period in view. Both blocks are deferred, so the
 * page paints before the charts; changing the view reloads only them.
 */
export default function Visuals({ ownerView, series, lgas }: VisualsProps) {
    const t = useTranslate();
    const announce = useAnnounce();
    const { url, props } = usePage();
    const lockedId = useId();
    const monthly = props.filters?.cadence === 'monthly';
    const [path, search = ''] = url.split('?');
    const locked = ownerView.locked !== null;

    const changeView = (view: OwnerView) => {
        const query = new URLSearchParams(search);
        if (view === 'all') {
            query.delete('owner_view');
        } else {
            query.set('owner_view', view);
        }
        router.get(path ?? url, Object.fromEntries(query), {
            only: ['ownerView', 'series', 'lgas'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onSuccess: () => announce(t('dashboard.visuals.announce', { view: t(`dashboard.visuals.views.${view}`) })),
        });
    };

    const ranksTitle = ownerView.value === 'all' ? t('dashboard.visuals.ranks_title') : t('dashboard.visuals.ranks_title_owner', { owner: t(`dashboard.visuals.owners.${ownerView.value}`) });

    return (
        <div className="flex flex-col gap-5">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <SegmentedControl
                    label={t('dashboard.visuals.view')}
                    value={ownerView.value}
                    onChange={changeView}
                    disabled={locked}
                    {...(locked ? { describedBy: lockedId } : {})}
                    options={VIEWS.map((view) => ({ value: view, label: t(`dashboard.visuals.views.${view}`) }))}
                />
                {ownerView.locked !== null && (
                    <p id={lockedId} className="max-w-[70ch] text-xs text-ink-2">
                        {t('dashboard.visuals.locked', { owner: t(`dashboard.visuals.views.${ownerView.locked}`) })}
                    </p>
                )}
            </div>

            <Panel labelledBy="visuals-series">
                <h2 id="visuals-series" className="sr-only">
                    {t(monthly ? 'dashboard.visuals.months_series_title' : 'dashboard.visuals.quarters_title')}
                </h2>
                <Deferred data="series" fallback={<Skeleton className="m-5 h-[300px]" />}>
                    {series !== undefined && <SeriesFigure series={series} monthly={monthly} />}
                </Deferred>
            </Panel>

            <Panel labelledBy="visuals-ranks">
                <PanelHeader id="visuals-ranks" title={ranksTitle} description={t('dashboard.visuals.ranks_description')} />
                <Deferred data="lgas" fallback={<Skeleton className="m-5 h-[600px]" />}>
                    {lgas !== undefined && <Rankings lgas={lgas} />}
                </Deferred>
            </Panel>
        </div>
    );
}

/** Every round of the cadence: one group of bars per quarter or month, oldest first. */
function SeriesFigure({ series, monthly }: { series: TrendPoint[]; monthly: boolean }) {
    const t = useTranslate();

    return (
        <ScoreGroupFigure
            title={t(monthly ? 'dashboard.visuals.months_series_title' : 'dashboard.visuals.quarters_title')}
            description={series.length === 0 ? t('dashboard.visuals.no_quarters') : t(monthly ? 'dashboard.visuals.months_series_description' : 'dashboard.visuals.quarters_description')}
            rowHeader={t(monthly ? 'dashboard.visuals.month' : 'dashboard.visuals.quarter')}
            rows={series.map((point) => ({ ...point, key: point.roundId }))}
        />
    );
}

function Rankings({ lgas }: { lgas: LgaRow[] }) {
    const t = useTranslate();
    const name = (measure: (typeof MEASURES)[number]) => (measure === 'overall' ? t('dashboard.visuals.overall') : t(`enums.dimension.${measure}`));

    return (
        <div className="grid grid-cols-1 gap-x-4.5 lg:grid-cols-2">
            {MEASURES.map((measure) => (
                <section key={measure} aria-labelledby={`rank-${measure}`} className="min-w-0 pt-3">
                    <h3 id={`rank-${measure}`} className="px-5 text-sm font-semibold">
                        {name(measure)}
                    </h3>
                    <RankedBars
                        label={t('dashboard.visuals.rank_list', { measure: name(measure) })}
                        empty={t('dashboard.visuals.ranks_none')}
                        max={100}
                        // Highest first, no data last (lib/sortRows only compares).
                        items={sortRows(lgas, (lga) => lga[measure].value, 'desc').map((lga) => ({
                            key: lga.lgaId,
                            label: lga.name,
                            value: lga[measure].value,
                            tone: lga[measure].band,
                            detail: <ScoreTag score={lga[measure]} />,
                        }))}
                    />
                </section>
            ))}
        </div>
    );
}
