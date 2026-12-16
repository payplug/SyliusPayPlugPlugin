import { beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';
import { register } from 'node:module';

/*
 * Stand-ins for the browser-only dependencies of the controller. The tests give it its element and
 * targets themselves.
 */
const stubs = {
  '@hotwired/stimulus': 'data:text/javascript,export class Controller {}',
  webfontloader: 'data:text/javascript,export default { load() {} }',
};
const loader = `const stubs = ${JSON.stringify(stubs)};
export async function resolve(specifier, context, nextResolve) {
  return specifier in stubs ? { url: stubs[specifier], shortCircuit: true } : nextResolve(specifier, context);
}`;
register(`data:text/javascript,${encodeURIComponent(loader)}`);

const { default: IntegratedPayment } = await import('./integrated-payment_controller.js');

const INIT_URL = '/en_US/payplug/integrated-payment/init/42';
const GENERIC = 'generic message';
const ALREADY_PAID = 'already paid message';

class FakeElement {
  constructor(...classes) {
    const names = new Set(classes);
    this.textContent = '';
    this.classList = {
      add: (name) => names.add(name),
      remove: (name) => names.delete(name),
      contains: (name) => names.has(name),
      toggle: (name, force = !names.has(name)) => (force ? names.add(name) : names.delete(name)),
    };
  }

  set innerHTML(value) {
    assert.fail('innerHTML must not be used');
  }
}

function fakeApi() {
  const listeners = {};

  return {
    paid: [],
    pay(...parameters) {
      this.paid.push(parameters);
    },
    validateForm() {},
    onValidateForm: (listener) => (listeners.validate = listener),
    onCompleted: (listener) => (listeners.completed = listener),
    submit: (isFormValid = true) => listeners.validate({ isFormValid }),
    complete: (event) => listeners.completed(event),
  };
}

function mount(params = {}) {
  const page = {
    loader: new FakeElement('sylius-shop-loader', 'd-none'),
    alert: new FakeElement('payplugIntegratedPayment__error--hide'),
    token: { value: '' },
    submitted: 0,
    api: fakeApi(),
  };
  const container = { querySelector: (selector) => (selector === '.sylius-shop-loader' ? page.loader : null) };

  globalThis.payplug_integrated_payment_params = {
    csrf_token: 'the-csrf-token',
    routes: { init_payment: INIT_URL },
    error: { generic: GENERIC, order_already_paid: ALREADY_PAID },
    ...params,
  };
  globalThis.document = { querySelector: () => page.token };

  const controller = new IntegratedPayment();
  Object.assign(controller, {
    element: { querySelector: () => null },
    hasContainerTarget: true,
    containerTarget: container,
    hasErrorTarget: true,
    errorTarget: page.alert,
    form: { submit: () => (page.submitted += 1) },
    options: { api: page.api, save_card: false },
  });
  controller.bindEvents();

  return { ...page, page, controller };
}

const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
const html = (status) => new Response('<!DOCTYPE html><h1>Error</h1>', { status, headers: { 'Content-Type': 'text/html' } });

let requests;

function givenAnswers(...answers) {
  requests = [];
  globalThis.fetch = async (url, options) => {
    requests.push({ url, options });
    const answer = answers.shift();
    if (answer instanceof Error) {
      throw answer;
    }

    return answer;
  };
}

beforeEach(() => {
  globalThis.window = { Payplug: { Scheme: { AUTO: 'auto' } } };
  console.error = () => {};
});

function assertLoading({ loader }, expected) {
  assert.equal(loader.classList.contains('d-none'), !expected);
}

function assertMessage({ alert }, expected) {
  assert.equal(alert.textContent, expected);
  assert.equal(alert.classList.contains('payplugIntegratedPayment__error--hide'), expected === '');
}

function assertFailed(mounted, message) {
  assert.deepEqual(mounted.api.paid, []);
  assertLoading(mounted, false);
  assertMessage(mounted, message);
}

test('validFormPaysTheCreatedPaymentAndKeepsTheLoader', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }));
  const mounted = mount();

  await mounted.api.submit();

  assert.deepEqual(mounted.api.paid, [['pay_1', 'auto', { save_card: false }]]);
  assertLoading(mounted, true);
  assertMessage(mounted, '');
});

test('csrfTokenIsPostedInTheBodyAndNotInTheUrl', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }));

  await mount().api.submit();

  assert.equal(requests[0].url, INIT_URL);
  assert.equal(requests[0].options.method, 'POST');
  assert.equal(new URLSearchParams(requests[0].options.body).get('_csrf_token'), 'the-csrf-token');
});

test('nothingIsPostedAsTokenWhenThePageHasNone', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }));

  await mount({ csrf_token: undefined }).api.submit();

  assert.equal(String(requests[0].options.body), '');
});

test('invalidFormDoesNothing', async () => {
  givenAnswers();
  const mounted = mount();

  await mounted.api.submit(false);

  assert.equal(requests.length, 0);
  assertFailed(mounted, '');
});

test('alreadyPaidOrderIsToldApart', async () => {
  givenAnswers(json(409, { error: 'order_already_paid' }));
  const mounted = mount();

  await mounted.api.submit();

  assertFailed(mounted, ALREADY_PAID);
});

const genericFailures = {
  notPayable409: () => json(409, { error: 'payment_not_payable' }),
  invalidCsrfToken403: () => json(403, { error: 'invalid_csrf_token' }),
  statusUnavailable503: () => json(503, { error: 'payment_status_unavailable' }),
  html400: () => html(400),
  html404: () => html(404),
  htmlWithStatus200: () => html(200),
  networkError: () => new TypeError('Failed to fetch'),
  missingPaymentId: () => json(201, {}),
  emptyPaymentId: () => json(201, { payment_id: '' }),
  nullBody: () => json(201, null),
  paymentIdOnAnErrorStatus: () => json(500, { payment_id: 'pay_1' }),
};

for (const [name, answer] of Object.entries(genericFailures)) {
  test(`${name}ShowsTheGenericMessage`, async () => {
    givenAnswers(answer());
    const mounted = mount();

    await mounted.api.submit();

    assertFailed(mounted, GENERIC);
  });
}

test('sdkThrowingOnPayShowsTheGenericMessage', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }));
  const mounted = mount();
  mounted.api.pay = () => {
    throw new Error('SDK failure');
  };

  await mounted.api.submit();

  assertFailed(mounted, GENERIC);
});

test('sdkErrorOnCompletionShowsTheGenericMessageWithoutSubmitting', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }));
  const mounted = mount();

  await mounted.api.submit();
  mounted.api.complete({ error: { name: 'DECLINED' } });

  assertLoading(mounted, false);
  assertMessage(mounted, GENERIC);
  assert.equal(mounted.page.submitted, 0);
});

test('completionSubmitsTheFormWithTheToken', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }));
  const mounted = mount();

  await mounted.api.submit();
  mounted.api.complete({ token: 'the-token' });

  assert.equal(mounted.token.value, 'the-token');
  assert.equal(mounted.page.submitted, 1);
  assertLoading(mounted, true);
});

test('retryClearsTheMessageWhileLoadingThenPays', async () => {
  givenAnswers(html(404), json(201, { payment_id: 'pay_2' }));
  const mounted = mount();
  await mounted.api.submit();
  assertFailed(mounted, GENERIC);

  const retry = mounted.api.submit();
  assertLoading(mounted, true);
  assertMessage(mounted, '');
  await retry;

  assert.deepEqual(mounted.api.paid.map(([id]) => id), ['pay_2']);
  assertLoading(mounted, true);
});

test('secondSubmitDuringTheRequestIsIgnored', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }), json(201, { payment_id: 'pay_2' }));
  const mounted = mount();

  await Promise.all([mounted.api.submit(), mounted.api.submit()]);

  assert.equal(requests.length, 1);
  assert.equal(mounted.api.paid.length, 1);
  assertLoading(mounted, true);
});

test('secondSubmitWhileTheSdkProcessesThePaymentKeepsTheSamePayment', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }), json(201, { payment_id: 'pay_2' }));
  const mounted = mount();

  await mounted.api.submit();
  await mounted.api.submit();

  assert.equal(requests.length, 1);
  assert.deepEqual(mounted.api.paid.map(([id]) => id), ['pay_1', 'pay_1']);
});

test('retryAfterAnSdkErrorRequestsANewPayment', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }), json(201, { payment_id: 'pay_2' }));
  const mounted = mount();

  await mounted.api.submit();
  mounted.api.complete({ error: {} });
  await mounted.api.submit();

  assert.equal(requests.length, 2);
  assert.deepEqual(mounted.api.paid.map(([id]) => id), ['pay_1', 'pay_2']);
});

test('retryAfterTheSdkThrewRequestsANewPayment', async () => {
  givenAnswers(json(201, { payment_id: 'pay_1' }), json(201, { payment_id: 'pay_2' }));
  const mounted = mount();
  const pay = mounted.api.pay;
  mounted.api.pay = () => {
    throw new Error('SDK failure');
  };
  await mounted.api.submit();
  mounted.api.pay = pay;

  await mounted.api.submit();

  assert.equal(requests.length, 2);
  assert.deepEqual(mounted.api.paid.map(([id]) => id), ['pay_2']);
});

test('repeatedSdkErrorsLeaveTheLoaderHidden', () => {
  const mounted = mount();

  mounted.api.complete({ error: {} });
  mounted.api.complete({ error: {} });

  assertLoading(mounted, false);
});

test('paymentOfThePageIsPaidWithoutARequest', async () => {
  givenAnswers();
  const mounted = mount({ payment_id: 'pay_page' });

  await mounted.api.submit();

  assert.equal(requests.length, 0);
  assert.deepEqual(mounted.api.paid, [['pay_page', 'auto', { save_card: false }]]);
});

test('retryAfterTheSdkRefusedThePaymentOfThePageAsksForANewOne', async () => {
  givenAnswers(json(201, { payment_id: 'pay_2' }));
  const mounted = mount({ payment_id: 'pay_page' });

  await mounted.api.submit();
  mounted.api.complete({ error: {} });
  await mounted.api.submit();

  assert.deepEqual(mounted.api.paid.map(([id]) => id), ['pay_page', 'pay_2']);
});

test('themeTemplateWithoutMessagesOrAlertStillHidesTheLoader', async () => {
  givenAnswers(json(409, { error: 'order_already_paid' }));
  const mounted = mount({ error: undefined });
  mounted.controller.hasErrorTarget = false;

  await mounted.api.submit();

  assertFailed(mounted, '');
});
