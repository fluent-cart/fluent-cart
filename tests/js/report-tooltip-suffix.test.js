import {describe, expect, it, vi} from 'vitest';
import fs from 'node:fs';

/**
 * Report tooltip sentences end with a date range (card 24025). The whole sentence must
 * go through translate(), so a translated admin shows no English date words.
 */

const german = vi.hoisted(() => ({
    'on %1$s.': 'am %1$s.',
    'between %1$s and %2$s.': 'zwischen %1$s und %2$s.',
    'In store time: %1$s': 'Geschäftszeit: %1$s',
    'This report looks at orders created on %1$s.': 'Am %1$s erstellte Bestellungen.',
    'This report looks at orders created between %1$s and %2$s.': 'Vom %1$s bis %2$s erstellte Bestellungen.',
}));

vi.mock('@/utils/translator/Translator', () => ({
    default: (text, ...args) => {
        let next = 0;
        return (german[text] ?? text).replace(/%(\d+\$)?s/g, () => args[next++]);
    },
}));
vi.mock('@/utils/Config/AppConfig', () => ({default: {get: () => ({timezone: {site: 'Asia/Dhaka'}})}}));
vi.mock('@/utils/Theme', () => ({default: {colors: {report: {}}}}));
vi.mock('@/utils/Utils', () => ({resolveDateFormat: () => 'YYYY-MM-DD', fluentDayjsLocale: () => 'en'}));

import translate from '@/utils/translator/Translator';
import {tooltipSentence, tooltipSuffix} from '@/Modules/Reports/Utils/decorator';

describe('report tooltip date range', () => {
    it('translates the single-day sentence', () => {
        expect(tooltipSuffix(['2026-12-01', '2026-12-01'])).toBe('am 2026-12-01. Geschäftszeit: Asia/Dhaka');
    });

    it('translates the date-range sentence', () => {
        expect(tooltipSuffix(['2026-12-01', '2026-12-03'])).toBe('zwischen 2026-12-01 und 2026-12-03. Geschäftszeit: Asia/Dhaka');
    });
});

describe('report tooltip sentence', () => {
    const oneDay = date => translate('This report looks at orders created on %1$s.', date);
    const range = (startDate, endDate) => translate('This report looks at orders created between %1$s and %2$s.', startDate, endDate);

    it('keeps the date where the translator put it', () => {
        expect(tooltipSentence(['2026-12-01', '2026-12-01'], oneDay, range)).toBe('Am 2026-12-01 erstellte Bestellungen. Geschäftszeit: Asia/Dhaka');
        expect(tooltipSentence(['2026-12-01', '2026-12-03'], oneDay, range)).toBe('Vom 2026-12-01 bis 2026-12-03 erstellte Bestellungen. Geschäftszeit: Asia/Dhaka');
    });

    it('gives translators each report tooltip as whole sentences', () => {
        const map = fs.readFileSync(new URL('../../app/Services/Translations/admin-translation.php', import.meta.url), 'utf8');

        for (const start of ['This report looks at orders created', 'This report looks at the revenue you received', 'This report looks at refunds by the day they were made,']) {
            expect(map).toContain(`'${start} on %1$s.' => __(`);
            expect(map).toContain(`'${start} between %1$s and %2$s.' => __(`);
            expect(map).not.toContain(`'${start} ' => __(`);
        }
    });
});
