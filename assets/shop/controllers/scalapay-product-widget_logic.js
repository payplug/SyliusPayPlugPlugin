const QUANTITY_PATTERN = /^\d+$/;

/**
 * Quantity typed in the add-to-cart form: null when it is not a whole number of at least 1.
 */
export function parseQuantity(raw) {
  const value = String(raw ?? '').trim();

  if (!QUANTITY_PATTERN.test(value)) {
    return null;
  }

  const quantity = Number.parseInt(value, 10);

  return quantity >= 1 && Number.isSafeInteger(quantity) ? quantity : null;
}

/**
 * A page without the quantity field is counted as quantity 1, the unit price alone.
 */
export function quantityFromField(field) {
  return field === null || field === undefined ? 1 : parseQuantity(field.value);
}

export function total(unitAmount, quantity) {
  return unitAmount * quantity;
}

const isBound = (amount) => amount !== null && amount !== undefined;

/**
 * Same range as the server, in cents, bounds included. A missing bound is not compared.
 */
export function isDisplayable(amount, minAmount, maxAmount) {
  return (!isBound(minAmount) || amount >= minAmount) && (!isBound(maxAmount) || amount <= maxAmount);
}

/**
 * Cents to the euros the widget reads, with its own decimal separator.
 */
export function formatAmount(cents, separator) {
  const decimalSeparator = separator === ',' ? ',' : '.';
  const euros = Math.floor(cents / 100);
  const rest = String(cents % 100).padStart(2, '0');

  return `${euros}${decimalSeparator}${rest}`;
}

/**
 * The `amount` to give the widget, or null when it must be hidden.
 */
export function amountToShow({ unitAmount, quantity, minAmount, maxAmount, separator }) {
  if (quantity === null) {
    return null;
  }

  const amount = total(unitAmount, quantity);

  if (!Number.isSafeInteger(amount) || !isDisplayable(amount, minAmount, maxAmount)) {
    return null;
  }

  return formatAmount(amount, separator);
}
