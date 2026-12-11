import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  amountToShow,
  formatAmount,
  isDisplayable,
  parseQuantity,
  quantityFromField,
  total,
} from './scalapay-product-widget_logic.js';

const range = { minAmount: 5000, maxAmount: 150000 };

test('unitPriceBelowMinWithTotalAboveIsShown', () => {
  assert.equal(amountToShow({ ...range, unitAmount: 3000, quantity: 2, separator: '.' }), '60.00');
});

test('totalBelowMinIsHidden', () => {
  assert.equal(amountToShow({ ...range, unitAmount: 3000, quantity: 1, separator: '.' }), null);
});

test('boundsAreInclusive', () => {
  assert.equal(isDisplayable(5000, 5000, 150000), true);
  assert.equal(isDisplayable(150000, 5000, 150000), true);
  assert.equal(isDisplayable(4999, 5000, 150000), false);
  assert.equal(isDisplayable(150001, 5000, 150000), false);
});

test('totalAboveMaxIsHidden', () => {
  assert.equal(amountToShow({ ...range, unitAmount: 3000, quantity: 51, separator: '.' }), null);
});

test('loweringTheQuantityBelowMinHidesTheWidgetAgain', () => {
  assert.equal(amountToShow({ ...range, unitAmount: 3000, quantity: 3, separator: '.' }), '90.00');
  assert.equal(amountToShow({ ...range, unitAmount: 3000, quantity: 1, separator: '.' }), null);
});

test('anotherVariantKeepsTheQuantity', () => {
  assert.equal(amountToShow({ ...range, unitAmount: 120, quantity: 5, separator: '.' }), null);
  assert.equal(amountToShow({ minAmount: 500, maxAmount: 200000, unitAmount: 120, quantity: 5, separator: '.' }), '6.00');
  assert.equal(amountToShow({ minAmount: 500, maxAmount: 200000, unitAmount: 4500, quantity: 5, separator: '.' }), '225.00');
});

test('invalidQuantityHidesTheWidget', () => {
  for (const raw of ['', '0', '-1', '1.5', '1,5', 'abc', '2e2', '+2', ' ', null, undefined]) {
    assert.equal(parseQuantity(raw), null, JSON.stringify(raw));
  }
  assert.equal(amountToShow({ ...range, unitAmount: 3000, quantity: null, separator: '.' }), null);
});

test('validQuantityIsAWholeNumberOfAtLeastOne', () => {
  assert.equal(parseQuantity('1'), 1);
  assert.equal(parseQuantity('02'), 2);
  assert.equal(parseQuantity(' 3 '), 3);
  assert.equal(parseQuantity(40), 40);
});

test('quantityTooLargeToComputeIsInvalid', () => {
  assert.equal(parseQuantity('99999999999999999999'), null);
});

test('missingQuantityFieldCountsAsOne', () => {
  assert.equal(quantityFromField(null), 1);
  assert.equal(quantityFromField(undefined), 1);
});

test('presentButInvalidQuantityFieldIsNotOne', () => {
  assert.equal(quantityFromField({ value: '' }), null);
  assert.equal(quantityFromField({ value: '0' }), null);
  assert.equal(quantityFromField({ value: '4' }), 4);
});

test('amountIsFormattedInEurosWithTheWidgetSeparator', () => {
  assert.equal(formatAmount(6000, '.'), '60.00');
  assert.equal(formatAmount(6000, ','), '60,00');
  assert.equal(formatAmount(120, ','), '1,20');
  assert.equal(formatAmount(5, '.'), '0.05');
  assert.equal(formatAmount(123456789, '.'), '1234567.89');
});

test('unknownSeparatorFallsBackToDot', () => {
  assert.equal(formatAmount(6000, null), '60.00');
  assert.equal(formatAmount(6000, undefined), '60.00');
  assert.equal(formatAmount(6000, ' '), '60.00');
});

test('totalIsComputedInCentsWithoutFloatingPointDrift', () => {
  assert.equal(total(1999, 3), 5997);
  assert.equal(formatAmount(total(1999, 3), '.'), '59.97');
  assert.equal(formatAmount(total(10, 3), '.'), '0.30');
});

test('missingBoundIsNotCompared', () => {
  assert.equal(isDisplayable(1, null, 150000), true);
  assert.equal(isDisplayable(99999999, 5000, null), true);
  assert.equal(isDisplayable(1, undefined, undefined), true);
  assert.equal(amountToShow({ unitAmount: 3000, quantity: 1, minAmount: null, maxAmount: null, separator: ',' }), '30,00');
});
