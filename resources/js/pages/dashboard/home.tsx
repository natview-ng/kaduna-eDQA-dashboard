import { Deferred, Link, usePage } from '@inertiajs/react';
import EmptyState from '@/components/EmptyState';
import HomeHero from '@/components/HomeHero';
import OwnerSplit from '@/components/OwnerSplit';
import Panel from '@/components/Panel';
import Skeleton from '@/components/Skeleton';
import TrendFigure from '@/components/TrendFigure';
import WeakestList from '@/components/WeakestList';
import { filterQuery } from '@/lib/filterQuery';
import { useTranslate, useTranslationList } from '@/lib/i18n';
import type { HomeProps } from '@/types/dashboard';

/**
 * Home (ARCHITECTURE.md §9.2.1): the hero, Public vs Private, the trend over the rounds of the
 * Duration's cadence (quarters or months, D-102) and the weakest LGAs (or wards). The title,
 * filters and tabs come from PublicLayout. Every number is the server's.
 */
export default function Home({ hero, dimensions, owners, trend, weakest }: HomeProps) {
    const t = useTranslate();
    const monthNames = useTranslationList('common.months');
    const { url, props } = usePage();
    const path = url.split('?')[0] ?? url;
    const lgaCode = props.filters?.lga ?? null;
    const lgaName = props.filterOptions?.lgas.find((lga) => lga.code === lgaCode)?.name ?? null;
    const filtered = url.includes('?');
    // The Facility view for one LGA, keeping the period and the other filters in view.
    const facilitiesHref = (lga: string): string => {
        const query = new URLSearchParams(props.filters === undefined ? { lga } : filterQuery({ ...props.filters, lga })).toString();

        return `/facilities?${query}`;
    };
    // A monthly round in view (D-102): the hero says which month its figures are for.
    const month = props.filters?.cadence === 'monthly' ? (props.filters.month ?? null) : null;
    const monthInView = month === null || props.filters?.year == null ? null : `${monthNames[month - 1] ?? month} ${props.filters.year}`;

    if (hero.facilitiesVisited === 0) {
        return (
            <Panel>
                <EmptyState
                    title={t('dashboard.home.empty_title')}
                    description={t('dashboard.home.empty_description')}
                    action={
                        filtered ? (
                            <Link href={path} className="text-sm text-deep-2 underline underline-offset-2">
                                {t('dashboard.filters.clear')}
                            </Link>
                        ) : undefined
                    }
                />
            </Panel>
        );
    }

    return (
        <div className="flex flex-col">
            <HomeHero hero={hero} dimensions={dimensions} month={monthInView} />

            <h2 id="home-owners" className="mt-9 mb-3.5 flex items-center gap-4 text-md font-semibold tracking-[-0.015em] text-ink after:h-px after:flex-1 after:bg-rule-strong">
                {t('dashboard.home.owners_title')}
            </h2>
            <Panel labelledBy="home-owners" className="overflow-hidden">
                <Deferred data="owners" fallback={<Skeleton className="h-[188px] w-full" />}>
                    {owners !== undefined && <OwnerSplit split={owners} />}
                </Deferred>
            </Panel>

            <div className="mt-5 grid items-start gap-5 lg:grid-cols-[1.15fr_1fr]">
                <Panel>
                    <Deferred data="trend" fallback={<Skeleton className="h-[300px] w-full" />}>
                        {trend !== undefined && <TrendFigure trend={trend} strongAt={hero.strongAt} monthly={props.filters?.cadence === 'monthly'} />}
                    </Deferred>
                </Panel>
                <Deferred data="weakest" fallback={<Skeleton className="h-[300px] w-full" />}>
                    {weakest !== undefined && <WeakestList weakest={weakest} lgaName={lgaName} facilitiesHref={facilitiesHref} />}
                </Deferred>
            </div>
        </div>
    );
}

