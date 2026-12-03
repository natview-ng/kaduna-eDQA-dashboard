import { useId, useState, type FormEvent } from 'react';
import FacilityPicker from '@/components/FacilityPicker';
import Labelled from '@/components/Labelled';
import { formatCount } from '@/lib/format';
import { useTranslate } from '@/lib/i18n';
import type { CorrectableField } from '@/types/admin';

export type IssueBulkBarProps = {
    /** How many records are ticked. */
    count: number;
    /** Whether every ticked record fails the same rules (bulkRule): otherwise bulk is off. */
    allowed: boolean;
    lgas: { code: string; name: string }[];
    onReject: () => void;
    /** The values set, the same on every ticked record; numbers for the round fields. */
    onCorrect: (corrections: Partial<Record<CorrectableField, string | number | null>>) => void;
    onClear: () => void;
};

const EMPTY = { lga_ref: '', facility_ref: '', ward_ref: '', round_year: '', round_quarter: '' };

/**
 * The Data issues page's bulk bar (D-57): reject every ticked record, or correct them all at once.
 * The correction sets any of the LGA (one of the 23), the facility (picked from that LGA's list,
 * which fills its ward), the ward, and the reviewed year and quarter; a field left empty keeps
 * what each submission sent. Visit times stay per record. One reason, then every record is
 * corrected and goes through every rule again (BulkResolveQuarantine).
 */
export default function IssueBulkBar({ count, allowed, lgas, onReject, onCorrect, onClear }: IssueBulkBarProps) {
    const t = useTranslate();
    const ids = { title: useId(), mixed: useId(), lga: useId(), ward: useId(), year: useId(), quarter: useId() };
    const [values, setValues] = useState(EMPTY);
    const [nothing, setNothing] = useState(false);
    const set = (changes: Partial<typeof EMPTY>) => {
        setNothing(false);
        setValues((previous) => ({ ...previous, ...changes }));
    };
    const control = 'control min-h-11';
    const button = 'btn btn-secondary min-h-11';
    const describedBy = allowed ? undefined : ids.mixed;
    const keep = t('admin.issues.bulk.keep');
    const field = (name: CorrectableField) => t(`admin.issues.correct.fields.${name}`);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const corrections: Partial<Record<CorrectableField, string | number | null>> = {};
        (Object.keys(values) as (keyof typeof EMPTY)[]).forEach((name) => {
            const value = values[name].trim();
            if (value !== '') {
                corrections[name] = name === 'round_year' || name === 'round_quarter' ? Number(value) : value;
            }
        });
        if (Object.keys(corrections).length === 0) {
            setNothing(true);

            return;
        }
        onCorrect(corrections);
    };

    return (
        <div role="group" aria-label={t('admin.issues.bulk.label')} className="mx-5 mb-3 flex flex-col gap-3 rounded-md border border-rule bg-paper px-3 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-3">
                <p className="font-medium">{t('admin.issues.bulk.selected', { count: formatCount(count) })}</p>
                {!allowed && (
                    <p id={ids.mixed} className="text-bad">
                        {t('admin.issues.bulk.mixed')}
                    </p>
                )}
                <button type="button" className={button} disabled={!allowed} aria-describedby={describedBy} onClick={onReject}>
                    {t('admin.issues.bulk.reject')}
                </button>
                <button type="button" className={button} onClick={onClear}>
                    {t('admin.issues.bulk.clear')}
                </button>
            </div>

            <form onSubmit={submit} aria-labelledby={ids.title} className="flex flex-col gap-3 border-t border-rule pt-3" noValidate>
                <div>
                    <h3 id={ids.title} className="text-sm font-medium">
                        {t('admin.issues.bulk.correct_title')}
                    </h3>
                    <p className="text-xs text-ink-2">{t('admin.issues.bulk.correct_intro')}</p>
                </div>
                <div className="grid gap-3 rail:grid-cols-2">
                    <Labelled id={ids.lga} label={field('lga_ref')}>
                        <select id={ids.lga} className={control} value={values.lga_ref} disabled={!allowed} onChange={(event) => set({ lga_ref: event.target.value, facility_ref: '' })}>
                            <option value="">{keep}</option>
                            {lgas.map((lga) => (
                                <option key={lga.code} value={lga.code}>
                                    {lga.name}
                                </option>
                            ))}
                        </select>
                    </Labelled>
                    <Labelled id={ids.ward} label={field('ward_ref')}>
                        <input id={ids.ward} className={control} value={values.ward_ref} disabled={!allowed} placeholder={keep} onChange={(event) => set({ ward_ref: event.target.value })} />
                    </Labelled>
                    <fieldset className="flex flex-col gap-1 rail:col-span-2">
                        <legend className="mb-1 text-sm font-medium">{field('facility_ref')}</legend>
                        <FacilityPicker
                            lga={values.lga_ref}
                            value={values.facility_ref}
                            keep={{ value: '', label: keep }}
                            disabled={!allowed}
                            onChange={(code, facility) => set({ facility_ref: code, ...(facility?.ward ? { ward_ref: facility.ward } : {}) })}
                        />
                    </fieldset>
                    <Labelled id={ids.year} label={field('round_year')}>
                        <input id={ids.year} inputMode="numeric" className={control} value={values.round_year} disabled={!allowed} placeholder={keep} onChange={(event) => set({ round_year: event.target.value })} />
                    </Labelled>
                    <Labelled id={ids.quarter} label={field('round_quarter')}>
                        <select id={ids.quarter} className={control} value={values.round_quarter} disabled={!allowed} onChange={(event) => set({ round_quarter: event.target.value })}>
                            <option value="">{keep}</option>
                            {['1', '2', '3', '4'].map((quarter) => (
                                <option key={quarter} value={quarter}>
                                    Q{quarter}
                                </option>
                            ))}
                        </select>
                    </Labelled>
                </div>
                {nothing && (
                    <p role="alert" className="text-sm text-bad">
                        {t('admin.issues.bulk.nothing')}
                    </p>
                )}
                <div>
                    <button type="submit" className="btn btn-primary min-h-11" disabled={!allowed} aria-describedby={describedBy}>
                        {t('admin.issues.bulk.correct')}
                    </button>
                </div>
            </form>
        </div>
    );
}
