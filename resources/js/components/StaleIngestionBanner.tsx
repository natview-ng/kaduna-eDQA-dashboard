import { Link } from '@inertiajs/react';
import StateMark from '@/components/StateMark';
import { formatDateTime } from '@/lib/format';
import { useTranslate, useTranslationList } from '@/lib/i18n';
import type { AdminShell } from '@/types/shell';

export type StaleIngestionBannerProps = {
    stale: AdminShell['staleIngestion'];
};

/**
 * SECURITY.md §12 on every admin page: a round is open and an enabled source (ODK Central or
 * KoboToolbox) has had no successful pull for a day, or ever. It names each such source and links
 * to the Data sources page; the shape and the words carry it, not the colour alone. Nothing
 * renders while ingestion is current.
 */
export default function StaleIngestionBanner({ stale }: StaleIngestionBannerProps) {
    const t = useTranslate();
    const months = useTranslationList('common.months_short');
    if (!stale.stale || stale.round === null) {
        return null;
    }
    const when = (value: string) => (months.length === 12 ? formatDateTime(value, months) : value);

    return (
        <section aria-labelledby="stale-ingestion-title" className="notice notice-warn mb-6 px-4 py-3.5 text-warn forced-colors:border-[CanvasText]">
            <h2 id="stale-ingestion-title" className="flex items-center gap-2 text-base font-semibold">
                <StateMark mark="▲" className="text-warn-fill" />
                {t('admin.stale.title', { hours: stale.hours })}
            </h2>
            <p className="mt-1 text-sm text-ink">{t('admin.stale.lead', { round: stale.round.label })}</p>
            <ul className="mt-1.5 flex flex-col gap-0.5 text-sm text-ink">
                {stale.sources.map((source) => (
                    <li key={source.key}>
                        {source.lastSuccessAt === null
                            ? t('admin.stale.source_never', { source: source.name })
                            : t('admin.stale.source', { source: source.name, time: when(source.lastSuccessAt) })}
                    </li>
                ))}
            </ul>
            <p className="mt-1.5 text-sm">
                <Link href="/admin/sources" className="font-medium text-deep underline">
                    {t('admin.stale.link')}
                </Link>
            </p>
        </section>
    );
}
