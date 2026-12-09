import { useTranslate } from '@/lib/i18n';

const HEIGHT = { sm: 'h-9', md: 'h-12', lg: 'h-14' } as const;

/**
 * "Supported by LAFIYA" with the UK International Development and LAFIYA logos: the footer of the
 * public site, the admin rail and the sign-in page. On the rail green the logos sit on a white
 * card, as their own colours need a white ground.
 */
export default function SupportedBy({ tone = 'light', size = 'md', className = '' }: { tone?: 'light' | 'rail'; size?: keyof typeof HEIGHT; className?: string }) {
    const t = useTranslate();
    const logos = (
        <span className="flex flex-wrap items-center gap-x-4 gap-y-2">
            <img src="/images/ukid-logo.png" alt="UK International Development" width={367} height={112} className={`${HEIGHT[size]} w-auto`} />
            <img src="/images/lafiya-logo.png" alt="LAFIYA: UK and Nigeria Partnership for a Healthier Future" width={226} height={112} className={`${HEIGHT[size]} w-auto`} />
        </span>
    );

    return (
        <div className={`flex flex-col gap-2 ${className}`}>
            <p>{t('common.shell.support')}</p>
            {tone === 'rail' ? <div className="w-fit rounded-md bg-white px-2 py-1.5">{logos}</div> : logos}
        </div>
    );
}
