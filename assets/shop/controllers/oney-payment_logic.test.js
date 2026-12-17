import { test } from 'node:test';
import assert from 'node:assert/strict';

import { isReturnedForm } from './oney-payment_logic.js';

test('unprocessableEntityIsTheReturnedForm', () => {
  assert.equal(isReturnedForm(422), true);
});

test('otherFailuresAreNotTheReturnedForm', () => {
  for (const status of [0, 400, 403, 404, 500, 502, undefined]) {
    assert.equal(isReturnedForm(status), false, String(status));
  }
});
