import { beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';
import { register } from 'node:module';

/*
 * Stand-in for the Stimulus base class: gives the controller its element and, like Stimulus, the
 * `<name>Value` properties of its static values.
 */
class Controller {
  constructor(element, values) {
    this.element = element;

    for (const name of Object.keys(this.constructor.values ?? {})) {
      Object.defineProperty(this, `${name}Value`, { get: () => values[name] });
    }
  }
}

const stimulusUrl = `data:text/javascript,${encodeURIComponent(`export ${Controller}`)}`;
const loader = `export async function resolve(specifier, context, nextResolve) {
  return specifier === '@hotwired/stimulus' ? { url: ${JSON.stringify(stimulusUrl)}, shortCircuit: true } : nextResolve(specifier, context);
}`;
register(`data:text/javascript,${encodeURIComponent(loader)}`);

const ROUTES = {
  validateMerchantRoute: '/payplug/apple-pay/prepare/the-order-token',
  paymentAuthorizedRoute: '/payplug/apple-pay/complete/the-order-token',
  sessionCancelRoute: '/payplug/apple-pay/cancel/the-order-token',
};

const RESPONSES = {
  [ROUTES.validateMerchantRoute]: { success: true, merchant_session: { id: 'merchant-session' } },
  [ROUTES.paymentAuthorizedRoute]: { data: { responseToApple: { status: 1 }, returnUrl: '/order/thank-you' } },
  [ROUTES.sessionCancelRoute]: { data: { returnUrl: '/checkout/select-payment' } },
};

class FakeApplePaySession {
  static STATUS_SUCCESS = 0;

  static STATUS_FAILURE = 1;

  static sessions = [];

  static canMakePayments() {
    return true;
  }

  static supportsVersion() {
    return true;
  }

  constructor(version, request) {
    this.version = version;
    this.request = request;
    this.calls = [];
    FakeApplePaySession.sessions.push(this);
  }

  begin() {
    this.calls.push(['begin']);
  }

  completeMerchantValidation(merchantSession) {
    this.calls.push(['completeMerchantValidation', merchantSession]);
  }

  completePayment(result) {
    this.calls.push(['completePayment', result]);
  }

  abort() {
    this.calls.push(['abort']);
  }
}

let fetchCalls;

beforeEach(() => {
  fetchCalls = [];
  FakeApplePaySession.sessions = [];
  globalThis.window = {
    ApplePaySession: FakeApplePaySession,
    location: { href: '/checkout/select-payment', reload: () => assert.fail('the page was reloaded') },
  };
  globalThis.fetch = async (url, init) => {
    fetchCalls.push({ url, init });

    return { json: async () => RESPONSES[url] };
  };
});

const { default: ApplePay } = await import('./apple-pay_controller.js');

function fakeApplePayButton() {
  const listeners = [];

  return {
    listeners,
    dataset: { ...ROUTES },
    classList: { add: () => {} },
    addEventListener: (type, listener) => listeners.push(listener),
  };
}

async function beginSession() {
  const button = fakeApplePayButton();
  const element = {
    style: {},
    querySelector: (selector) => (selector === 'apple-pay-button' ? button : null),
  };
  const controller = new ApplePay(element, {
    paymentInputId: 'sylius_shop_checkout_select_payment_payments_0_method_0',
    settings: { currencyCode: 'EUR', total: { label: 'Fashion Web Store', type: 'final', amount: 42.5 } },
    notice: 'Apple Pay is not available',
  });
  controller.connect();

  assert.equal(button.listeners.length, 1);
  await button.listeners[0]({ currentTarget: button });
  assert.equal(FakeApplePaySession.sessions.length, 1);

  return FakeApplePaySession.sessions[0];
}

test('merchantValidationPostsToThePrepareRoute', async () => {
  const session = await beginSession();

  await session.onvalidatemerchant({});

  assert.deepEqual(fetchCalls, [{
    url: ROUTES.validateMerchantRoute,
    init: { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' } },
  }]);
  assert.deepEqual(session.calls.at(-1), ['completeMerchantValidation', { id: 'merchant-session' }]);
});

test('paymentAuthorizationPostsTheAppleTokenAsJsonToTheCompleteRoute', async () => {
  const session = await beginSession();
  const token = { paymentData: 'APPLE_PAYMENT_DATA_BLOB' };

  await session.onpaymentauthorized({ payment: { token } });

  assert.deepEqual(fetchCalls, [{
    url: ROUTES.paymentAuthorizedRoute,
    init: {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
      body: JSON.stringify({ token }),
    },
  }]);
  assert.deepEqual(session.calls.at(-1), ['completePayment', { status: FakeApplePaySession.STATUS_SUCCESS }]);
  assert.equal(window.location.href, '/order/thank-you');
});

test('cancelPostsToTheCancelRoute', async () => {
  const session = await beginSession();

  await session.oncancel({});

  assert.deepEqual(fetchCalls, [{
    url: ROUTES.sessionCancelRoute,
    init: { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' } },
  }]);
  assert.equal(window.location.href, '/checkout/select-payment');
});
