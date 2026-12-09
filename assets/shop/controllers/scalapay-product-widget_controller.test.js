import { afterEach, beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';
import { register } from 'node:module';

/*
 * Stand-in for the Stimulus base class: gives the controller its element and, like Stimulus, the
 * `<name>Value` and `has<Name>Value` properties of its static values, calling `<name>ValueChanged`
 * when a value is set.
 */
class Controller {
  constructor(element, values) {
    this.element = element;

    for (const name of Object.keys(this.constructor.values ?? {})) {
      const capitalized = `${name[0].toUpperCase()}${name.slice(1)}`;

      Object.defineProperty(this, `${name}Value`, {
        get: () => values[name],
        set: (value) => {
          const previous = values[name];
          values[name] = value;
          this[`${name}ValueChanged`]?.(value, previous);
        },
      });
      Object.defineProperty(this, `has${capitalized}Value`, { get: () => values[name] !== undefined });
    }
  }
}

const stimulusUrl = `data:text/javascript,${encodeURIComponent(`export ${Controller}`)}`;
const loader = `export async function resolve(specifier, context, nextResolve) {
  return specifier === '@hotwired/stimulus' ? { url: ${JSON.stringify(stimulusUrl)}, shortCircuit: true } : nextResolve(specifier, context);
}`;
register(`data:text/javascript,${encodeURIComponent(loader)}`);

class FakeStyle {
  constructor(element) {
    this.element = element;
  }

  get display() {
    const match = /display:\s*([^;]+)/.exec(this.element.getAttribute('style') ?? '');

    return match === null ? '' : match[1].trim();
  }

  set display(value) {
    if (value === '' && !this.element.hasAttribute('style')) {
      return;
    }

    this.element.setAttribute('style', value === '' ? '' : `display: ${value};`);
  }
}

class FakeElement {
  constructor(tagName, attributes = {}, children = []) {
    this.tagName = tagName;
    this.attributes = new Map(Object.entries(attributes));
    this.children = children;
    this.style = new FakeStyle(this);
  }

  getAttribute(name) {
    return this.attributes.has(name) ? this.attributes.get(name) : null;
  }

  setAttribute(name, value) {
    this.attributes.set(name, String(value));
  }

  removeAttribute(name) {
    this.attributes.delete(name);
  }

  hasAttribute(name) {
    return this.attributes.has(name);
  }

  matches(selector) {
    const match = /^\[id\*="([^"]+)"\]$/.exec(selector);

    return match !== null && (this.getAttribute('id') ?? '').includes(match[1]);
  }

  querySelector(selector) {
    return this.children.find((child) => child.tagName === selector) ?? null;
  }
}

function fakeClock() {
  const timers = new Map();
  let now = 0;
  let nextId = 1;

  return {
    timers,
    setTimeout: (callback, delay) => {
      timers.set(nextId, { callback, runAt: now + delay });

      return nextId++;
    },
    clearTimeout: (id) => timers.delete(id),
    tick: (milliseconds) => {
      now += milliseconds;
      [...timers]
        .filter(([, timer]) => timer.runAt <= now)
        .sort(([, a], [, b]) => a.runAt - b.runAt)
        .forEach(([id, timer]) => timers.delete(id) && timer.callback());
    },
  };
}

globalThis.Element = FakeElement;

const realTimers = { setTimeout: globalThis.setTimeout, clearTimeout: globalThis.clearTimeout };
let clock;

beforeEach(() => {
  clock = fakeClock();
  globalThis.setTimeout = clock.setTimeout;
  globalThis.clearTimeout = clock.clearTimeout;
});

afterEach(() => Object.assign(globalThis, realTimers));

const { default: ScalapayProductWidget } = await import('./scalapay-product-widget_controller.js');

function fakeDocument(quantityField) {
  const listeners = { input: new Set(), change: new Set() };

  return {
    listeners,
    addEventListener: (type, listener) => listeners[type].add(listener),
    removeEventListener: (type, listener) => listeners[type].delete(listener),
    querySelector: (selector) => (quantityField?.matches(selector) ? quantityField : null),
    dispatch: (type, target) => [...listeners[type]].forEach((listener) => listener({ type, target })),
  };
}

function mount({ unitAmount = 3000, quantity = '1' } = {}) {
  const quantityField = new FakeElement('input', { id: 'sylius_shop_add_to_cart_cartItem_quantity' });
  quantityField.value = quantity;
  const widget = new FakeElement('scalapay-widget', { 'amount-separator': '.', style: 'display:none' });
  const document = fakeDocument(quantityField);
  globalThis.document = document;

  const controller = new ScalapayProductWidget(new FakeElement('div', {}, [widget]), {
    unitAmount,
    minAmount: 5000,
    maxAmount: 150000,
  });
  controller.connect();

  return { controller, widget, quantityField, document };
}

function assertShown(widget, amount) {
  assert.equal(widget.getAttribute('amount'), amount);
  assert.equal(widget.hasAttribute('style'), false);
}

function assertHidden(widget) {
  assert.equal(widget.style.display, 'none');
}

test('connectShowsUnitPriceTimesQuantityWithoutStyleAttribute', () => {
  const { widget } = mount({ quantity: '2' });

  assertShown(widget, '60.00');
});

test('connectKeepsTheWidgetHiddenWhenTheTotalIsBelowTheMinimum', () => {
  const { widget } = mount();

  assertHidden(widget);
  assert.equal(widget.getAttribute('amount'), null);
});

test('connectListensToInputAndChangeOnce', () => {
  const { document } = mount();

  assert.equal(document.listeners.input.size, 1);
  assert.equal(document.listeners.change.size, 1);
});

test('changeOfTheQuantityUpdatesAtOnce', () => {
  const { widget, quantityField, document } = mount();

  quantityField.value = '2';
  document.dispatch('change', quantityField);

  assertShown(widget, '60.00');
});

test('quantityBackBelowTheMinimumHidesAndShowsAgainWithoutStyleAttribute', () => {
  const { widget, quantityField, document } = mount({ quantity: '2' });

  quantityField.value = '1';
  document.dispatch('change', quantityField);
  assertHidden(widget);

  quantityField.value = '3';
  document.dispatch('change', quantityField);
  assertShown(widget, '90.00');
});

test('invalidQuantityHidesTheWidget', () => {
  const { widget, quantityField, document } = mount({ quantity: '2' });

  quantityField.value = 'abc';
  document.dispatch('change', quantityField);

  assertHidden(widget);
});

test('inputUpdatesAfter300ms', () => {
  const { widget, quantityField, document } = mount();

  quantityField.value = '2';
  document.dispatch('input', quantityField);
  assertHidden(widget);

  clock.tick(299);
  assertHidden(widget);

  clock.tick(1);
  assertShown(widget, '60.00');
});

test('eachInputRestartsTheDelay', () => {
  const { widget, quantityField, document } = mount();

  quantityField.value = '2';
  document.dispatch('input', quantityField);
  clock.tick(200);
  quantityField.value = '3';
  document.dispatch('input', quantityField);
  clock.tick(200);
  assertHidden(widget);

  clock.tick(100);
  assertShown(widget, '90.00');
});

test('changeCancelsThePendingInput', () => {
  const { widget, quantityField, document } = mount();

  quantityField.value = '2';
  document.dispatch('input', quantityField);
  document.dispatch('change', quantityField);
  assertShown(widget, '60.00');

  quantityField.value = '1';
  clock.tick(300);
  assertShown(widget, '60.00');
});

test('eventsOfOtherFieldsAreIgnored', () => {
  const { widget, quantityField, document } = mount();
  const otherField = new FakeElement('input', { id: 'newsletter_email' });

  quantityField.value = '2';
  document.dispatch('input', otherField);
  document.dispatch('change', otherField);
  document.dispatch('change', { id: 'not-an-element' });
  clock.tick(300);

  assertHidden(widget);
});

test('variantChangeRecomputesWithTheNewUnitPrice', () => {
  const { controller, widget } = mount({ quantity: '2' });

  controller.unitAmountValue = 2000;
  assertHidden(widget);

  controller.unitAmountValue = 2500;
  assertShown(widget, '50.00');
});

test('disconnectRemovesTheListeners', () => {
  const { controller, widget, quantityField, document } = mount();

  controller.disconnect();
  assert.equal(document.listeners.input.size, 0);
  assert.equal(document.listeners.change.size, 0);

  quantityField.value = '2';
  document.dispatch('change', quantityField);
  assertHidden(widget);
});

test('disconnectCancelsThePendingInput', () => {
  const { controller, widget, quantityField, document } = mount();

  quantityField.value = '2';
  document.dispatch('input', quantityField);
  controller.disconnect();
  assert.equal(clock.timers.size, 0);
  clock.tick(300);

  assertHidden(widget);
});
