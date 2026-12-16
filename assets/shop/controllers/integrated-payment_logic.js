const ORDER_ALREADY_PAID = 'order_already_paid';

/**
 * `code` is the `error` of the JSON answer, undefined when there is none.
 */
export class PaymentInitError extends Error {
  constructor(code) {
    super(`Integrated Payment initialisation failed: ${code ?? 'unexpected answer'}`);
    this.name = 'PaymentInitError';
    this.code = code;
  }
}

export function paymentIdFrom(isSuccessful, data) {
  const paymentId = data?.payment_id;

  if (!isSuccessful || typeof paymentId !== 'string' || paymentId === '') {
    throw new PaymentInitError(data?.error);
  }

  return paymentId;
}

/**
 * The token goes in the body: a URL ends up in access logs and in the browser history.
 */
export async function requestPaymentId(url, csrfToken) {
  const body = new URLSearchParams(csrfToken === undefined ? {} : { _csrf_token: csrfToken });
  const response = await fetch(url, { method: 'POST', body });

  return paymentIdFrom(response.ok, await response.json());
}

export function errorMessage(error, messages) {
  const specific = error?.code === ORDER_ALREADY_PAID ? messages?.order_already_paid : undefined;

  return specific ?? messages?.generic ?? '';
}
