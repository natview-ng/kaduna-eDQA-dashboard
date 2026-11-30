/**
 * Calendar helpers for the Rounds page. Dates are the "YYYY-MM-DD" strings the
 * API takes; nothing here is a score, and no figure is computed (lib/architecture.test.ts).
 */

const QUARTER_START = ['01-01', '04-01', '07-01', '10-01'] as const;
const QUARTER_END = ['03-31', '06-30', '09-30', '12-31'] as const;
const QUARTER_OF_MONTH = [1, 1, 1, 2, 2, 2, 3, 3, 3, 4, 4, 4] as const;

/** A quarter's own dates: the window a new round starts with. */
export function quarterDates(year: number, quarter: number): { start: string; end: string } {
    const index = Math.min(4, Math.max(1, quarter)) - 1;

    return { start: `${year}-${QUARTER_START[index]}`, end: `${year}-${QUARTER_END[index]}` };
}

/** A month's own dates (D-102): the window a new monthly round starts with. The month's last day comes from the calendar. */
export function monthDates(year: number, month: number): { start: string; end: string } {
    const mm = String(month).padStart(2, '0');
    const last = new Date(Date.UTC(year, month, 0)).getUTCDate();

    return { start: `${year}-${mm}-01`, end: `${year}-${mm}-${String(last).padStart(2, '0')}` };
}

/** The month after the newest monthly round, or the month `today` falls in when there is none. */
export function nextMonth(rounds: readonly { year: number; month: number | null }[], today: Date): { year: number; month: number } {
    const newest = rounds.find((round) => round.month !== null);
    if (newest === undefined || newest.month === null) {
        return { year: today.getFullYear(), month: today.getMonth() + 1 };
    }

    return newest.month === 12 ? { year: newest.year + 1, month: 1 } : { year: newest.year, month: newest.month + 1 };
}

/** The quarter after the newest round, or the one `today` falls in when there is none. */
export function nextQuarter(rounds: readonly { year: number; quarter: number; month?: number | null }[], today: Date): { year: number; quarter: number } {
    // Quarterly rounds only: a monthly round (D-102) says nothing about the next quarter.
    const newest = rounds.find((round) => round.month === undefined || round.month === null);
    if (newest === undefined) {
        return { year: today.getFullYear(), quarter: QUARTER_OF_MONTH[today.getMonth()] ?? 1 };
    }

    return newest.quarter === 4 ? { year: newest.year + 1, quarter: 1 } : { year: newest.year, quarter: newest.quarter + 1 };
}

/**
 * Which window field a refusal belongs to (the API answers 409 { code, message }): the round
 * already existing is the period's (the quarter, or the month of a monthly round); an end before the start is the end's; a start outside the
 * quarter or a clash with another round is the start's; past the late-visit grace is the end's.
 */
export function windowErrorField(code: string, start: string, quarter: { start: string; end: string }): 'period' | 'window_start' | 'window_end' {
    switch (code) {
        case 'round_exists':
            return 'period';
        case 'window_order':
            return 'window_end';
        case 'window_outside_quarter':
        case 'window_outside_month':
            return start < quarter.start || start > quarter.end ? 'window_start' : 'window_end';
        default:
            return 'window_start';
    }
}
