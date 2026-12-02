import { useId, useState, type FormEvent } from 'react';
import FacilityPicker from '@/components/FacilityPicker';
import { useTranslate } from '@/lib/i18n';
import type { CorrectableField, DataIssueRow } from '@/types/admin';

export type CorrectIssueFormProps = {
    row: DataIssueRow;
    lgas: { code: string; name: string }[];
    /** The changed fields only; the page then asks for the reason (ConfirmWithReasonDialog). */
    onReview: (corrections: Partial<Record<CorrectableField, string | number | null>>) => void;
    onCancel: () => void;
};

/**
 * Correct & reprocess (ARCHITECTURE.md §6, D-57): ONLY the fields CorrectAndReprocess allows,
 * each showing what was sent. The LGA is one of the 23; the facility is picked from the chosen
 * LGA's active facilities, all listed ward by ward (FacilityPicker), and picking one fills in its
 * ward. Changing the LGA puts the facility back to what was sent. Only changed fields are sent;
 * the server checks every one again.
 */
export default function CorrectIssueForm({ row, lgas, onReview, onCancel }: CorrectIssueFormProps) {
    const t = useTranslate();
    const id = useId();
    const current = row.current;
    const asText = (value: string | number | null) => (value === null || value === '' ? '' : String(value));
    const lgaCode = (value: string | number | null) => lgas.find((lga) => lga.code.toLowerCase() === asText(value).trim().toLowerCase() || lga.name.toLowerCase() === asText(value).trim().toLowerCase())?.code ?? '';

    const initial = {
        lga_ref: lgaCode(current.lga_ref),
        ward_ref: asText(current.ward_ref),
        facility_ref: asText(current.facility_ref),
        raw_start: asText(current.raw_start),
        raw_end: asText(current.raw_end),
        round_year: asText(current.round_year),
        round_quarter: asText(current.round_quarter),
    };
    const [values, setValues] = useState(initial);
    const [nothing, setNothing] = useState(false);
    const set = (field: CorrectableField, value: string, also: Partial<typeof initial> = {}) => {
        setNothing(false);
        setValues((previous) => ({ ...previous, [field]: value, ...also }));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const changes: Partial<Record<CorrectableField, string | number | null>> = {};
        (Object.keys(values) as CorrectableField[]).forEach((field) => {
            if (values[field] === initial[field]) {
                return;
            }
            const value = values[field].trim();
            changes[field] = field === 'round_year' || field === 'round_quarter' ? (value === '' ? null : Number(value)) : value === '' ? null : value;
        });
        if (Object.keys(changes).length === 0) {
            setNothing(true);

            return;
        }
        onReview(changes);
    };

    const field = 'flex flex-col gap-1';
    const input = 'control min-h-11';
    const hint = (name: CorrectableField) => (
        <span id={`${id}-${name}-sent`} className="text-xs text-ink-2">
            {t('admin.issues.correct.as_sent', { value: asText(current[name]) === '' ? t('admin.issues.correct.empty') : asText(current[name]) })}
        </span>
    );
    const label = (name: CorrectableField) => t(`admin.issues.correct.fields.${name}`);

    return (
        <form onSubmit={submit} className="flex flex-col gap-3 rounded-md border border-rule bg-paper p-4" aria-labelledby={`${id}-title`} noValidate>
            <h3 id={`${id}-title`} className="text-base">
                {t('admin.issues.correct.title', { instance: row.instance_id })}
            </h3>
            <p className="text-xs text-ink-2">{t('admin.issues.correct.intro')}</p>
            <div className="grid gap-3 rail:grid-cols-2">
                <div className={field}>
                    <label htmlFor={`${id}-lga`} className="text-sm font-medium">
                        {label('lga_ref')}
                    </label>
                    <select id={`${id}-lga`} aria-describedby={`${id}-lga_ref-sent`} className={input} value={values.lga_ref} onChange={(event) => set('lga_ref', event.target.value, { facility_ref: initial.facility_ref })}>
                        <option value="">{t('admin.issues.correct.lga_none')}</option>
                        {lgas.map((lga) => (
                            <option key={lga.code} value={lga.code}>
                                {lga.name}
                            </option>
                        ))}
                    </select>
                    {hint('lga_ref')}
                </div>
                <div className={field}>
                    <label htmlFor={`${id}-ward`} className="text-sm font-medium">
                        {label('ward_ref')}
                    </label>
                    <input id={`${id}-ward`} aria-describedby={`${id}-ward_ref-sent`} className={input} value={values.ward_ref} onChange={(event) => set('ward_ref', event.target.value)} />
                    {hint('ward_ref')}
                </div>
                <fieldset className="flex flex-col gap-1 rail:col-span-2">
                    <legend className="mb-1 text-sm font-medium">{label('facility_ref')}</legend>
                    <FacilityPicker
                        lga={values.lga_ref}
                        value={values.facility_ref}
                        keep={{ value: initial.facility_ref, label: t('admin.issues.correct.facility_keep', { value: initial.facility_ref === '' ? t('admin.issues.correct.empty') : initial.facility_ref }) }}
                        describedBy={`${id}-facility_ref-sent`}
                        onChange={(code, facility) => set('facility_ref', code, facility?.ward ? { ward_ref: facility.ward } : {})}
                    />
                    {hint('facility_ref')}
                </fieldset>
                {(['raw_start', 'raw_end'] as const).map((name) => (
                    <div key={name} className={field}>
                        <label htmlFor={`${id}-${name}`} className="text-sm font-medium">
                            {label(name)}
                        </label>
                        <input id={`${id}-${name}`} aria-describedby={`${id}-${name}-sent`} className={input} value={values[name]} onChange={(event) => set(name, event.target.value)} />
                        {hint(name)}
                    </div>
                ))}
                <div className={field}>
                    <label htmlFor={`${id}-year`} className="text-sm font-medium">
                        {label('round_year')}
                    </label>
                    <input id={`${id}-year`} inputMode="numeric" aria-describedby={`${id}-round_year-sent`} className={input} value={values.round_year} onChange={(event) => set('round_year', event.target.value)} />
                    {hint('round_year')}
                </div>
                <div className={field}>
                    <label htmlFor={`${id}-quarter`} className="text-sm font-medium">
                        {label('round_quarter')}
                    </label>
                    <select id={`${id}-quarter`} aria-describedby={`${id}-round_quarter-sent`} className={input} value={values.round_quarter} onChange={(event) => set('round_quarter', event.target.value)}>
                        <option value="">{t('admin.issues.correct.quarter_none')}</option>
                        {['1', '2', '3', '4'].map((quarter) => (
                            <option key={quarter} value={quarter}>
                                Q{quarter}
                            </option>
                        ))}
                    </select>
                    {hint('round_quarter')}
                </div>
            </div>
            {nothing && (
                <p role="alert" className="text-sm text-bad">
                    {t('admin.issues.correct.no_changes')}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <button type="submit" className="btn btn-primary min-h-11">
                    {t('admin.issues.correct.review')}
                </button>
                <button type="button" onClick={onCancel} className="btn btn-secondary min-h-11">
                    {t('admin.issues.correct.cancel')}
                </button>
            </div>
        </form>
    );
}
