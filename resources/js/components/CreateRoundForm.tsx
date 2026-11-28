import { useState, type FormEvent } from 'react';
import ErrorSummary from '@/components/ErrorSummary';
import Panel from '@/components/Panel';
import PanelHeader from '@/components/PanelHeader';
import { useTranslate, useTranslationList } from '@/lib/i18n';
import { monthDates, quarterDates, windowErrorField } from '@/lib/rounds';
import { useApiAction } from '@/lib/useApiAction';
import type { RoundRow } from '@/types/admin';

export type CreateRoundFormProps = {
    /** The late-visit grace (edqa.rounds.window_grace_days), for the hint. */
    graceDays: number;
    /** The first year and quarter offered: the quarter after the newest quarterly round, or the current one. */
    initial: { year: number; quarter: number };
    /** The first year and month offered for a monthly round (D-102): the month after the newest one, or the current one. */
    initialMonth: { year: number; month: number };
    onCreated: (round: RoundRow | { label: string }, warnings: string[]) => void;
};

type Cadence = 'quarterly' | 'monthly';
type Field = 'year' | 'period' | 'window_start' | 'window_end';
const ID: Record<Field, string> = { year: 'create-round-year', period: 'create-round-period', window_start: 'create-round-start', window_end: 'create-round-end' };
const CADENCE_ID = 'create-round-cadence';
const QUARTERS = [1, 2, 3, 4];
const MONTHS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
const YEAR = /^\d{4}$/;

/** The period's own dates: the quarter's, or the month's for a monthly round. */
const periodDates = (cadence: Cadence, year: string, quarter: string, month: string) =>
    cadence === 'monthly' ? monthDates(Number(year), Number(month)) : quarterDates(Number(year), Number(quarter));

/**
 * "Create a round": quarterly or monthly (D-102: independent exercises, each with its own rounds),
 * the year and the quarter or month, and a window that starts as that period's own dates and
 * follows it until the administrator edits it. The server checks the window; its refusals (the
 * round exists, the window overlaps another round of the same kind or passes the late-visit grace)
 * come back as field errors, summarised at the top and repeated beside each field.
 */
export default function CreateRoundForm({ graceDays, initial, initialMonth, onCreated }: CreateRoundFormProps) {
    const t = useTranslate();
    const monthNames = useTranslationList('common.months');
    const action = useApiAction<{ data: { label: string }; warnings: { code: string; message: string }[] }>();
    const [cadence, setCadence] = useState<Cadence>('quarterly');
    const [year, setYear] = useState(String(initial.year));
    const [quarter, setQuarter] = useState(String(initial.quarter));
    const [month, setMonth] = useState(String(initialMonth.month));
    const [dates, setDates] = useState(() => quarterDates(initial.year, initial.quarter));
    const [edited, setEdited] = useState(false);
    const [errors, setErrors] = useState<Partial<Record<Field, string>>>({});
    const monthly = cadence === 'monthly';

    const follow = (nextCadence: Cadence, nextYear: string, nextQuarter: string, nextMonth: string) => {
        if (!edited && YEAR.test(nextYear)) {
            setDates(periodDates(nextCadence, nextYear, nextQuarter, nextMonth));
        }
    };

    const changeCadence = (next: Cadence) => {
        // Each kind of round opens on its own next period.
        const nextYear = String(next === 'monthly' ? initialMonth.year : initial.year);
        setCadence(next);
        setYear(nextYear);
        setErrors({});
        follow(next, nextYear, quarter, month);
    };

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setErrors({});
        const period = monthly ? { cadence, month: Number(month) } : { cadence, quarter: Number(quarter) };
        const result = await action.run('POST', '/admin/api/rounds', { ...period, year: Number(year), window_start: dates.start, window_end: dates.end });
        if (result.ok) {
            onCreated(result.data.data, result.data.warnings.map((warning) => warning.message));
            setEdited(false);

            return;
        }
        // The API names the period field quarter or month; the form has one period field.
        const { quarter: quarterError, month: monthError, ...rest } = result.fieldErrors as Partial<Record<Field | 'quarter' | 'month', string>>;
        const periodError = quarterError ?? monthError;
        const fields: Partial<Record<Field, string>> = { ...rest, ...(periodError === undefined ? {} : { period: periodError }) };
        if (result.code !== null) {
            const field = windowErrorField(result.code, dates.start, periodDates(cadence, year, quarter, month));
            setErrors({ ...fields, [field]: result.message });
        } else {
            setErrors(fields);
        }
    };

    const summary = Object.fromEntries(Object.entries(errors).map(([field, message]) => [ID[field as Field], message]));
    const described = (field: Field) => (errors[field] === undefined ? undefined : `${ID[field]}-error`);
    const fieldError = (field: Field) =>
        errors[field] !== undefined && (
            <p id={`${ID[field]}-error`} className="mt-1 text-xs text-bad">
                {errors[field]}
            </p>
        );
    const label = 'mb-1 block text-xs font-medium text-ink-2';

    return (
        <Panel labelledBy="create-round-title">
            <PanelHeader id="create-round-title" title={t('admin.rounds.create.title')} description={t('admin.rounds.create.description')} />
            <form noValidate onSubmit={(event) => void submit(event)} className="px-5 pt-4 pb-5">
                <ErrorSummary errors={summary} />
                <div className="flex flex-wrap items-start gap-4">
                    <div>
                        <label htmlFor={CADENCE_ID} className={label}>
                            {t('admin.rounds.create.cadence')}
                        </label>
                        <select id={CADENCE_ID} className="control w-32" value={cadence} onChange={(event) => changeCadence(event.target.value as Cadence)}>
                            {(['quarterly', 'monthly'] as const).map((value) => (
                                <option key={value} value={value}>
                                    {t(`enums.round_cadence.${value}`)}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label htmlFor={ID.year} className={label}>
                            {t('admin.rounds.create.year')}
                        </label>
                        <input
                            id={ID.year}
                            type="number"
                            inputMode="numeric"
                            min={2000}
                            max={2100}
                            required
                            className="control w-28"
                            value={year}
                            aria-invalid={errors.year !== undefined || undefined}
                            aria-describedby={described('year')}
                            onChange={(event) => {
                                setYear(event.target.value);
                                follow(cadence, event.target.value, quarter, month);
                            }}
                        />
                        {fieldError('year')}
                    </div>
                    <div>
                        <label htmlFor={ID.period} className={label}>
                            {monthly ? t('admin.rounds.create.month') : t('admin.rounds.create.quarter')}
                        </label>
                        <select
                            id={ID.period}
                            className={monthly ? 'control w-36' : 'control w-28'}
                            value={monthly ? month : quarter}
                            aria-invalid={errors.period !== undefined || undefined}
                            aria-describedby={described('period')}
                            onChange={(event) => {
                                if (monthly) {
                                    setMonth(event.target.value);
                                    follow(cadence, year, quarter, event.target.value);
                                } else {
                                    setQuarter(event.target.value);
                                    follow(cadence, year, event.target.value, month);
                                }
                            }}
                        >
                            {(monthly ? MONTHS : QUARTERS).map((value) => (
                                <option key={value} value={String(value)}>
                                    {monthly ? (monthNames[value - 1] ?? String(value)) : t('admin.rounds.create.quarter_option', { quarter: value })}
                                </option>
                            ))}
                        </select>
                        {fieldError('period')}
                    </div>
                    <div>
                        <label htmlFor={ID.window_start} className={label}>
                            {t('admin.rounds.create.window_start')}
                        </label>
                        <input
                            id={ID.window_start}
                            type="date"
                            required
                            className="control"
                            value={dates.start}
                            aria-invalid={errors.window_start !== undefined || undefined}
                            aria-describedby={[described('window_start'), 'create-round-hint'].filter(Boolean).join(' ')}
                            onChange={(event) => {
                                setEdited(true);
                                setDates({ ...dates, start: event.target.value });
                            }}
                        />
                        {fieldError('window_start')}
                    </div>
                    <div>
                        <label htmlFor={ID.window_end} className={label}>
                            {t('admin.rounds.create.window_end')}
                        </label>
                        <input
                            id={ID.window_end}
                            type="date"
                            required
                            className="control"
                            value={dates.end}
                            aria-invalid={errors.window_end !== undefined || undefined}
                            aria-describedby={[described('window_end'), 'create-round-hint'].filter(Boolean).join(' ')}
                            onChange={(event) => {
                                setEdited(true);
                                setDates({ ...dates, end: event.target.value });
                            }}
                        />
                        {fieldError('window_end')}
                    </div>
                    <button type="submit" className="btn btn-primary mt-5" disabled={action.pending}>
                        {action.pending ? t('admin.rounds.create.submitting') : t('admin.rounds.create.submit')}
                    </button>
                </div>
                <p id="create-round-hint" className="mt-3 text-xs text-ink-2">
                    {t(monthly ? 'admin.rounds.create.grace_hint_monthly' : 'admin.rounds.create.grace_hint', { days: graceDays })}
                </p>
                {action.error !== null && Object.keys(errors).length === 0 && (
                    <p role="alert" className="notice notice-bad mt-3 text-bad">
                        {action.error}
                    </p>
                )}
            </form>
        </Panel>
    );
}
