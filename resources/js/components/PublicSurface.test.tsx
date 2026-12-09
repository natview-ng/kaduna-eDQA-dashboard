import type { ReactNode } from 'react';
import { cleanup, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import PublicLayout from '@/layouts/PublicLayout';
import Login from '@/pages/auth/login';
import Monitor from '@/pages/dashboard/monitor';
import { axeCheck, renderUi, testTranslations } from '@/test/render';
import type { Translations } from '@/lib/i18n';

// D-78: the public site never links to /login or to the admin area. The public layout shows the
// admin preview bar to a signed-in administrator only; the account menu is the admin layout's; the
// login page links to nothing but "Forgot password".

type User = { id: number; name: string; email: string };

const translations: Translations = {
    ...testTranslations,
    common: {
        ...(testTranslations.common as Record<string, unknown>),
        skip_to_content: 'Skip to content',
        shell: { seal: 'KD', brand: 'eDQA e-tool', brand_place: 'Kaduna State', assessments_label: 'assessments', support: 'Supported by LAFIYA' },
    },
    enums: { round_cadence: { quarterly: 'Quarterly', monthly: 'Monthly' } },
    dashboard: {
        pages: { home: { title: 'Home', subtitle: ':count facilities' }, facility: { title: 'Facility view' }, lga: { title: 'LGA view' }, monitor: { title: 'Monitor' }, visuals: { title: 'Visuals' }, plan: { title: 'Implementation plan' } },
        tabs: { label: 'Dashboard pages', lga_badge: ':count LGAs' },
        filters: {
            label: 'Filters', year: 'Year', quarter: 'Quarter', month: 'Month', lga: 'LGA', level: 'Level', owner: 'Owner',
            all_lgas: 'All LGAs', all_levels: 'All levels', all_owners: 'Public and private', clear: 'Clear filters',
            duration: 'Duration', quarter_option: 'Q:quarter', no_rounds: 'No results yet', no_results: ':period (no results yet)',
            cleared: 'Filters cleared.', announce: 'Showing :count facilities. Average :average.', announce_none: 'No facilities match these filters.',
        },
        footer: { updated: 'Figures last updated' },
        unpublished: { title: 'No published results yet.', description: 'Results appear once a round is closed.' },
        provisional: { label: 'Round in progress.', description: 'These figures update as new assessments arrive.' },
    },
    admin: {
        preview: { label: 'Admin preview', text: 'Admin preview — includes the open round', back: 'Back to admin' },
        exports: { button: 'Export…', format: 'Format', formats: { csv: 'CSV', xlsx: 'Excel' }, private: 'Include assessor and source details', private_help: 'Adds personal data.', start: 'Start export', starting: 'Starting…', progress: 'Export', percent: ':progress% done', download: 'Download :file', expiry: 'The link works for 30 minutes.' },
    },
    auth: {
        fields: { email: 'Email address', password: 'Password' },
        login: { title: 'Sign in', intro: 'Sign in with your administrator account.', submit: 'Sign in', forgot: 'Forgotten your password?' },
    },
};

const page = vi.hoisted(() => ({
    component: 'dashboard/home',
    url: '/',
    props: {
        auth: { user: null as User | null },
        translations: {} as Record<string, unknown>,
        filters: { cadence: 'quarterly', year: 2026, quarter: 1, month: null, lga: null, level: null, owner: null },
        filterOptions: { rounds: [{ year: 2026, quarter: 1, month: null }], lgas: [{ code: 'ZAR', name: 'Zaria' }], levels: [], owners: [] },
        summary: { facilities: 7, lgas: 3, overall: { value: 78.7, display: '78.7', headline: '79', band: 'review', bandLabel: 'Review' } },
        unpublished: false,
        provisional: false,
        figuresUpdatedAt: '2026-04-03T10:00:00+01:00' as string | null,
    },
}));

vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@inertiajs/react')>();

    // Deferred blocks show their loading fallback: what matters here is which blocks exist.
    return { ...actual, Head: () => null, usePage: () => page, Deferred: ({ fallback }: { fallback: ReactNode }) => fallback };
});

function signIn(): void {
    page.props.auth.user = { id: 1, name: 'Amina Bello', email: 'amina@example.test' };
}

afterEach(() => {
    page.props.auth.user = null;
    page.props.unpublished = false;
    page.props.provisional = false;
    page.props.figuresUpdatedAt = '2026-04-03T10:00:00+01:00';
});

function hrefs(): string[] {
    return Array.from(document.body.querySelectorAll('a')).map((link) => link.getAttribute('href') ?? '');
}

function renderPublic() {
    page.props.translations = translations;

    return renderUi(<PublicLayout>{<p>Page body</p>}</PublicLayout>, translations);
}

describe('PublicLayout', () => {
    it('shows a visitor the header, the filters and tabs, the page and the footer, with no way into the admin area', async () => {
        renderPublic();

        expect(screen.getByRole('link', { name: /^eDQA e-tool/ }).getAttribute('href')).toBe('/');
        expect(screen.getByRole('heading', { level: 1, name: 'Home' })).toBeTruthy();
        expect(screen.getByRole('navigation', { name: 'Dashboard pages' })).toBeTruthy();
        expect(screen.getByRole('main').textContent).toContain('Page body');
        const footer = screen.getByRole('contentinfo');
        expect(footer.textContent).toContain('Supported by LAFIYA');
        expect(footer.textContent).toContain('Figures last updated 3 Apr 2026');
        expect(screen.queryByRole('region', { name: 'Admin preview' })).toBeNull();
        expect(hrefs().some((href) => href.startsWith('/admin') || href.startsWith('/login'))).toBe(false);
        expect(screen.queryByRole('navigation', { name: 'Account' })).toBeNull();
        // Exports are admin-only (D-80): no button, no export endpoint on a visitor's page.
        expect(screen.queryByRole('button', { name: 'Export…' })).toBeNull();
        expect(document.body.innerHTML).not.toContain('/admin/api/exports');
        expect(await axeCheck(document.body)).toHaveNoViolations();
    });

    it('says "No published results yet" instead of the page while no round is closed', () => {
        page.props.unpublished = true;
        page.props.figuresUpdatedAt = null;
        renderPublic();

        expect(screen.getByRole('main').textContent).toContain('No published results yet.');
        expect(screen.getByRole('main').textContent).not.toContain('Page body');
        expect(screen.getByRole('contentinfo').textContent).not.toContain('Figures last updated');
    });

    it('marks an open round in progress above the page, and says nothing for a closed one (D-107)', async () => {
        renderPublic();
        expect(screen.queryByRole('note')).toBeNull();
        cleanup();

        page.props.provisional = true;
        renderPublic();
        const note = screen.getByRole('note');
        expect(note.textContent).toContain('Round in progress.');
        expect(screen.getByRole('main').textContent).toContain('Page body');
        expect(await axeCheck(document.body)).toHaveNoViolations();
    });

    it('shows a signed-in administrator the preview bar before <main>, with the way back to admin', () => {
        signIn();
        renderPublic();

        const bar = screen.getByRole('region', { name: 'Admin preview' });
        expect(bar.textContent).toContain('Admin preview — includes the open round');
        expect(within(bar).getByRole('link', { name: 'Back to admin' }).getAttribute('href')).toBe('/admin');
        expect(bar.compareDocumentPosition(screen.getByRole('main')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(within(bar).getByRole('button', { name: 'Export…' }).getAttribute('aria-expanded')).toBe('false');
    });
});

describe('Login page', () => {
    it('links to nothing but "Forgot password"', () => {
        renderUi(<Login />, translations);

        expect(hrefs()).toEqual(['/forgot-password']);
        expect(screen.getByRole('link', { name: 'Forgotten your password?' })).toBeTruthy();
    });
});

describe('Monitor', () => {
    const monitorTranslations: Translations = {
        ...translations,
        dashboard: { ...(translations.dashboard as Record<string, unknown>), monitor: { sources_title: 'Counts by source', sources_description: 'Assessments in view by source.' } },
    };

    // D-81: the counts by source are the admin preview's only; the server never sends them to a
    // visitor, so a visitor's page must not show the panel (it would wait for them for ever).
    it('shows a visitor no counts-by-source panel, and nothing left loading for it', () => {
        renderUi(<Monitor />, monitorTranslations);

        expect(screen.queryByRole('heading', { name: 'Counts by source' })).toBeNull();
    });

    it('shows the admin preview the counts-by-source panel', () => {
        signIn();
        renderUi(<Monitor />, monitorTranslations);

        expect(screen.getByRole('heading', { name: 'Counts by source' })).toBeTruthy();
    });
});
