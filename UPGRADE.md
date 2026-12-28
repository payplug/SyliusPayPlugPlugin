# Deprecations

## The Payum wiring — removal planned for early 2027

The plugin no longer uses Payum. The live payment flow is Sylius 2.x command/response providers,
declared in `config/services.yaml` and implemented in `src/Command/Handler/`.

The Payum code left in the tree is inert: `PayPlugSyliusPayPlugExtension::load()` does not load
`config/services/gateway.xml`, which holds the only `payum.gateway_factory_builder` tags, so no
Payum gateway is ever registered for the `payplug*` factory names. The actions in `src/Action/` are
still tagged `payum.action` in the compiled container (via `#[AutoconfigureTag]` attributes on the
classes), but with no gateway to attach to they are never executed.

The following are deprecated and **will be removed permanently in early 2027**:

- `PayPlug\SyliusPayPlugPlugin\Action\CaptureAction`
- `PayPlug\SyliusPayPlugPlugin\Action\StatusAction`
- `PayPlug\SyliusPayPlugPlugin\Action\NotifyAction`
- `PayPlug\SyliusPayPlugPlugin\Action\ConvertPaymentAction`
- `PayPlug\SyliusPayPlugPlugin\Action\Api\ApiAwareTrait::setApi()` (the trait's `$payPlugApiClient`
  property is **not** deprecated — it is still used by `Controller\OneClickAction`)
- `PayPlug\SyliusPayPlugPlugin\Gateway\AbstractGatewayFactory::populateConfig()` (the class itself
  is **not** deprecated — it remains the home of `FACTORY_NAME`, `FACTORY_TITLE` and
  `BASE_CURRENCY_CODE`)
- `config/services/gateway.xml`

**If you do not import `config/services/gateway.xml` in your own application, this affects you in no
way** — none of the above runs today, and there is nothing to migrate.

If you *do* import it to keep using Payum, that escape hatch stops working at the removal date. Move
to the command handlers in `src/Command/Handler/` before then.

# PPRO display eligibility: Bancontact, Wero, Scalapay (PRE-3677)

Bancontact, Wero and Scalapay are now shown at checkout only for the cart amounts and billing
countries PayPlug accepts for them, narrowed by the merchant on the payment method page. The
PayPlug limits are stored in each payment method's gateway config (`payment_method` key); once
stored, the checkout no longer reads the PayPlug API for these methods.

What changes for a merchant already in production, in this order:

1. **The Scalapay minimum/maximum amount override is carried over.** Until the PayPlug limits are
   first captured, the former `min_amount` and `max_amount` keys of a Scalapay gateway config keep
   narrowing the checkout. At the first capture they become the merchant range, adjusted to the
   PayPlug limits if they no longer fit (the payment method page then shows a notice), unless the
   merchant entered a range in the meantime. They are not read again afterwards.
2. **Until the PayPlug limits are first captured, these methods are filtered live from the PayPlug
   account**, by amount and billing country, as before the upgrade, and by the merchant settings
   already saved (including the former Scalapay range). The limits are captured when the payment method page is opened in the
   admin, after an OAuth (re)connection, after a save that switches the LIVE mode, or after a payment
   refused by PayPlug for its country or amount. To capture them right after the upgrade, run once:

   ```bash
   bin/console payplug:ppro:refresh
   ```

   Payment methods not connected to a PayPlug account yet are reported as skipped. The command exits
   with a non-zero code if a connected payment method could not be refreshed (see the `payplug` log
   channel); run it again once PayPlug is reachable.
3. Every country allowed by PayPlug is accepted by default, and the merchant range is empty, which
   means "the PayPlug limits" (shown as the placeholder of the minimum and maximum fields). At least one country must stay selected, and an amount outside the PayPlug limits
   is refused when saving (the payment method is no longer saved and disabled instead).
4. **Fallback.** Without stored limits, with stored limits that cannot be read, or with limits fetched
   in the other environment (TEST vs LIVE, when the refresh after a switch failed), the payment
   method is filtered live from the PayPlug account and by the merchant settings; if the account
   cannot be read either, it is
   shown and PayPlug arbitrates at payment time: this feature never blocks the checkout. When
   PayPlug refuses a payment for its billing country or amount, the limits are refreshed and the
   customer is sent back to the order page to choose another payment method; the payment request
   response data carries `redirect_url` and `error` for headless frontends.
5. The stored limits move only on the events listed in point 2, not on a schedule. The admin page and
   a refused payment reuse limits refreshed less than 5 minutes ago instead of calling PayPlug again.
   An empty minimum or maximum, like a selection of every country, follows PayPlug's changes. A value
   the merchant entered is kept, and only adjusted when PayPlug narrows its limits below it. When none
   of the merchant's countries is allowed any more, the method is hidden until new countries are
   selected (a warning is shown on the payment method page). A method
   PayPlug reports as not enabled is hidden for 24 hours after the last refresh; past that, it is
   shown again and PayPlug decides at payment time.
6. A logout from PayPlug clears the stored PayPlug limits (the merchant range and countries are
   kept), so a reconnection to another PayPlug account never filters with the previous account's
   limits. If the limits cannot be captured right after a connection, a warning is shown.

For anyone extending the plugin:

| Removed / changed | Replacement |
| --- | --- |
| `Gateway\Form\Extension\ScalapayGatewayConfigurationTypeExtension` | `Gateway\Form\Extension\PproEligibilityTypeExtension`, on the Bancontact, Wero and Scalapay configuration types |
| `Gateway\Validator\Constraints\IsScalapayAmountRangeValid` and its validator | `Ppro\PproConfigurationValidator`, run by `PaymentMethodTypeExtension` before the save |
| `ScalapayGatewayFactory::MIN_AMOUNT`, `ScalapayGatewayFactory::MAX_AMOUNT` | **deprecated**, read once to carry the range over; removal planned with the next major |
| Twig hook `amount_range` and `admin/payment_method/form/scalapay_amount_range.html.twig` | hook `ppro_eligibility`, `admin/payment_method/form/ppro_eligibility.html.twig` |
| Translation keys `ui.scalapay_gateway_config.*` (messages), `payplug_scalapay.min_amount_greater_than_max` and `payplug_scalapay.amount_out_of_authorized_range` (validators) | `ui.ppro.*` (messages), `ppro.*` (validators) |
| `SupportedMethodsProvider::__construct()` | now also takes a `PproEligibilityChecker` and an `AccountAllowedCountriesResolver` |
| `PproConfigurationRefresherInterface` | `refreshIfStale()` added next to `refresh()` |
| `CapturePaymentRequestHandler::__construct()` | now also takes the PPRO refresher, the refusal classifier, `sylius_shop.provider.order_pay.final_url` and the request stack |
| `UnifiedAuthenticationController::__construct()`, `PostSavePaymentMethodEventListener::__construct()` | now also take a `PproConfigurationRefresherInterface` |

The admin form uses a new Stimulus controller, `@payplug/sylius-payplug-plugin/ppro-eligibility`
(declared in `assets/package.json` and `assets/controllers.json`). If your application lists the
plugin's controllers in its own admin `assets/admin/controllers.json`, add it there, otherwise the
live validation of the form never runs (the save is still validated on the server):

```json
{
    "controllers": {
        "@payplug/sylius-payplug-plugin": {
            "ppro-eligibility": {
                "enabled": true,
                "fetch": "lazy"
            }
        }
    }
}
```

Then rebuild the admin assets.

# Scalapay widget (PRE-3606)

The Scalapay widget (v5, the version compliant with the consumer credit rules applying from
20 November 2026) can be shown on the product page, the cart page and under the Scalapay payment
method at checkout, once the merchant turns it on. How it works is described on the
[Scalapay widget](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Scalapay-Widget) page of the wiki.

What to do on upgrade:

1. **Run `bin/console payplug:ppro:refresh` once.** A Scalapay payment method saved before the upgrade
   has no merchant token until its limits are refreshed, and shows no widget until then.
2. **Nothing changes on an existing shop until the merchant turns a page on** (widget off by default),
   in the **Scalapay widget** block of the Scalapay payment method page. **A custom theme that
   displays the cart or order total elsewhere than the Sylius 2 default shop theme must set its own
   amount selectors** there. The product page needs none: it uses the unit price times the quantity
   field (`cartItem_quantity`, or 1 if absent).
3. **A QA setup must set `PAYPLUG_OAUTH_BASE_URL`** to the OAuth URL of the QA platform: the widget is
   rendered with `environment="integration"` whenever the plugin is connected to a PayPlug platform
   other than production. `PAYPLUG_OAUTH_BASE_URL` defaults to the production platform.
4. **A shop layout that does not render the `sylius_shop.base.head` hook must load the widget
   script itself, and a Content Security Policy must allow the host it is served from** (see
   [Script loading](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Scalapay-Widget#script-loading)).
5. **A shop that lists the plugin's controllers in its own `assets/shop/controllers.json` must add
   `scalapay-product-widget`**, otherwise the product page widget is never shown:

   ```json
   {
       "controllers": {
           "@payplug/sylius-payplug-plugin": {
               "scalapay-product-widget": {
                   "enabled": true,
                   "fetch": "lazy"
               }
           }
       }
   }
   ```

   Then rebuild the shop assets.

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `Ppro\PproConfig::__construct()` | new optional last argument `?string $merchantToken = null`; `toArray()` adds `merchant_token` when it is known |
| `Auth\GatewayConnectionRevoker` | a logout also clears the stored merchant token |
| `Scalapay\ScalapayWidgetResolver`, `Scalapay\ScalapayWidgetSettings`, `Scalapay\ScalapayWidgetEnvironment`, `Twig\ScalapayWidgetExtension` | Twig functions `payplug_scalapay_product_widget()` (returns a `Scalapay\ScalapayProductWidget`), `payplug_scalapay_cart_widget()`, `payplug_scalapay_checkout_widget()`, `payplug_scalapay_widget_script_required()` |
| `Gateway\Form\Extension\ScalapayWidgetTypeExtension` | fields `scalapay_widget_<page>` on the Scalapay configuration type, and `scalapay_widget_<page>_amount_selector` for the cart and checkout pages; admin hook `scalapay_widget` |
| Shop Twig hooks | `sylius_shop.base.head` (`payplug_scalapay_widget_script`), `pay_with_scalapay` on the product summary and cart hooks, `scalapay_widget` on `sylius_shop.shared.form.select_payment.payment.choice.payplug_scalapay` |
| Cart templates `shop/scalapay/cart/widget.html.twig` and `shop/oney/cart/pay_with_oney.html.twig` | each always renders its container, `<div id="payplug-cart-scalapay">` and `<div id="payplug-cart-oney">`, empty when the block is not shown, so that the Sylius cart Live Component keeps the checkout button when a block appears or disappears. A theme CSS or JS selector that expects `scalapay-widget` or `.oney-info` to be a direct child of the right column of the cart must be adjusted. A theme or application that overrides either template must also always render its container, empty when the block is not shown, otherwise the cart checkout button can still disappear when the widget appears or disappears |
| `templates/shared/form/select_payment/payment/choice.html.twig` | renders, for each payment method, the hookables of `sylius_shop.shared.form.select_payment.payment.choice.<factory_name>` together with those of `choice`, ordered by priority (the Scalapay widget, priority -100, comes after the payment card, `details` at 0), and adds `parent_form` to the `form` and `method` context. This is what the Sylius template does from 2.0.8; on Sylius 2.0.0 to 2.0.7 it is an addition |
| Hooks of your own on `sylius_shop.shared.form.select_payment.payment.choice.<factory_name>` | are now rendered by the plugin template, on every supported Sylius version |

# Apple Pay routes (PRE-3958)

The three Apple Pay routes now identify the order by its token (`tokenValue`) instead of its id, as
the Sylius order page does. Their names are unchanged (for their HTTP method, see the next section):

| Route | Before | Now |
| --- | --- | --- |
| `payplug_shop_checkout_apple_prepare` | `/payplug/apple-pay/prepare/{id}` | `/payplug/apple-pay/prepare/{tokenValue}` |
| `payplug_shop_checkout_apple_confirm` | `/payplug/apple-pay/complete/{id}` | `/payplug/apple-pay/complete/{tokenValue}` |
| `payplug_shop_checkout_apple_cancel` | `/payplug/apple-pay/cancel/{id}` | `/payplug/apple-pay/cancel/{tokenValue}` |

Access to the three routes is granted to whoever holds the order token (a bearer token, as on
`sylius_shop_order_show`); it is not tied to the logged-in customer. A caller without the order
token, logged in or not, gets a 404 and nothing is changed.

On a channel with an enabled Apple Pay payment method, a token is now assigned to the cart when the
payment step is displayed, instead of when the order is placed.

What to do on upgrade:

- **If your theme overrides `@PayPlugSyliusPayPlugPlugin/shop/select_payment/_apple_pay.html.twig`**,
  generate the three routes with `{'tokenValue': order.tokenValue}` instead of `{'id': order.id}`:
  the old parameter no longer matches the routes and the page fails to render.
- If your own code calls these routes, pass the order token instead of the order id.

The three routes also refuse an order that is already paid, with their usual JSON failure
(`success: false`, 200 for `prepare` and `cancel`, 400 for `complete`), whose `data.returnUrl` is the
order page, or the front `return_url` with `payplug_status=failed` when one is given. A failed
`complete` no longer returns the exception message in `data.message`.

# Apple Pay routes: POST only (PRE-3980)

The three Apple Pay routes change the order and its payment, so they now accept POST only. A request
with any other method (GET, HEAD, PUT, PATCH, DELETE, OPTIONS) is answered `405 Method Not Allowed`
with an `Allow: POST` header by the router, before the controller runs, and changes nothing:

| Route | Before | Now |
| --- | --- | --- |
| `payplug_shop_checkout_apple_prepare` | `GET`, `POST` | `POST` |
| `payplug_shop_checkout_apple_confirm` | `GET`, `POST` | `POST` |
| `payplug_shop_checkout_apple_cancel` | `GET`, `POST` | `POST` |

The plugin's `apple-pay` Stimulus controller, used by
`@PayPlugSyliusPayPlugPlugin/shop/select_payment/_apple_pay.html.twig`, already calls the three
routes with POST: a checkout using them needs no change.

What to do on upgrade:

- **If your theme JS or a script calls these routes with GET**, call them with POST on the same URL,
  as the plugin's Stimulus controller does. `complete` requires the Apple Pay payment token in the
  JSON body `{"token": <Apple Pay payment token>}`, which the plugin's script sends with
  `Content-Type: application/json`. The script also sends the header
  `X-Requested-With: XMLHttpRequest`, which the routes do not require.
- A monitor must not call these routes: they change the order and its payment.

Limiting the routes to POST is not a CSRF protection: whoever holds the order token can still send
them a POST, from a form on another site as well. A CSRF token bound to the order, as on the
Integrated Payment initialisation route (see the next section), is planned for a later version.

# Integrated Payment initialisation route (PRE-3978)

The route `payplug_sylius_integrated_payment_init`
(`/{_locale}/payplug/integrated-payment/init/{paymentMethodId}`) now accepts `POST` only, the method
the plugin's own JavaScript uses. A `GET` gets a 405.

It also requires a CSRF token bound to the order, in the `_csrf_token` parameter of the request body
(form-encoded, not in the URL). The check is skipped when the application runs with Symfony's CSRF
protection off.

A refusal is a JSON body, without any payment created at PayPlug nor any change to the stored
payment details:

| Status | Body | Reason |
| --- | --- | --- |
| 403 | `{"error": "invalid_csrf_token"}` | the CSRF token is missing, invalid or issued for another order |
| 409 | `{"error": "order_already_paid"}` | the order is already paid |
| 409 | `{"error": "payment_not_payable"}` | the last payment of the order is not in the `cart` or `new` state, or its PayPlug payment is already paid or authorized |
| 503 | `{"error": "payment_status_unavailable"}` | the payment already has a PayPlug payment whose status could not be read |

What to do on upgrade:

- **If your theme overrides `@PayPlugSyliusPayPlugPlugin/shop/integrated/index.html.twig`**, Integrated
  Payment stops working until the template gives the token to the script. Add, before the `<script>`
  that declares `payplug_integrated_payment_params`:

  ```twig
  {% set init_csrf_token = order is defined ? payplug_integrated_payment_csrf_token(order) : null %}
  ```

  and inside `payplug_integrated_payment_params`:

  ```twig
  {% if init_csrf_token is not null %}
  csrf_token: '{{ init_csrf_token|e('js') }}',
  {% endif %}
  error: {
    generic: '{{ 'payplug_sylius_payplug_plugin.ui.integrated_payment.payment_error.generic'|trans|e('js') }}',
    order_already_paid: '{{ 'payplug_sylius_payplug_plugin.ui.integrated_payment.payment_error.order_already_paid'|trans|e('js') }}',
  },
  ```

  and above the `#paid` button, the area where the error messages are shown:

  ```twig
  <div
      class="payplugIntegratedPayment__error payplugIntegratedPayment__error--payment payplugIntegratedPayment__error--hide"
      role="alert"
      {{ stimulus_target('@payplug/sylius-payplug-plugin/integrated-payment', 'error') }}
  ></div>
  ```

  Without `error` or this area the payment still works, but a failure shows no message.
- **If your theme overrides `integrated-payment_controller.js`**, Integrated Payment stops working until
  the script sends the token:

  ```js
  fetch(payplug_integrated_payment_params.routes.init_payment, {
    method: 'POST',
    body: new URLSearchParams({ _csrf_token: payplug_integrated_payment_params.csrf_token ?? '' }),
  });
  ```

  Check the response status before reading `payment_id`: a refusal has no `payment_id`. The
  `toggleLoader()` method of the controller is replaced by `showLoader(isVisible)`.
- If your own code calls this route, do the same, with a token issued by the
  `payplug_integrated_payment_csrf_token(order)` Twig function for the shopper's session.

# Oney missing-information popin: customer of the order (PRE-3977)

The Oney missing-information popin (route `payplug_sylius_oney_complete_info`) now checks the
customer attached to the order before it reads or writes anything. Its route name, path, methods
and form fields are unchanged.

What changes at runtime:

1. **The popin only answers for the visitor's own order**: the order of a customer with an account
   belongs to that customer once logged in, the order of a guest customer belongs to the visitor
   whose session cart it is. Any other request, `GET` or `POST`, is refused and nothing is written:
   a logged-in visitor gets an HTTP 403 (the popin's own script then shows a short error message),
   an anonymous visitor is redirected to the login page. The `tokenValue` query string parameter
   still selects the order, a `tokenValue` in the request body is ignored, and a value that is not
   a string gets an HTTP 400.
2. **An email already used by another customer is refused** when that customer has an account, or
   when the customer of the order has an account: the popin answers HTTP 422 with an error on the
   email field, and nothing is written, including the phone number of the same submission. An
   email used by a guest customer, entered for the order of a guest customer, still attaches the
   order to that guest customer.
3. **Emails are matched without regard to case or surrounding spaces**, on the customer's canonical
   email, as Sylius does at the address step.
4. **A customer with an account who changes their email in the popin logs in with the new email
   from then on.** Sylius copies the customer email into the shop user name on save. The email
   verification state is not reset and no email is sent.

Nothing to do unless a project overrides `CompleteInfoController` or
`templates/shop/select_payment/_oney.html.twig`, calls the route from its own code, or ships its own
translations: the caller must own the order and handle a 422 answer (the popin's own script shows
the returned form, and a short message for any other failure), an overridden `_oney.html.twig` must
pass `errorMessage: 'sylius.ui.unexpected_error_occurred'|trans` to the `oney-payment` Stimulus
controller (otherwise that message is empty), and the new message
`payplug_sylius_payplug_plugin.form.complete_info.email_unavailable` (`messages` domain) must be
translated in any locale the plugin does not ship (en, fr, it).

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `Controller\CompleteInfoController::__construct()` | now `(OneyInvalidDataRetriever, RepositoryInterface $orderRepository, OneyCompleteInfoOwnershipChecker, OneyCompleteInfoEmailHandler, TranslatorInterface)`; `$customerRepository` is dropped (container-built) |
| `Checker\OneyCompleteInfoOwnershipChecker`, `Handler\OneyCompleteInfoEmailHandler`, `Handler\OneyCompleteInfoEmailResult` | new services and enum used by the controller |

# Sylius 2.1 or later (PRE-3864)

Sylius 2.0 is no longer supported: the plugin requires `sylius/sylius ^2.1`. On a Sylius 2.0
application, Composer keeps the plugin on 2.4.x: upgrade Sylius to 2.1 or later first, then the plugin.

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `OrderPay\Provider\CaptureHttpResponseProvider::supports()`, `getResponse()` | the first argument is now `Request\|RequestConfiguration $request`: Sylius 2.3 passes the `Request` where Sylius 2.1 and 2.2 pass the `RequestConfiguration`. A subclass that overrides one of them with `RequestConfiguration` alone fails with a fatal error: widen its argument to the same union |

# Existing PostgreSQL databases (PRE-3892)

The plugin migrations now run on PostgreSQL. Up to 2.4.0 they stopped at the first one, so a PostgreSQL
shop may have created the PayPlug tables another way, for example with
`bin/console doctrine:schema:update`. Nothing to do on MySQL or MariaDB, nor on a PostgreSQL database
without any PayPlug table.

If the PayPlug tables already exist on PostgreSQL and the plugin migrations are not recorded as
executed, `doctrine:migrations:migrate` fails when it creates something that is already there. Back up
the database, then:

1. Record as executed each migration whose result already exists, and only those:

   | Migration | Record it when this exists |
   | --- | --- |
   | `Version20210410143918` | the `payplug_refund_history` table |
   | `Version20210823123914` | the `payplug_cards` table |
   | `Version20260810120000` | the `payplug_upc_operation` table |
   | `Version20260901120000` | the unique index `uniq_payplug_cards_external_id_is_live` on `payplug_cards` |

   ```bash
   bin/console doctrine:migrations:version "PayPlug\SyliusPayPlugPlugin\Migrations\Version20210410143918" --add
   ```

2. Run `bin/console doctrine:migrations:migrate`. The other plugin migrations can run on existing
   tables.

A shop that keeps managing its schema with `doctrine:schema:update` gets an empty
`payplug_payment_reference` table: run `bin/console payplug:payment-references:rebuild` once after the
update, otherwise the notifications of earlier payments do not find their payment.

# PayPlug payment references (PRE-3893)

Payment and refund notifications now find their payment through the `payplug_payment_reference`
table, which holds every PayPlug id recorded in the details of a PayPlug payment (payment, operation,
refund, capture and cancellation ids). It is kept up to date whenever a payment is saved through
Doctrine.

What to do on upgrade:

1. **Run `bin/console doctrine:migrations:migrate`.** The migration creates the table, then fills it
   from the existing payments of the PayPlug gateways, read in batches of 500. It runs on MySQL,
   MariaDB and PostgreSQL, and prints the number of references inserted and of payments skipped. A
   payment is skipped when its details are not a JSON object or hold a PayPlug id already recorded
   for another payment; if any is, run the command below to get their ids in the `payplug` log.
   The migration opens no transaction: if it stops during the backfill, the table is kept and
   running `doctrine:migrations:migrate` again completes it.
   Its duration grows with the number of PayPlug payments: each batch of 500 costs two SELECTs, at
   most one DELETE and one multi-row INSERT, so plan for it on a shop with many payments.
   `--dry-run` writes nothing on a first run, but if the table already exists (an interrupted run,
   or `doctrine:schema:update`), it completes the missing references as the command below would:
   doctrine/migrations runs the backfill step on a dry run too.
2. **If a notification for a payment created before the upgrade is not recognised** (the `payplug`
   log channel then reports a PayPlug id matching no payment), run:

   ```bash
   bin/console payplug:payment-references:rebuild
   ```

   It rebuilds the references of every PayPlug payment from its details, can be run again at any
   time, and prints the number of references it inserted and of payments it skipped; the `payplug`
   log channel lists each skipped payment id and the reason.

No change to the application's `Payment` class, its mapping or the `sylius_payment` table is needed.

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `Repository\PaymentRepositoryInterface::findOneByPayPlugPaymentId()` | same signature; matches the PayPlug ids recorded in the payment details exactly (case sensitive) instead of any substring of the details |
| `OrderPay\Provider\NotifyRefundPaymentProvider::__construct()` | new required argument `LoggerInterface $logger` |
| Payment details written outside Doctrine (raw SQL) | are not indexed until `payplug:payment-references:rebuild` is run |

# Front return and cancel URLs (PRE-3955)

A decoupled front can choose where the shopper lands after paying or cancelling at PayPlug. Without
any configuration nothing changes: PayPlug sends the shopper back to the Sylius after-pay page, then
to the Twig thank-you or order page.

## Allowed URLs

The front URLs a channel accepts are listed per channel code:

```yaml
# config/packages/payplug.yaml
pay_plug_sylius_pay_plug:
    headless:
        allowed_return_urls:
            WEB_FR: ['https://shop.example.fr/checkout/return']
            WEB_US: ['%env(FRONT_RETURN_URL)%']
```

A front URL is accepted when its scheme, host and port are those of an allowed URL and its path is
that URL's path or below it (`/checkout/return/done` is under `/checkout/return`,
`/checkout/return-x` is not); its query and fragment are free. Only `https` is accepted, and `http`
only for `localhost` and `127.0.0.1`. Relative URLs, other schemes, user info, backslashes, `..`
segments and URLs over 2048 characters are refused.

An allowed URL that breaks these rules (`http` on another host, a query or fragment, user info, not
an absolute `http` or `https` URL) fails the container compilation with a message naming the URL
and the reason. An allowed URL that is a whole environment variable (`'%env(FRONT_RETURN_URL)%'`)
is checked through its default, if it has one, but its runtime value is not checked: an invalid
value is ignored, and the front URLs of its channel are refused with `not_allowed`. An allowed URL
mixing literal and environment parts, such as `'http://%env(FRONT_HOST)%/return'`, is checked at
compilation with Symfony's placeholder in place of the variable: `http` is then refused even if
`FRONT_HOST` is `localhost` at runtime, so use a whole environment variable for such a URL.

## Payload of the payment request

`POST /api/v2/shop/orders/{tokenValue}/payment-requests`:

```json
{
    "paymentId": 42,
    "paymentMethodCode": "bancontact",
    "action": "capture",
    "payload": {
        "return_url": "https://shop.example.fr/checkout/return?order=XYZ",
        "cancel_url": "https://shop.example.fr/checkout/return?order=XYZ&cancelled=1"
    }
}
```

| Key | Required | Meaning |
| --- | --- | --- |
| `return_url` | when `cancel_url` is sent | where the shopper lands after the payment, whatever its outcome |
| `cancel_url` | no | where the shopper lands after cancelling at PayPlug; `return_url` otherwise |

A key sent with a `null` value is handled as if it were not sent. When a key is sent with any other
value that is not a string, not an allowed URL, or the order's channel has no allowed URL, no
PayPlug payment is created: the payment request is `failed` with
`responseData: {"error": "payplug_sylius_payplug_plugin.error.invalid_return_url", "field": "return_url"}`
(or `"cancel_url"`). Without either key, the payment request behaves as before.

## What the front does on return

1. Read `responseData.redirect_url` (or `redirect_html`, the 3-D Secure form of Hosted Fields) from
   the payment request and send the shopper there.
2. After the payment, PayPlug sends the shopper to `/payplug/payment-requests/{hash}/return`. The
   plugin updates the payment status there, as the Sylius after-pay page does, then redirects to the
   front URL with `payplug_status=completed|failed|canceled|pending` added to its query. A canceled
   payment goes to `cancel_url`, every other outcome to `return_url`. The allowlist is checked again
   at this point; a URL no longer allowed falls back to the Sylius order page.
3. `payplug_status` is a hint only. The front reads the payment state with
   `GET /api/v2/shop/orders/{tokenValue}` (the capture payment request itself stays readable with
   `GET /api/v2/shop/payment-requests/{hash}`). While it is still `new` or `processing` (PayPlug's
   notification not received yet, typically after 3-D Secure), the front polls that endpoint for a
   few seconds (for example every second, ten times), then shows a pending page; the notification
   completes the payment later.

Apple Pay: the `payplug_shop_checkout_apple_prepare`, `payplug_shop_checkout_apple_confirm` and
`payplug_shop_checkout_apple_cancel` routes accept the same `return_url` and `cancel_url`, in their
JSON body, form or query. `data.returnUrl` is then the front URL with `payplug_status`, as on the
redirect flow: `return_url` on success or failure, `cancel_url` (or `return_url`) on cancel. An invalid URL answers
`400 {"success": false, "data": {"errors": "invalid_return_url"}}`. With a `return_url`, the controller
of these routes no longer writes to the session (no "payment cancelled" flash, no order id for the
Sylius thank-you page). Without `return_url`, the Twig checkout is unchanged.

## Without the ShopBundle

The capture handlers no longer depend on the ShopBundle services: an application without it can
create PayPlug payments as long as each payment request carries a `return_url`. Without one and
without the ShopBundle, no PayPlug payment is created and the payment request is `failed` with
`responseData: {"error": "payplug_sylius_payplug_plugin.error.invalid_return_url", "field": "return_url"}`.

## Limits

- **Retry of an already created payment**: when a payment request is sent again for a payment
  PayPlug already created, the shopper is sent to the existing PayPlug page, which keeps the return
  URL of the first attempt. A first attempt from the Twig checkout returns to Twig even if the
  second one carries a front URL.
- **Deferred capture**: an authorized payment comes back with `payplug_status=completed`.
- **Bancontact, Wero or Scalapay refused for the billing country or the amount**: the response
  carries `error: payplug_sylius_payplug_plugin.error.ppro_not_available`, and a `redirect_url` to
  the front `return_url` with `payplug_status=failed` when the payment request carries one,
  otherwise to the Sylius order page when the ShopBundle is installed.
- **The return route answers with a redirect**, not with the JSON of the routes the front calls: it
  is the page PayPlug sends the shopper's browser to. It only serves the capture payment requests of
  PayPlug payment methods; any other hash is a 404.
- **Return status** (Bancontact, Wero, Scalapay, American Express, Oney, Apple Pay and the redirected
  card payment): only a cancellation is taken from the `status` parameter of the return URL, and only
  when PayPlug does not report the payment paid or authorized: the PayPlug outcome applies otherwise.
  Every other outcome is read from PayPlug. When PayPlug cannot be reached, the payment is left
  unchanged for the notification to settle, and the return page answers with an error.
- **Allowlist changed between the payment creation and the return**: the payment status is
  finalised, but a front URL no longer allowed sends the shopper to the Sylius order page, or
  answers `400` without the ShopBundle.

## Routing

`/payplug/payment-requests/{hash}/return` (`payplug_payment_request_return`) is declared as an
attribute on the controller (`src/Controller/PaymentRequestReturnController.php`), loaded by the
existing `src/Controller/` import of `@PayPlugSyliusPayPlugPlugin/config/routing/shop.yaml`, itself
imported by `@PayPlugSyliusPayPlugPlugin/config/routing.yaml`. An application that imports the
plugin routes one by one instead of these files must add this route.

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `Url\ReturnUrlProviderInterface` | builds the return and cancel URLs sent to PayPlug, and the PPRO refusal URL |
| `Command\Handler\CapturePaymentRequestHandler::__construct()` | takes `ReturnUrlProviderInterface` and `FrontUrlResolver` instead of the Shop after-pay and final URL providers |
| `Upc\PaymentCaptureContextBuilder::__construct()` | takes `ReturnUrlProviderInterface` and `FrontUrlResolver` instead of the Shop after-pay URL provider |
| Cancel URL of the redirect payment methods | `<after-pay URL>?status=canceled` instead of `<after-pay URL>?&status=canceled`, read the same way |
| `Provider\PaymentTokenProvider` | removed, it was not used |

# Card payments on the Shop API (PRE-3959)

A decoupled front can pay with Hosted Fields or with Integrated Payment through the Shop API alone,
without the Twig checkout. Both use the Sylius payment requests, once the checkout of the order is
completed:

1. `GET /api/v2/shop/orders/{tokenValue}/payments/{paymentId}/configuration` returns the display mode
   (`hostedFieldsMode`) and the URL of the SDK to load (`sdkUrl`).
2. `POST /api/v2/shop/orders/{tokenValue}/payment-requests` creates the payment.

The amount and the currency always come from the order. An order the caller cannot access answers
`404`, whatever the payload.

**The SDK must belong to the same environment as the API.** A production SDK used with a test API
produces tokens the API does not know (`HFTOKEN not found`). QA and staging setups set
`PAYPLUG_HOSTED_FIELDS_SDK_URL`, or `PAYPLUG_INTEGRATED_PAYMENT_SDK_URL` and
`PAYPLUG_INTEGRATED_PAYMENT_DOMAIN`, to the values of their environment.

## Hosted Fields

The front creates the card token with the SDK, then sends it in the payload of a `capture` request:

```json
{
    "paymentId": 42,
    "paymentMethodCode": "payplug",
    "action": "capture",
    "payload": {
        "hostedfields_token": "<token returned by the SDK>",
        "hostedfields_selected_brand": "visa",
        "hostedfields_card_holder_name": "Jane Doe"
    }
}
```

| Key | Type | Required | Meaning |
| --- | --- | --- | --- |
| `hostedfields_token` | string | yes | the card token returned by the SDK |
| `hostedfields_card_holder_name` | string | yes | 5 to 45 characters, without control characters |
| `hostedfields_selected_brand` | string | no | `CB`, `VISA` or `MASTERCARD`, in any case; `unknown` and an empty value are accepted, and no brand is then sent to PayPlug |
| `hostedfields_save_card` | boolean, `"true"` or `"false"` | no | save the card for the next payments |
| `hostedfields_last4` | string | no | last digits, stored with a saved card |
| `hostedfields_exp_month`, `hostedfields_exp_year` | integer or digits | no | expiry, stored with a saved card |
| `hostedfields_country` | string | no | issuing country, stored with a saved card |

`return_url` and `cancel_url` can be sent in the same payload (see
[Front return and cancel URLs](#front-return-and-cancel-urls-pre-3955)); any other key is refused, as in
the rest of the payload contract.

**Card fields are refused with another payment choice**: `payplug_card_choice` or `integrated_payment` in
the same payload answers `422` on that key (`payload.payplug_card_choice` or `payload.integrated_payment`).

**Send the card fields in this `POST` only.** It removes them from the payload before the payment request
is stored, so they are neither in the payment request nor in its answer.
`PUT /api/v2/shop/payment-requests/{hash}` refuses them with `422` (`payload.unknown_key`).

The card fields are kept in the payment details, which `GET .../payments/{paymentId}` returns to whoever
can access the order. The token is removed from them when the capture ends, whether PayPlug accepts or
refuses the payment. It stays there until then, and also when the capture stops on an unexpected error
(a `500`, or a message Messenger has to retry), until another token is sent. With Doctrine's SQL logging
(`doctrine.dbal.logging`, on by default in debug mode), the query that stores the token is written to the
debug log: keep this logging off in production.

**Refused card fields** answer `422` with a violation naming the field (`payload.hostedfields_token`
for example), and nothing is written: neither the order, the payment nor a payment request. This is
the case of an empty token, a field that is unknown, of a wrong type or invalid, an `action` other
than `capture` (a request without an `action` is a `capture`), a payment method that is not the one
of the order or that does not use Hosted Fields, and a payment that is already paid or has an attempt
in progress.

**Answer**: `201`, and the payment request says what to do next.

| `state` | `responseData` | What the front does |
| --- | --- | --- |
| `completed` | `redirect_html` | display the 3-D Secure page (see below) |
| `completed` | `status` | read the payment state with `GET /api/v2/shop/orders/{tokenValue}` |
| `failed` | `error` | create another token and send another request; a token is used only once |

When the shopper is back from 3-D Secure, a payment request with the `status` action updates the
payment if PayPlug's notification has not been received yet.

If the `payment_request` Messenger transport is asynchronous, the answer comes before the capture: the
front polls `GET /api/v2/shop/payment-requests/{hash}`, and the token stays in the payment details until
the worker handled the request.

### Displaying `redirect_html` safely

`redirect_html` is a whole HTML page with a form that submits itself to the bank. Inserted in a page of
the front (`innerHTML`, `dangerouslySetInnerHTML`, `document.write`), its scripts run with the origin,
the cookies and the storage of the front. Treat it as an opaque document, never parse or rewrite it, and
validate one of these two ways on your front:

- preferred: navigate to a page of the front that contains nothing but this document, served with a
  restrictive Content Security Policy;
- or an `iframe` with the document in `srcdoc` and
  `sandbox="allow-forms allow-scripts allow-top-navigation"`, **without** `allow-same-origin`.

## Integrated Payment

1. Create the payment, with the `integrated_payment` marker:

   ```json
   {
       "paymentId": 42,
       "paymentMethodCode": "payplug",
       "action": "capture",
       "payload": {"integrated_payment": true}
   }
   ```

   The payment request answers `responseData: {"payment_id": "pay_...", "is_live": true}`. Without the
   marker, the payment is created for the PayPlug page as before. The marker is refused with `422`
   (`payload.invalid_value`) when its value is not `true`, or when the payment method does not use the
   Integrated Payment display mode. Updating a payment request (`PUT`) checks the marker the same way.
2. Pay this `payment_id` with the Integrated Payment library.
3. When the library reports the payment as completed, and not before, send a payment request with the
   `status` action: the plugin reads the PayPlug payment it created and updates the order. A `status`
   request sent before the shopper paid marks the payment as failed.

A `payment_id`, an amount or a currency sent in the payload is refused with `422` (`payload.unknown_key`):
they always come from the server.

Sending the first request again returns the same `payment_id`, with `"retry": true`, as long as this
PayPlug payment is unpaid, has not failed and has the amount and currency of the order. Otherwise the
plugin aborts it, then creates another PayPlug payment: use the new `payment_id`. It also creates
another one when PayPlug does not know the previous one (created with another account or mode, or
deleted). The payment request is `failed` with one of these `error` values when no payment can be
created:

| `error` | Meaning | What the front does |
| --- | --- | --- |
| `payment_already_paid` | PayPlug reports the payment as paid or authorized | send a `status` request, do not pay again |
| `payment_not_payable` | the payment is completed, authorized, failed or cancelled in the shop | read the order again: after a failure it has a new payment |
| `payment_creation_failed` | PayPlug refused the payment, or cannot be reached to create it or to read the previous one (see the `payplug` log channel) | try again later |

## Concurrent requests

Requests that pay the same payment with Hosted Fields or Integrated Payment are handled one after the
other: each one locks the row of the order, then the row of the payment (`SELECT ... FOR UPDATE`), like the
`status` and `notify` requests, until its transaction ends, PayPlug call included, so that a payment is
created only once. A request that waits longer than the lock timeout
of the database fails with an error and creates nothing. The PayPlug SDK used by Integrated Payment and
the `status` requests sets no timeout on its calls: the rows stay locked for as long as PayPlug does not
answer, unless the PHP process is stopped first. The lock needs the `doctrine_transaction`
middleware that Sylius configures on `sylius.command_bus` and `sylius.payment_request.command_bus`: without
it, these requests fail before calling PayPlug.

## Behaviour changes

- The logs of the Unified API calls no longer contain the card token nor the access token.
- `hosted_fields_token` is removed from the payment details when the capture ends, accepted or refused, for
  the Twig checkout too.
- A card brand other than CB, VISA and MASTERCARD is no longer sent to PayPlug.
- For every gateway that uses the `status` and `notify` payment requests, both now lock the rows of the order
  and of the payment until their transaction ends; for `status`, this includes the call to PayPlug, on
  which the SDK sets no timeout.
- A notification of a PayPlug payment that another one replaced no longer changes the order payment, unless
  the replaced payment was paid or authorized while the order payment is still new or processing: the order
  payment then refers to it again (`payment_id` in its details) and the notification is applied. A paid or authorized
  replaced payment logs an error with the order number and both PayPlug ids.
- A database deadlock or lock timeout while handling a notification now answers PayPlug with an error
  instead of a success.

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `Command\Handler\AddPaymentRequestHandlerDecorator` | decorates `sylius_api.command_handler.payment.add_payment_request`, which Sylius marks as experimental; not registered without the `SyliusApiBundle` |
| `Command\CaptureIntegratedPaymentRequest` and its handler | chosen by `CapturePaymentRequestCommandProvider` for the `integrated_payment` marker |
| `PaymentProcessing\HostedFieldsCaptureDataFactory`, `PaymentProcessing\HostedFieldsPayloadReader`, `PaymentProcessing\HostedFieldsFormFields` | reading and validation of the card fields, shared by the Twig checkout and the Shop API |
| `PaymentProcessing\HostedFieldsCaptureData::__construct()` | new optional last argument `bool $unknownBrandAllowed = false` |
| `EventSubscriber\PostPaymentSelectEventSubscriber::__construct()` | now also takes a `HostedFieldsCaptureDataFactory` |
| `Command\Handler\CaptureHostedPaymentRequestHandler::__construct()` | takes a `Resolver\LockedPaymentRequestResolver` instead of the Sylius payment request provider |
| `Command\Handler\NotifyPaymentRequestHandler::__construct()` | now also takes a `Handler\SupersededPaymentNotificationGuard` |
| `Command\Handler\StatusPaymentRequestHandler::__construct()` | now also takes a `PaymentProcessing\OrderPaymentLocker` |

# Card saving (PRE-3894)

A card is now saved with a conditional insert (`INSERT ... ON CONFLICT (external_id, is_live) DO
NOTHING` on PostgreSQL and SQLite, `ON DUPLICATE KEY UPDATE id = id` on MySQL and MariaDB) instead of
an ORM insert whose unique violation was caught afterwards. A concurrent save of the same card alias
no longer aborts the surrounding transaction.

The insert relies on the unique index `UNIQ_payplug_cards_external_id_is_live` on `external_id` and
`is_live`. It is declared in the mapping of `Card` and created by the migration
`Version20260901120000`, shipped in 2.3.0.

What to do on upgrade:

- **Make sure that index exists** before the upgrade reaches production: run
  `bin/console doctrine:migrations:migrate`, or `bin/console doctrine:schema:update` if your schema
  is managed from the Doctrine mapping.
- Without the index, PostgreSQL rejects **every** card insert (`no unique or exclusion constraint
  matching the ON CONFLICT specification`, SQLSTATE 42P10), including inside the payment-request
  transaction. MySQL and MariaDB keep inserting, but duplicates of the same alias are not prevented,
  as before.

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `Card\CardInserterInterface` | new, implemented by `Card\CardInserter`; decorate it to change how cards are inserted |
| `Upc\PayplugCardPersister::__construct()` | the `ManagerRegistry` argument is replaced by `CardInserterInterface` |
| `Handler\PaymentNotificationHandler::__construct()` | new optional last argument `?CardInserterInterface $cardInserter = null`; without it the handler builds a `CardInserter` from its `ManagerRegistry` |

# Oney and Scalapay on the Shop API (PRE-3960)

Three routes are added under the Sylius Shop API prefix. They are declared as attributes on the
controllers of `src/Controller/Api/`, loaded by the existing `src/Controller/` import of
`@PayPlugSyliusPayPlugPlugin/config/routing/shop.yaml`, and served by the Shop API firewall
(anonymous access, stateless). They take no `{_locale}` prefix and never read the session cart.
Amounts are in cents. Every error is a JSON body `{code, message}`: `code` is the contract, `message`
is an English debug text.

| Route | Path |
| --- | --- |
| `payplug_sylius_shop_api_oney_eligibility` | `GET /api/v2/shop/orders/{tokenValue}/payplug/oney/eligibility` |
| `payplug_sylius_shop_api_oney_simulation` | `GET /api/v2/shop/orders/{tokenValue}/payplug/oney/simulation` |
| `payplug_sylius_shop_api_scalapay_configuration` | `GET /api/v2/shop/payplug/scalapay/configuration` |

The Twig routes `payplug_sylius_oney_is_product_eligible`, `payplug_sylius_oney_simulation_popin` and
`payplug_sylius_oney_complete_info` are unchanged.

## Order-scoped routes

The order is the one carrying `tokenValue` in the channel of the request, and must still be a cart.
It is read under the rule the Sylius Shop API applies to orders: a logged-in shop user reads their
own carts only, a visitor reads the carts of a customer without account and the carts created as
guest. Any other cart answers like an unknown token.

| Status | `code` | When |
| --- | --- | --- |
| 404 | `order_not_found` | no order of the request channel readable by the request user has this token |
| 409 | `order_not_in_cart_state` | the order is placed |
| 503 | `payplug_unavailable` | the PayPlug account of the Oney payment method cannot be read |

## Oney eligibility

Applies the rules that remove Oney from the payment methods (Oney enabled on the channel and on the
PayPlug account, amount, number of items, countries) and the rule checked when Oney is submitted
(customer email, mobile phones). The account is the one of the enabled Oney payment method of the
order's channel. An ineligible order is an answer, not an error:

```json
{
    "eligible": false,
    "reasons": [{"code": "oney_amount_below_minimum", "minAmount": 10000, "currency": "EUR"}],
    "limits": {"currency": "EUR", "minAmount": 10000, "maxAmount": 300000},
    "maxItems": 999
}
```

`limits` is `null` when Oney is not enabled or the account has no limits for the order currency.

| Reason `code` | Parameters |
| --- | --- |
| `oney_not_enabled` | (no other reason is evaluated) |
| `oney_amount_below_minimum` | `minAmount`, `currency` |
| `oney_amount_above_maximum` | `maxAmount`, `currency` |
| `oney_currency_not_supported` | |
| `oney_too_many_items` | `maxItems` |
| `oney_address_missing` | |
| `oney_country_not_eligible` | `allowedCountries` |
| `oney_email_invalid` | |
| `oney_shipping_phone_invalid` | |
| `oney_billing_phone_invalid` | |

## Oney simulation

```json
{
    "currency": "EUR",
    "currentTotal": 45845,
    "minAmount": 10000,
    "maxAmount": 300000,
    "choices": [{
        "code": "oney_x3_with_fees",
        "downPaymentAmount": 15739,
        "installments": [{"amount": 15281, "date": "2020-11-26T01:00:00.000000Z"}, {"amount": 15283, "date": "2020-12-26T01:00:00.000000Z"}],
        "count": 3,
        "totalCost": 458,
        "effectiveAnnualPercentageRate": 20.0
    }]
}
```

`code` is the Oney payment choice, `count` the number of payments including the down payment,
`date` is left out of an installment PayPlug returns without it, and
`effectiveAnnualPercentageRate` is `null` when PayPlug returns no rate. A choice PayPlug returns
incomplete is left out and logged with its code only. The simulation is the one the Twig
popin shows: same cache, same country (read from the order locale).

| Status | `code` | When |
| --- | --- | --- |
| 422 | `oney_order_ineligible` | the eligibility above has reasons, returned in `reasons`; PayPlug is not called |
| 502 | `oney_simulation_unavailable` | PayPlug returned no usable simulation (logged), or the order locale has no region to read the country from, such as `fr` (logged with the locale code; PayPlug is not called) |

## Scalapay

The payment configuration endpoint
`GET /api/v2/shop/orders/{tokenValue}/payments/{paymentId}/configuration` now also answers for
Scalapay payment methods:

```json
{
    "gatewayType": "payplug_scalapay",
    "testMode": true,
    "merchantToken": "<public Scalapay merchant token>",
    "environment": "integration",
    "language": "fr",
    "widget": {
        "product": {"enabled": false, "amountSelector": null},
        "cart": {"enabled": false, "amountSelector": null},
        "checkout": {"enabled": true, "amountSelector": "#sylius-shop-checkout-summary-order-total"}
    },
    "eligibility": {"eligible": true, "reasons": [], "currency": "EUR", "minAmount": 500, "maxAmount": 200000}
}
```

- `merchantToken` is the public token the Scalapay widget is rendered with, left out when it was not
  fetched in the current TEST/LIVE mode.
- `environment` is `production` or `integration`; the front leaves the widget `environment` attribute
  out on `production`.
- `language` is the order locale mapped to a language the widget speaks, `en` otherwise.
- `amountSelector` is `null` when the page is turned off or its stored selector is not valid.
- `minAmount` and `maxAmount` are the PayPlug limits narrowed by the merchant, `null` when no PayPlug
  limits were captured in the current TEST/LIVE mode.
- `eligible` is the widget verdict: it requires the payment method to be enabled, the order in euros,
  PayPlug limits and a merchant token captured in the current TEST/LIVE mode, and the amount and
  billing country accepted by the rule the checkout list uses. The checkout list does not need the
  merchant token and falls back to the live account check when no limits are stored, so it can show
  Scalapay while `eligible` is `false` with `scalapay_widget_unavailable`.

| Reason `code` | Parameters |
| --- | --- |
| `scalapay_method_not_enabled` | |
| `scalapay_currency_not_supported` | |
| `scalapay_amount_below_minimum` | `minAmount`, `currency` |
| `scalapay_amount_above_maximum` | `maxAmount`, `currency` |
| `scalapay_country_not_eligible` | |
| `scalapay_widget_unavailable` | no merchant token or no PayPlug limits stored for the current mode |

`GET /api/v2/shop/payplug/scalapay/configuration` gives the same values for the enabled Scalapay
payment method of the request channel, for the product and cart pages, with the request locale. It
has no order, so its `eligibility` only holds `currency`, `minAmount` and `maxAmount`: the front
compares its own amount to them. A channel without an enabled Scalapay payment method answers 404
`scalapay_not_available`.

For anyone extending the plugin:

| Added / changed | Notes |
| --- | --- |
| `Resolver\GatewayAccountResolverInterface` | gains `oneyPermission()` and `oneyAllowedCountries()` |
| `Provider\PaymentConfiguration\PayplugPaymentConfigurationProvider::__construct()` | takes `Scalapay\ScalapayShopConfigurationProvider` |
| `Scalapay\ScalapayWidgetResolver::SUPPORTED_LOCALES` | now an alias of `Scalapay\ScalapayWidgetLanguage::SUPPORTED_LOCALES` |
| `Ppro\PproConfig::isCountryEligible()` | now public |
| `Ppro\PproConfig::isFetchedInModeOf()` | new: whether a stored block was fetched in the gateway's current TEST/LIVE mode |
| `Ppro\PproConfig::CURRENCY` | new public constant (`EUR`), used by the PPRO eligibility checker and the Scalapay widget |
| `Ppro\PproEligibilityChecker::storedConfig()` | public, renamed from the private `readStoredConfig()`; same semantics |
| `Oney\OneySimulationNormalizer::__construct()` | takes a `Psr\Log\LoggerInterface` (the `payplug` channel) |

# Hosted Fields notifications (PRE-3999, PRE-3998)

The outcome of a Hosted Fields notification is now read back from PayPlug, with the account of the
payment method, before it is applied. The notification only tells which operation to read: the payment,
or one of its recorded refunds, captures or cancellations.

What changes at runtime:

- **The server must reach the PayPlug API while it handles a notification.** When the operation cannot be
  read, nothing is applied, an error is logged in the `payplug` channel and `/payplug/v2/ipn` answers 503.
- **A payment without a recorded PayPlug operation id is not updated by a notification**; this is logged as
  critical.
- **The confirmation of a refund no longer changes the payment state**: it is recorded on the operation,
  and the payment is not moved to `refunded`. An integration that waits for this state on Hosted Fields
  payments must read the refunds of the order instead.

Nothing to do unless a project extends or calls these classes:

| Added / changed | Notes |
| --- | --- |
| `Handler\HostedFieldsWebhookNotificationHandler::treatReceivedNotification()` | new, for a notification received from outside: a custom notification controller must call it instead of `treat()`, which is only for a body already read from PayPlug |
| `Handler\HostedFieldsWebhookNotificationHandler::__construct()` | takes a `Upc\PaymentUpdateLock` instead of the `ILock`, and now also an `OperationStatusFetcherInterface` |
| `Command\Handler\NotifyHostedPaymentRequestHandler::__construct()` | now `(PaymentRequestProviderInterface, StateMachineInterface, OperationStatusFetcherInterface, HostedFieldsWebhookNotificationHandler, LoggerInterface)` |
| `Upc\SyliusOrderStateMutator` | the `REFUNDED` outcome no longer applies the `refund` transition |

# Upgrading from 1.0.0

1. Skip the faulty migration

`php bin/console doctrine:migrations:version "PayPlug\SyliusPayPlugPlugin\Migrations\Version20210410143918" --add`

2. Execute the new migrations to keep the database up to date

`php bin/console doctrine:migration:migrate`

4. Create a new migration to fix the old one (Version20210410143918)

`php bin/console doctrine:migrations:diff --namespace="App\Migrations" --formatted`

6. Execute the new migration

`php bin/console doctrine:migration:migrate`

# Upgrading to 1.2.0

Add Traits for Customer and PaymentMethod entities

1. `App\Entity\Customer\Customer`


   ```php
   <?php

   declare(strict_types=1);

   namespace App\Entity\Customer;

   use Doctrine\ORM\Mapping as ORM;
   use PayPlug\SyliusPayPlugPlugin\Entity\Traits\CustomerTrait;
   use Sylius\Component\Core\Model\Customer as BaseCustomer;

   /**
   * @ORM\Entity
   * @ORM\Table(name="sylius_customer")
   */
   class Customer extends BaseCustomer
   {
      use CustomerTrait;
   }
   ``` 

2. `App\Entity\Payment\PaymentMethod`


   ```php
   <?php
   
   declare(strict_types=1);
   
   namespace App\Entity\Payment;
   
   use Doctrine\ORM\Mapping as ORM;
   use PayPlug\SyliusPayPlugPlugin\Entity\Traits\PaymentMethodTrait;
   use Sylius\Component\Core\Model\PaymentMethod as BasePaymentMethod;
   use Sylius\Component\Payment\Model\PaymentMethodTranslationInterface;
   
   /**
    * @ORM\Entity
    * @ORM\Table(name="sylius_payment_method")
    */
   class PaymentMethod extends BasePaymentMethod
   {
       use PaymentMethodTrait;
   
       protected function createTranslation(): PaymentMethodTranslationInterface
       {
           return new PaymentMethodTranslation();
       }
   }
   ``` 

Run the migration migrate utility to keep the database up to date

`php bin/console doctrine:migration:migrate`
