import { test } from 'node:test';
import assert from 'node:assert/strict';
import { revenue } from '../report.js';

void test('revenue adds up paid orders', () => {
    assert.equal(
        revenue([
            { total_cents: 1000, status: 'paid' },
            { total_cents: 2500, status: 'paid' },
        ]),
        3500,
    );
});
