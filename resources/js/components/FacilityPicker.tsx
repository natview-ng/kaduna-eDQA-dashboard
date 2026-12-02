import { useEffect, useId, useState } from 'react';
import { getJson } from '@/lib/api';
import { formatCount } from '@/lib/format';
import { useTranslate } from '@/lib/i18n';

export type FacilityOption = { code: string; name: string; ward: string | null };

export type FacilityPickerProps = {
    /** The chosen LGA's code; '' for none (then only a typed search lists anything). */
    lga: string;
    /** The facility code chosen, or the first option's value. */
    value: string;
    /** The first option: keep what the submission sent. */
    keep: { value: string; label: string };
    onChange: (code: string, facility: FacilityOption | null) => void;
    disabled?: boolean;
    describedBy?: string;
};

/**
 * A facility of the chosen LGA (D-57), for the Data issues correct forms. With an LGA, every one
 * of its active facilities is listed at once, ward by ward (optgroups), with the count; the search
 * box narrows the list. A search box and a native list, so it works with the keyboard and a screen
 * reader without a custom combobox. The form resets the facility when its LGA changes.
 */
export default function FacilityPicker({ lga, value, keep, onChange, disabled = false, describedBy }: FacilityPickerProps) {
    const t = useTranslate();
    const id = useId();
    const [search, setSearch] = useState('');
    const [options, setOptions] = useState<FacilityOption[] | null>(null);

    // Nothing to list until there is an LGA or a search (never the whole state at once).
    const idle = lga === '' && search === '';
    useEffect(() => {
        if (idle) {
            return;
        }
        const controller = new AbortController();
        const timer = setTimeout(() => {
            const query = new URLSearchParams({ ...(lga === '' ? {} : { lga }), ...(search === '' ? {} : { q: search }) });
            getJson<{ data: FacilityOption[] }>(`/admin/api/facility-options?${query.toString()}`, controller.signal)
                .then((response) => setOptions(response.data))
                .catch(() => undefined);
        }, 250);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [idle, lga, search]);

    const listed = idle ? [] : (options ?? []).filter((option) => option.code !== keep.value);
    const wards: [string, FacilityOption[]][] = [];
    for (const option of listed) {
        const ward = option.ward ?? t('admin.issues.correct.facility_ward_none');
        const group = wards.find(([name]) => name === ward);
        if (group === undefined) {
            wards.push([ward, [option]]);
        } else {
            group[1].push(option);
        }
    }
    const input = 'control min-h-11';
    const status =
        idle || options === null ? t('admin.issues.correct.facility_lga_first') : listed.length === 0 ? t('admin.issues.correct.facility_none') : lga !== '' && search === '' ? t('admin.issues.correct.facility_count', { count: formatCount(listed.length) }) : null;

    return (
        <div className="flex flex-col gap-1">
            <label htmlFor={`${id}-search`} className="text-xs">
                {t('admin.issues.correct.facility_search')}
            </label>
            <input id={`${id}-search`} type="search" className={input} value={search} disabled={disabled} onChange={(event) => setSearch(event.target.value)} />
            <label htmlFor={`${id}-pick`} className="mt-1 text-xs">
                {t('admin.issues.correct.facility_pick')}
            </label>
            <select
                id={`${id}-pick`}
                aria-describedby={[describedBy, status === null ? null : `${id}-status`].filter(Boolean).join(' ') || undefined}
                className={input}
                value={value}
                disabled={disabled}
                onChange={(event) => onChange(event.target.value, listed.find((option) => option.code === event.target.value) ?? null)}
            >
                <option value={keep.value}>{keep.label}</option>
                {wards.map(([ward, facilities]) => (
                    <optgroup key={ward} label={ward}>
                        {facilities.map((option) => (
                            <option key={option.code} value={option.code}>
                                {option.name} ({option.code})
                            </option>
                        ))}
                    </optgroup>
                ))}
            </select>
            {status !== null && (
                <span id={`${id}-status`} className="text-xs text-ink-2">
                    {status}
                </span>
            )}
        </div>
    );
}
