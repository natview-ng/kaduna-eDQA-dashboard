import { useTranslate } from '@/lib/i18n';

const HEIGHT = { sm: 'h-8', md: 'h-11', lg: 'h-12' } as const;

/**
 * "Supported by LAFIYA" with the UK International Development and LAFIYA logos, on a transparent
 * ground: the footer of the public site (light), the admin rail and the sign-in page (the rail
 * green, where the logos' navy lettering is white: the -dark files).
 */
export default function SupportedBy({ tone = 'light', size = 'md', className = '' }: { tone?: 'light' | 'rail'; size?: keyof typeof HEIGHT; className?: string }) {
    const t = useTranslate();
    const suffix = tone === 'rail' ? '-dark' : '';

    return (
        <div className={`flex flex-col gap-2.5 ${className}`}>
            <p>{t('common.shell.support')}</p>
            <span className="flex flex-wrap items-center gap-x-5 gap-y-3">
                <img src={`/images/ukid-logo${suffix}.png`} alt="UK International Development" width={414} height={112} className={`${HEIGHT[size]} w-auto`} />
                <img src={`/images/lafiya-logo${suffix}.png`} alt="LAFIYA: UK and Nigeria Partnership for a Healthier Future" width={245} height={112} className={`${HEIGHT[size]} w-auto`} />
            </span>
        </div>
    );
}
