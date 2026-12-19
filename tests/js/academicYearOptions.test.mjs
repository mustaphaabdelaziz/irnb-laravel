import { test } from 'node:test';
import assert from 'node:assert/strict';
import { academicYearOptions } from '../../resources/js/lib/academic.js';

test('the last twelve years, newest first', () => {
    const years = academicYearOptions([], null, 2026);
    assert.equal(years.length, 12);
    assert.equal(years[0], 2026);
    assert.equal(years.at(-1), 2015);
});

test("the player's older years and the picked one are added once", () => {
    const years = academicYearOptions([{ academic_year: 2010 }, { academic_year: 2025 }], '2008', 2026);
    assert.deepEqual(years.slice(-2), [2010, 2008]);
    assert.equal(years.filter((y) => y === 2025).length, 1);
});
