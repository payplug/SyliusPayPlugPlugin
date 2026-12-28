# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.5.0] - Unreleased

### Added
- Headless: the Shop API exposes the PayPlug payment configuration a decoupled front needs
- Headless: shoppers can return to the front URLs allowed for the channel after paying or cancelling
- Headless: the payment request response carries the payment outcome
- Headless: the Oney installment plan and the saved card can be chosen in the payment request
  payload
- Headless: card payments with Hosted Fields and Integrated Payment are accepted through the Shop
  API
- Headless: the Apple Pay routes can be used without a session
- Headless: the Shop API exposes the data needed to offer Oney and Scalapay installments

### Changed
- Sylius 2.1 or later is required: Sylius 2.0 is no longer supported

### Fixed
- Payment and refund notifications find their payment on PostgreSQL, through an indexed table that
  also speeds up the lookup on MySQL and MariaDB
- An order is only looked up by id when the payment reference is a plain positive integer
- The plugin migrations run on PostgreSQL
- The PostgreSQL tables match the Doctrine mapping after the migrations
- Saving a card already saved by a concurrent payment no longer fails the payment update
- The outcome of a notified Hosted Fields payment request is read back from PayPlug before it is
  applied
- Hosted Fields payment, refund, capture and cancellation notifications are confirmed with PayPlug
  before they are applied
- A Hosted Fields refund confirmation no longer triggers a second refund

## [2.0.0] - Unreleased

### Added
- Support for Sylius v2.1+
- Support for Sylius 2.3 (PHP 8.3+)
- PHP 8.2+ compatibility
- Use Payment Request API from Sylius
- New Unified Authentication System (OAuth2)
- **Multi-shop support**: several gateway configurations of the same type may now coexist, each
  connected to its own PayPlug account and scoped to its own channels
- The connected PayPlug account is displayed on each gateway's update screen
- "Disconnect this account" per gateway, clearing that gateway's credentials without touching others
- Channels already claimed by another enabled gateway of the same type are rendered unselectable
- **Hosted Fields deferred capture**: with deferred capture enabled, Hosted Fields payments are
  created as authorizations and captured (in full, partially, several times) or cancelled (in full
  or partially) from the admin order screen, with the remaining amount and capture deadline shown
- The Hosted Fields JS SDK URL is configurable through `PAYPLUG_HOSTED_FIELDS_SDK_URL` and defaults
  to the production SDK (`v2.2.0`): QA, staging and local setups must set it to their own SDK URL
- **PPRO display eligibility** for Bancontact, Wero and Scalapay: each method is shown at checkout
  only for the cart amounts and billing countries PayPlug accepts, and the merchant can narrow both
  from the payment method page (minimum/maximum in euros inside the PayPlug limits, billing
  countries among those PayPlug allows that are enabled in Sylius), with live validation in the
  admin form
- `payplug:ppro:refresh` console command, to store the PayPlug limits of every PPRO payment method
  once after the upgrade
- `payplug:payment-references:rebuild` console command, to rebuild the PayPlug payment references
  from the payment details if a notification for an older payment is not recognised after the upgrade
- **Scalapay widget** (Scalapay widget v5, CCD2) on the product page, the cart page and under the
  Scalapay payment method at checkout (shown while it is selected), with the merchant token read
  from the PayPlug account; off by default, each page can be turned on and its amount CSS selector
  adapted to the theme on the Scalapay payment method page (see [UPGRADE.md](UPGRADE.md))
- Hosted Fields card form: a cardholder name field above the card number (5 to 45 characters, checked
  in the browser and on the server), sent to PayPlug as the card's full name
- Hosted Fields card form: the network selector is shown inside the card number field; for a
  co-branded card each network is shown side by side, the preselected one carries a checkmark and the
  shopper switches with one click
- Hosted Fields card form: each field shows a green border when valid, and a red border with a message
  under it when invalid
- **Headless**: the Sylius Shop API endpoint
  `GET /api/v2/shop/orders/{tokenValue}/payments/{paymentId}/configuration` returns the configuration
  a headless front needs for PayPlug, Oney, Bancontact, Apple Pay, American Express and Wero payment
  methods: `gatewayType`, `testMode`, `hostedFieldsMode` (`redirected`, `hosted_fields` or
  `integrated_payment`), `companyId`, `sdkUrl`, `securedDomain` and the Oney `oneyLimits` (in cents,
  for the payment currency); no credential is ever returned, and the endpoint answers 503 when the
  PayPlug account cannot be read. The endpoint and its provider tag exist since Sylius 2.0, so the
  `sylius/sylius ^2.1` requirement is unchanged
- The Integrated Payment library URL is configurable through `PAYPLUG_INTEGRATED_PAYMENT_SDK_URL`
  (defaults to the production library), and its secured frames domain through
  `PAYPLUG_INTEGRATED_PAYMENT_DOMAIN` (unset by default: the library uses production)
- **Headless**: the Oney installment plan (`oney_payment_choice`) and the saved card
  (`payplug_card_choice`, the id of a card of the customer) are read from the `payload` of the Shop
  API payment request, checked against a strict contract per payment method; the checkout session
  is only read when the request has one (Twig checkout). The front return URLs below are part of
  that contract for every PayPlug payment method
- **Front return URLs**: a payment request created through the Shop API may carry `return_url` and
  `cancel_url` in its payload, accepted only if they match the URLs allowed for the order's channel
  (`pay_plug_sylius_pay_plug.headless.allowed_return_urls`); after paying or cancelling, the shopper
  comes back through the plugin, which updates the payment status, then lands on the front URL with
  a `payplug_status` hint. A URL that is not allowed fails the payment request before PayPlug is
  called, a `null` URL is handled as not sent, and an allowed URL that cannot match any front URL
  fails the container compilation. The Apple Pay routes accept the same URLs for their `returnUrl`:
  `return_url` on success or failure, `cancel_url` on cancel (see [UPGRADE.md](UPGRADE.md))
- Payment request response for a Hosted Fields or saved card payment without 3-D Secure redirect:
  next to the unchanged `status`, `responseData` carries the payment `outcome` (`paid`, `authorized`,
  `three_ds_pending` or `failed`) and the PayPlug `exec_code`, so a headless front knows whether the
  payment was accepted without reading the order again. `failed` means the payment was not accepted
  (any `exec_code` other than `0000` or `0001`) and also carries `decline` (`reason`,
  `retry_advice`, each `null` when PayPlug does not send it). `reason` is only filled for a `4xxx`
  `exec_code`, a refusal by the card issuer: it is diagnostic text from PayPlug, not a message to
  show the shopper as is, so the front picks its own wording from `exec_code` and `retry_advice`.
  The payment request itself stays `completed`; a `completed` payment request whose `responseData`
  carries only `status` (no readable `exec_code`) has an unknown result: read the order again. When
  the payment cannot be created, the payment request is `failed` and `responseData` carries `error`
  instead. A 3-D Secure response carries `redirect_html` or `redirect_url`, not `outcome`;
  `three_ds_pending` (`exec_code` `0001` without a redirect) is a defensive case only, as PayPlug
  sends `0001` with a redirect and it has not been seen end to end. After a refusal or an abandon
  the order gets a new payment: use the order's last payment for the next payment request
- **Hosted Fields on the Shop API**: the payload of a `capture` payment request accepts the card token
  (`hostedfields_token`) and the other `hostedfields_*` card fields, checked with the same rules as the
  Twig checkout. Invalid card fields, or a payment method that does not use Hosted Fields, answer a 422
  without changing the order; the card fields are removed from the payload before the payment request is
  stored, and a request carrying them without `action` is a capture; they cannot be sent with
  `payplug_card_choice` or `integrated_payment` (see [UPGRADE.md](UPGRADE.md))
- **Integrated Payment on the Shop API**: a `capture` payment request with `integrated_payment: true` in
  its payload creates the PayPlug payment and returns its id, to pay with the Integrated Payment library
  (the marker is refused with a 422 on a payment method that does not use Integrated Payment); the
  `status` payment request then confirms it. Repeating the request returns the same PayPlug payment while
  it can be paid for the amount and currency of the order, and otherwise aborts it before creating another
  one; a stored PayPlug payment that no longer exists at PayPlug gets a new one (see
  [UPGRADE.md](UPGRADE.md))

> [!IMPORTANT]
> Merchants will need to contact support to switch to the new authentication method.

### Changed
- Requires `payplug/unified-plugin-core` 1.2.2 or later
- Dropped support for Sylius 2.0: requires Sylius 2.1 or later
- Plugin structure has been changed to follow the new Symfony bundle structure
- Front assets have been migrated to use Stimulus
- Gateway uniqueness is now enforced **per channel** instead of per installation: two gateways of
  the same type may both be enabled as long as their channel sets are disjoint
- Credentials are resolved from the payment method rather than from the gateway factory name, so a
  request for one channel can no longer be signed with another channel's account
- Oney refunds are allowed as soon as the PayPlug API reports the payment as refundable
  (`refundable_after` / `refundable_until`); outside that window the back-office message states the
  date and time, with its timezone, from which the refund is possible or at which the refund period
  ended
- The PayPlug amount and country limits of Bancontact, Wero and Scalapay are stored per payment
  method and refreshed when the admin page is opened, after an OAuth connection, after a save that
  switches the LIVE mode and after a payment PayPlug refuses for its country or amount (the admin page
  and a refusal reuse limits refreshed less than 5 minutes ago): once they are stored, the checkout no
  longer calls the PayPlug API for these methods, which are filtered live from the account and by the
  merchant settings until then (or while the stored limits belong to the other LIVE/TEST environment)
- A PPRO method PayPlug reports as not enabled is hidden for 24 hours after the last refresh, then
  shown again for PayPlug to decide at payment time
- When PayPlug no longer allows any of the billing countries the merchant selected, the PPRO method
  is hidden until new countries are selected, instead of being shown for every allowed country
- A logout from PayPlug clears the stored PayPlug limits of a PPRO method (the merchant range and
  countries are kept), and a warning is shown when they cannot be captured after a connection
- A Bancontact, Wero or Scalapay payment refused by PayPlug for its billing country or amount sends
  the customer back to the order page with a message to choose another payment method
- A PPRO amount outside the PayPlug limits, or an empty country selection, is refused when saving
  the payment method instead of being saved with the payment method disabled
- The Scalapay minimum/maximum amount override keeps narrowing the checkout until the PayPlug limits
  are first stored, then becomes the merchant range of the new PPRO settings, adjusted to them if
  needed (see [UPGRADE.md](UPGRADE.md))
- Hosted Fields card form: the text typed in the card, expiry and CVV fields is vertically centred and
  uses the same font as the cardholder name field; the static Visa/MC badges above the card field are
  removed
- Hosted Fields card form: the "select your network" label of co-branded cards sits under the card
  field, with its space reserved, instead of overlapping the next fields; an invalid card number
  message is shown on its own line under that label
- PayPlug payments can be created without the Sylius ShopBundle, when the payment request carries a
  `return_url`
- The cancel URL sent to PayPlug for Bancontact, Wero, Scalapay, American Express, Apple Pay, Oney and
  the redirected card payment ends with `?status=canceled` instead of `?&status=canceled`, read the
  same way; the inert Payum actions keep their own URLs
- The Hosted Fields card network and cardholder name are checked on the server: only CB, VISA and
  MASTERCARD are accepted, the name is composed (NFC) and trimmed like in the browser (Unicode spaces
  included) and must not contain control characters, and a submission that fails these checks sends
  the shopper back to the payment step with an error message (a 400 for a non-HTML request) before the
  Hosted Fields details are stored or the checkout is completed
- An invalid payment request payload is refused instead of being ignored, and nothing is sent to
  PayPlug: an unknown key, a value of the wrong type or too long, an Oney installment plan not offered
  by the Oney fees of the payment method (`fees_for`), an Oney payment without installment plan and
  without checkout session, or a saved card that is unknown, belongs to another customer or payment
  method, or is chosen without a logged-in customer. The Shop API answers 422 with `violations`
  carrying stable `payload.*` codes; a payment request handled later (messenger worker) fails with
  `error` and `violations` in its response data, and on the Twig checkout the shopper gets the
  generic payment error message
- A saved card is only charged for its own customer, with the payment method it was saved under and
  while one-click is enabled on it, on the Twig checkout too. There, a card of another customer or
  payment method fails the payment request, and the Integrated Payment initialisation answers 422
  with its `payload.*` code in `error`, after which the Integrated Payment form stops its loader
  instead of waiting forever
- The Hosted Fields card token is removed from the payment details when the capture ends, accepted or
  refused, and neither the card token nor the access token appears in the logs of the Unified API calls
- Hosted Fields captures of the same payment are handled one after the other, under a lock on the order and
  the payment, so that two simultaneous requests cannot charge it twice
- The notification of a PayPlug payment replaced by another one on the same order no longer changes the
  order, except when the replaced payment took money (paid or authorized) while the order payment is not
  paid yet (new or processing): it is then applied again instead of ignored, and the order refers to it. A
  replaced payment that took money logs an error with the order number and both PayPlug ids
- The Apple Pay routes called with a front `return_url` no longer write to the session: they add no
  "payment cancelled" flash and store no order id for the Sylius thank-you page; without `return_url`
  the Twig checkout is unchanged
- The Apple Pay routes (`payplug_shop_checkout_apple_prepare`, `payplug_shop_checkout_apple_confirm`,
  `payplug_shop_checkout_apple_cancel`) accept POST only: a request with another method, GET
  included, is answered 405 and no longer changes the order or its payment (see
  [UPGRADE.md](UPGRADE.md))

### Removed
- Drop Payum support
- Drop Sylius 1.x support
- Drop usage of Secret key - Use OAuth2 instead
- The fixed 48h waiting time on Oney refunds, counted from the last payment or refund
- Scalapay-only minimum/maximum amount fields and their save-time constraint, replaced by the PPRO
  settings shared by Bancontact, Wero and Scalapay
- The unused `PaymentTokenProvider` class

### Fixed
- Integrated Payment no longer accepts a payment method id that does not belong to the order's
  channel, or a disabled one — previously a shopper could have the payment created on another
  merchant's PayPlug account
- Oney instalment options, the Oney availability check and Apple Pay now resolve the gateway serving
  the current channel instead of an arbitrary one
- Hosted Fields payments, with a new or a saved card, are accepted again by the Unified API, which
  now reads the card token from `paymentMethod.hfToken` and the saved card from
  `paymentMethod.storedId`
- Cards the shopper asked to save are stored again, including after a 3DS challenge (the alias is
  read from `paymentMethod.storedId`)
- Refunding a Hosted Fields payment that PayPlug created without a payment reference is refused
  with a clear back-office message, in addition to Sylius's own generic error message, and nothing
  is sent to PayPlug; the payment itself is processed normally
- Hosted Fields deferred capture and cancel keep working with `payplug/unified-plugin-core` 1.2.1:
  the plugin now passes the payment currency to UPC's `AmountHelper`, which requires it since
  PRE-3724
- A PayPlug account that cannot be read (expired credentials, network error) no longer breaks the
  payment method list at checkout: the Apple Pay, American Express and card methods are kept and the
  error is logged
- Hosted Fields iframes are only mounted once the payment method's form is displayed, so they no
  longer render broken when the method is preselected or chosen before its form is shown
- A phone number valid in a country other than the address, or a metropolitan French number entered
  on an overseas address (GP, MQ, RE, GF, YT, PM, BL, MF, NC, PF, WF), is no longer dropped from the
  billing and shipping details sent to PayPlug (Hosted Fields), and the overseas case is also fixed
  for the other payment methods; a local overseas number keeps its own territory
- A Hosted Fields payment whose card brand is unknown is no longer refused by PayPlug: the brand is left
  out of the payment
- On return from PayPlug to the Sylius after-pay page, only a cancellation is taken from the return
  URL, and only when PayPlug does not report the payment paid or authorized: every other payment
  outcome (Bancontact, Wero, Scalapay, American Express, Oney, Apple Pay and the redirected card
  payment) is read from PayPlug
- Payment and refund notifications find their payment on PostgreSQL again: the payment is resolved
  through an indexed table of the PayPlug ids recorded in its details (payment, operation, refund,
  capture and cancellation ids), filled for existing payments by a migration, instead of a `LIKE` on
  the JSON `details` column, which also removes a full scan of the payment table on MySQL and MariaDB
- On PostgreSQL, a payment notification whose order reference matches no order now fails with the
  intended "Order with reference ... not found" error instead of a database error; the order is
  only looked up by id when the reference is a positive integer written without leading zeros, so
  on every database, MySQL and MariaDB included, a reference such as `007` or ` 12` no longer
  matches an order by id
- The PayPlug migrations run on PostgreSQL: they stopped at the first one, so no PayPlug table was
  created. On MySQL and MariaDB they create the same tables as before, and an already migrated
  database has no new migration to run
- Headless (Shop API): an Oney payment is created with the installment plan the shopper chose
  instead of `oney_x3_with_fees`, and a saved card chosen in the payload is charged
  (`payment_method` set to the card, `initiator` `PAYER`) instead of sending the shopper to the
  PayPlug page to enter a card again; a payment request handled without a session no longer reads
  the checkout session
- A PayPlug payment method created in the admin, or re-connected while it holds no credentials for
  its current mode (LIVE or TEST), is now saved disabled until the PayPlug authentication
  succeeds, then enabled if it was ticked and the account allows it, instead of an unusable method
  being enabled and shown at checkout. When the authentication fails, the method stays disabled
  and an error message says the authentication failed. If the merchant leaves the PayPlug page
  without finishing, no message is shown at that moment; the update screen of a method that is not
  connected to PayPlug for its current mode (LIVE or TEST) then warns that it cannot take payments,
  that it is saved disabled until the PayPlug authentication succeeds, and how to finish the
  connection. A method that is already connected for its current mode keeps its state when a
  re-connection fails or is abandoned: its credentials stay valid, and only the error message is
  shown
- A PayPlug payment method can be created and saved again on Sylius 2.2.13+: the admin form no longer
  adds the legacy `payum.http_client` service reference to the gateway config, which Sylius's
  `SafeGatewayConfigValues` constraint rejects, and removes it from configs stored by older versions
  the next time they are saved
- Apple Pay no longer writes the Apple payment token, the order token, the PayPlug payment or the
  shopper's details to the logs, only order and payment identifiers; a failed Apple Pay session now
  logs its cause
- The Apple Pay routes identify the order by its token instead of its id, like the Sylius order
  page, and refuse an order that is already paid with their usual JSON failure; a failed Apple Pay
  payment no longer sends the error message to the browser (see [UPGRADE.md](UPGRADE.md))
- Saving a card that a concurrent payment has just saved no longer fails the payment notification
  or the Hosted Fields capture: the card is inserted only if absent, so the payment status update
  in the same transaction is committed, on PostgreSQL (error 25P02 before) as on MySQL and MariaDB
  (failed commit before). The insert relies on the unique index of the card alias created by the
  2.3.0 migrations, which must exist on PostgreSQL (see [UPGRADE.md](UPGRADE.md))
- The Integrated Payment initialisation refuses an order that is already paid, or whose last payment
  is no longer in the `cart` or `new` state, with a 409 JSON response (`order_already_paid` or
  `payment_not_payable`), without creating a payment at PayPlug or changing the stored payment
  details; its route accepts POST only (see [UPGRADE.md](UPGRADE.md))
- The Integrated Payment initialisation no longer replaces a PayPlug payment that is already paid or
  authorized but not confirmed to Sylius yet: it reads the stored PayPlug payment first and refuses
  with a 409 (`payment_not_payable`), or with a 503 (`payment_status_unavailable`) when PayPlug
  cannot tell its status
- The Integrated Payment initialisation requires a CSRF token bound to the order, unless the
  application runs with CSRF protection off, and answers 403 (`invalid_csrf_token`) without it
  (see [UPGRADE.md](UPGRADE.md) if your theme overrides the Integrated Payment template or script)
- The Integrated Payment initialisation no longer writes the PayPlug payment or the shopper's details
  to the debug logs, only order and payment identifiers
- A refused or failed Integrated Payment no longer leaves the shopper on an endless loader: an error
  message is shown, specific when the order is already paid, and the shopper can try again without
  reloading the page
- The Oney missing-information popin checks the customer attached to the order: it only answers for
  the visitor's own order (a logged-in visitor gets a 403, an anonymous visitor is sent to the login
  page), and an email already used by another customer with an account, or by any other customer
  when the order's customer has an account, is refused with an error on the field (422) and leaves
  the order and its customer unchanged; emails are matched without regard to case (see
  [UPGRADE.md](UPGRADE.md))
- The Oney popin rate and the values placed into the PayPlug back-office error messages are escaped
  before being inserted into their text; the links and bold text of these messages are unchanged

### Breaking changes for anyone extending the plugin

| Removed / changed | Replacement |
| --- | --- |
| `PayPlugApiClientFactoryInterface::create(string $factoryName)` | `createForPaymentMethod(PaymentMethodInterface $pm)` |
| `UnifiedApiPaymentCreatorInterface::createPayment($dto)` | `createPayment($dto, PaymentMethodInterface $method)` |
| `OperationStatusFetcherInterface::getOperation($id)` | `getOperation($id, PaymentMethodInterface $method)` |
| `AbstractGatewayConfigurationType::__construct()` — `$gatewayConfigRepository` and `$requestStack` dropped | translator only |
| `shouldValidateBaseCurrency()` / `baseCurrencyViolationMessage()` — `protected` → `public`, now take the **mapped** config | same hooks, new visibility/shape |
| `$gatewayFactoryName` property on the 8 configuration types | no longer read; the factory name comes off the gateway config |
| Routes `payplug_shop_checkout_apple_prepare`, `payplug_shop_checkout_apple_confirm`, `payplug_shop_checkout_apple_cancel` — parameter `id` | parameter `tokenValue` (the order token) |
| Routes `payplug_shop_checkout_apple_prepare`, `payplug_shop_checkout_apple_confirm`, `payplug_shop_checkout_apple_cancel` — methods `GET`, `POST` | `POST` only, any other method gets a 405 |
| Route `payplug_sylius_integrated_payment_init` — methods `GET`, `POST` | `POST` only, with the `_csrf_token` body parameter, see [UPGRADE.md](UPGRADE.md) |
| Translation key `form.only_one_gateway_allowed` | `form.gateway_channel_conflict` (`%channel%`, `%payment_method%`) |
| Injecting `PayplugUnifiedCore\Contracts\IConfigurationRepository` (its service alias is gone) | `ScopedConfigurationRepositoryInterface`, scoped per payment method |
| `PaymentMethodRepositoryInterface::findOneByGatewayName()` — **deprecated**, returns an arbitrary config when several share a factory name | `findOneEnabledByGatewayNameAndChannel($factoryName, $channel)` |
| `OneyExtension::__construct()` — `$gatewayConfigRepository` dropped, `$paymentMethodRepository` is now the plugin's `PaymentMethodRepositoryInterface` | inject the plugin repository |
| `OneySupportedPaymentChoiceProvider::__construct()` | now also takes a `ChannelContextInterface` |
| `PayPlugExtension::__construct()` | now also takes `string $hostedFieldsSdkUrl` (bound to `%payplug.hosted_fields_sdk_url%`) |
| `OneyGatewayFactory::REFUND_WAIT_TIME_IN_HOURS` | none, the PayPlug API refund window is the only rule |
| Translation key `ui.oney_transaction_less_than_forty_eight_hours` | `ui.oney_refund_not_available_before` / `ui.oney_refund_period_expired` (`%date%`) |
| `RefundPaymentGeneratedHandler::__construct()` — `$orderRepository` and `$translator` dropped | container-built, no replacement needed |
| `ScalapayGatewayConfigurationTypeExtension`, `IsScalapayAmountRangeValid` and its validator | `PproEligibilityTypeExtension`, `Ppro\PproConfigurationValidator` |
| `ScalapayGatewayFactory::MIN_AMOUNT` / `MAX_AMOUNT` — **deprecated**, no longer read | `payment_method.configured_amount` in the gateway config |
| `SupportedMethodsProvider`, `CapturePaymentRequestHandler`, `UnifiedAuthenticationController`, `PostSavePaymentMethodEventListener` constructors | new PPRO collaborators, see [UPGRADE.md](UPGRADE.md) |
| Templates `shop/oney/cart/pay_with_oney.html.twig` and `shop/scalapay/cart/widget.html.twig` — now always render their container (`#payplug-cart-oney`, `#payplug-cart-scalapay`), empty when the block is not shown | see [UPGRADE.md](UPGRADE.md) |
| `HostedFieldsCaptureData::__construct()` — now `($hfToken, $selectedBrand, $saveCard, HostedFieldsCardDetails $card, $cardHolderName)`; the brand and the name are validated and throw `InvalidHostedFieldsSubmissionException` | pass the card metadata as a `HostedFieldsCardDetails` and the cardholder name |
| `HostedFieldsCaptureData::$last4`, `$expirationMonth`, `$expirationYear`, `$countryCode` | `$card->last4`, `$card->expirationMonth`, `$card->expirationYear`, `$card->countryCode` |
| `PostPaymentSelectEventSubscriber::__construct()` | now also takes a `LoggerInterface` (container-built) |
| `PayplugCardPersister::__construct()` — the `ManagerRegistry` argument is replaced | `CardInserterInterface` (container-built) |
| `CompleteInfoController::__construct()` — `$customerRepository` dropped, now also takes `OneyCompleteInfoOwnershipChecker`, `OneyCompleteInfoEmailHandler` and `TranslatorInterface` | container-built, no replacement needed |
| Translation keys `ui.hosted_fields.network_selection.label` / `ui.hosted_fields.network_selection.tooltip` | none, the label is the SDK's own, localised through the `locale` option |
| `PayPlugPaymentDataCreator::__construct()` — `$payplugCardRepository` and `$requestStack` replaced | `SavedCardAccessChecker`, `CheckoutSessionReader` (container-built) |
| `PayPlugPaymentDataCreator::create()` | new optional `?PaymentRequestPayload $payload` argument; throws `InvalidPaymentRequestPayloadException` for a choice that is missing or cannot be used |
| `SelectedCardResolver::__construct()`, `resolve()` | now takes `CheckoutSessionReader`, `PaymentRequestPayloadReader`, `SavedCardAccessChecker`; `resolve(?PaymentRequestInterface $paymentRequest = null)` |
| `CapturePaymentRequestHandler`, `CaptureAliasPaymentRequestHandler` constructors | now also take `PaymentRequestPayloadReader` / `SavedCardAccessChecker`, and `CapturePaymentRequestHandler` also `CheckoutSessionReader` (container-built) |
| `PaymentCaptureOutcomeApplier::__construct()` — `$requestStack` replaced | `CheckoutSessionReader` (container-built) |
| `CapturePaymentRequestHandler::__construct()` and `PaymentCaptureContextBuilder::__construct()` — the Shop after-pay and final URL providers dropped | `Url\ReturnUrlProviderInterface` and `Url\FrontUrlResolver`, see [UPGRADE.md](UPGRADE.md) |
| `Provider\PaymentTokenProvider` | none, it was not used |

> [!WARNING]
> Themes overriding `@PayPlugSyliusPayPlugPlugin/shop/hosted_fields/index.html.twig` must add the
> cardholder name input (Stimulus target `holder`) and the hidden `hostedfields_card_holder_name`
> input: a Hosted Fields checkout posted without a valid cardholder name is sent back to the
> payment step with an error message.

Requires `payplug/unified-plugin-core ^1.2.1` (for the nullable `TokenOutput::$idToken` and the
Unified API payment contract: `paymentMethod.hfToken`, `paymentMethod.storedId`).

> [!NOTE]
> A gateway connected before this release shows a "re-authenticate" placeholder instead of the
> account email until the merchant reconnects — the address is only available from the interactive
> OAuth `id_token`, which is minted at login.

Please refer to [github releases](https://github.com/payplug/SyliusPayPlugPlugin/releases) for historical release information.

---

For migration guides and upgrade instructions, see [UPGRADE.md](UPGRADE.md).
For contributing guidelines, see [CONTRIBUTING.md](CONTRIBUTING.md).
