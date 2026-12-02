import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import WeakestList from '@/components/WeakestList';
import { axeCheck, renderUi, testTranslations } from '@/test/render';
import type { ScoreValue } from '@/types/score';

const translations = {
    ...testTranslations,
    dashboard: {
        home: {
            weakest_lgas_title: 'Weakest local governments',
            weakest_lgas_intro: 'Lowest overall quality score in this selection. Choose one to see the facilities visited.',
            weakest_lga_link: ':lga: see the facilities visited',
            weakest_wards_title: 'Weakest wards in :lga',
            weakest_wards_intro: 'Lowest wards in :lga.',
            weakest_lga: 'Local government',
            weakest_ward: 'Ward',
            facilities: 'Facilities visited',
            overall: 'Overall',
            nothing_to_rank: 'Nothing to rank.',
        },
    },
};

const score = (display: string): ScoreValue => ({ value: Number(display), display, headline: display, band: 'review', bandLabel: 'Review' });

describe('WeakestList', () => {
    it('links each LGA to the facilities visited there, named for a screen reader', async () => {
        const { container } = renderUi(
            <WeakestList
                weakest={{ scope: 'lgas', rows: [{ lgaId: 1, code: 'BGW', name: 'Birnin Gwari', facilities: 14, overall: score('73.8') }, { lgaId: 2, code: 'KDN', name: 'Kudan', facilities: 21, overall: score('77.5') }] }}
                lgaName={null}
                facilitiesHref={(code) => `/facilities?year=2026&quarter=1&lga=${code}`}
            />,
            translations,
        );

        const link = screen.getByRole('link', { name: 'Birnin Gwari: see the facilities visited' });
        expect(link.getAttribute('href')).toBe('/facilities?year=2026&quarter=1&lga=BGW');
        expect(link.textContent).toBe('Birnin Gwari');
        expect(screen.getAllByRole('link')).toHaveLength(2);
        expect(await axeCheck(container)).toHaveNoViolations();
    });

    it('leaves ward names as plain text: there is no ward filter to link to', () => {
        renderUi(
            <WeakestList weakest={{ scope: 'wards', rows: [{ wardId: 7, name: 'Kujama', facilities: 3, overall: score('70.1') }] }} lgaName="Chikun" facilitiesHref={() => '/facilities'} />,
            translations,
        );

        expect(screen.queryByRole('link')).toBeNull();
        expect(screen.getByText('Kujama')).toBeTruthy();
    });
});
