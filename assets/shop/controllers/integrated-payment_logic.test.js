import { test } from 'node:test';
import assert from 'node:assert/strict';

import { errorMessage, paymentIdFrom, PaymentInitError } from './integrated-payment_logic.js';

const messages = { generic: 'generic', order_already_paid: 'paid' };

test('paymentIdIsReadFromASuccessfulAnswer', () => {
  assert.equal(paymentIdFrom(true, { payment_id: 'pay_1' }), 'pay_1');
});

test('refusalCarriesItsErrorCode', () => {
  assert.throws(
    () => paymentIdFrom(false, { error: 'order_already_paid' }),
    (error) => error instanceof PaymentInitError && error.code === 'order_already_paid',
  );
});

test('answerWithoutAUsablePaymentIdIsRefused', () => {
  for (const data of [null, undefined, {}, [], 'pay_1', { payment_id: 12 }, { payment_id: '' }]) {
    assert.throws(() => paymentIdFrom(true, data), PaymentInitError);
  }
});

test('onlyAnAlreadyPaidOrderHasItsOwnMessage', () => {
  assert.equal(errorMessage(new PaymentInitError('order_already_paid'), messages), 'paid');
  assert.equal(errorMessage(new PaymentInitError('payment_not_payable'), messages), 'generic');
  assert.equal(errorMessage(new PaymentInitError('constructor'), messages), 'generic');
  assert.equal(errorMessage(new TypeError('Failed to fetch'), messages), 'generic');
  assert.equal(errorMessage({ name: 'SDK_ERROR' }, messages), 'generic');
});

test('missingMessagesGiveAnEmptyText', () => {
  assert.equal(errorMessage(new PaymentInitError('order_already_paid'), undefined), '');
  assert.equal(errorMessage(new PaymentInitError('order_already_paid'), { generic: 'generic' }), 'generic');
});
