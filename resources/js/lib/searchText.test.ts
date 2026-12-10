/**
 * Run with `npm run test:js` (Node's own test runner; Node strips the types itself).
 */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { matchesSearch, matchesWords, normalizeSearch, optionSearchText, searchWords } from './searchText.ts';

describe('normalizeSearch', () => {
    it('ignores case and extra spaces', () => {
        assert.equal(normalizeSearch('  Main   WAREHOUSE '), 'main warehouse');
    });

    it('drops tashkeel and tatweel', () => {
        assert.equal(normalizeSearch('مُسْتَوْدَعٌ'), 'مستودع');
        assert.equal(normalizeSearch('مـــخـزن'), 'مخزن');
        assert.equal(normalizeSearch('هٰذا'), 'هذا');
    });

    it('unifies alef forms, taa marbuta and alef maqsura', () => {
        assert.equal(normalizeSearch('أإآٱ'), 'اااا');
        assert.equal(normalizeSearch('خزانة'), 'خزانه');
        assert.equal(normalizeSearch('مستوى'), 'مستوي');
    });

    it('turns Arabic-Indic and Persian digits into Latin ones', () => {
        assert.equal(normalizeSearch('٠١٢٣٤٥٦٧٨٩'), '0123456789');
        assert.equal(normalizeSearch('۰۱۲۳۴۵۶۷۸۹'), '0123456789');
    });
});

describe('matchesSearch', () => {
    it('finds every typed word anywhere, in any order', () => {
        assert.ok(matchesSearch('المستودع الرئيسي - غزة', 'غزه مستودع'));
        assert.ok(matchesSearch('Main Warehouse', 'house main'));
        assert.ok(!matchesSearch('المستودع الرئيسي', 'مستودع فرعي'));
    });

    it('matches across letter variants on both sides', () => {
        assert.ok(matchesSearch('إدارة الأصناف', 'اداره اصناف'));
        assert.ok(matchesSearch('اداره', 'إدارة'));
        assert.ok(matchesSearch('رف ٢٥', '25'));
        assert.ok(matchesSearch('Shelf 25', '٢٥'));
    });

    it('lets an empty query match everything', () => {
        assert.ok(matchesSearch('أي شيء', ''));
        assert.ok(matchesSearch('أي شيء', '   '));
        assert.deepEqual(searchWords('  '), []);
    });
});

describe('optionSearchText', () => {
    const option = { value: 'A-102', label: 'رف المدخل' };

    it('searches the label only by default', () => {
        assert.ok(!matchesWords(optionSearchText(option), searchWords('a-102')));
    });

    it('searches the value too when asked', () => {
        assert.ok(matchesWords(optionSearchText(option, true), searchWords('a-102 مدخل')));
        assert.ok(matchesWords(optionSearchText({ value: 25, label: 'رف' }, true), searchWords('٢٥')));
    });
});
