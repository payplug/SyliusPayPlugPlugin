import { Controller } from '@hotwired/stimulus';

import { amountToShow, quantityFromField } from './scalapay-product-widget_logic.js';

const QUANTITY_FIELD = '[id*="cartItem_quantity"]';
const INPUT_DEBOUNCE_MS = 300;

/*
 * Shows the Scalapay widget of the product page for unit price x the quantity of the add-to-cart
 * form, and hides it outside the amount range or while the quantity is not valid. The unit price
 * value is rendered again by the server when the variant changes.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
  static values = {
    unitAmount: Number,
    minAmount: Number,
    maxAmount: Number,
  };

  connect() {
    this.onInput = (event) => {
      if (!isQuantityField(event.target)) {
        return;
      }

      clearTimeout(this.inputTimer);
      this.inputTimer = setTimeout(() => this.update(), INPUT_DEBOUNCE_MS);
    };
    this.onChange = (event) => {
      if (!isQuantityField(event.target)) {
        return;
      }

      clearTimeout(this.inputTimer);
      this.update();
    };

    document.addEventListener('input', this.onInput);
    document.addEventListener('change', this.onChange);
    this.update();
  }

  disconnect() {
    clearTimeout(this.inputTimer);
    document.removeEventListener('input', this.onInput);
    document.removeEventListener('change', this.onChange);
  }

  unitAmountValueChanged() {
    this.update();
  }

  update() {
    const widget = this.element.querySelector('scalapay-widget');

    if (!widget || !this.hasUnitAmountValue) {
      return;
    }

    const amount = amountToShow({
      unitAmount: this.unitAmountValue,
      quantity: quantityFromField(document.querySelector(QUANTITY_FIELD)),
      minAmount: this.hasMinAmountValue ? this.minAmountValue : null,
      maxAmount: this.hasMaxAmountValue ? this.maxAmountValue : null,
      separator: widget.getAttribute('amount-separator'),
    });

    if (amount === null) {
      widget.style.display = 'none';

      return;
    }

    if (widget.getAttribute('amount') !== amount) {
      widget.setAttribute('amount', amount);
    }
    // After a quantity change, the Sylius Live re-render of the product block can leave an empty
    // style="" attribute on the shown tag, as seen in a browser. It has no visual effect on the
    // widget, which is what the CCD2 rule guards, so it is left as is.
    widget.removeAttribute('style');
  }
}

function isQuantityField(target) {
  return target instanceof Element && target.matches(QUANTITY_FIELD);
}
