[![License](https://img.shields.io/packagist/l/payplug/sylius-payplug-plugin.svg)](https://github.com/payplug/SyliusPayPlugPlugin/blob/master/LICENSE)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=github-payplug-payplug-syliuspayplugplugin&metric=alert_status&token=af29f9f3fbb3a74caff4e4a4d168bddab858f4dc)](https://sonarcloud.io/summary/new_code?id=github-payplug-payplug-syliuspayplugplugin)
[![Duplicated Lines (%)](https://sonarcloud.io/api/project_badges/measure?project=github-payplug-payplug-syliuspayplugplugin&metric=duplicated_lines_density&token=af29f9f3fbb3a74caff4e4a4d168bddab858f4dc)](https://sonarcloud.io/summary/new_code?id=github-payplug-payplug-syliuspayplugplugin)
[![Code Smells](https://sonarcloud.io/api/project_badges/measure?project=github-payplug-payplug-syliuspayplugplugin&metric=code_smells&token=af29f9f3fbb3a74caff4e4a4d168bddab858f4dc)](https://sonarcloud.io/summary/new_code?id=github-payplug-payplug-syliuspayplugplugin)
[![Coverage](https://sonarcloud.io/api/project_badges/measure?project=github-payplug-payplug-syliuspayplugplugin&metric=coverage&token=af29f9f3fbb3a74caff4e4a4d168bddab858f4dc)](https://sonarcloud.io/summary/new_code?id=github-payplug-payplug-syliuspayplugplugin)
[![Version](https://img.shields.io/packagist/v/payplug/sylius-payplug-plugin.svg)](https://packagist.org/packages/payplug/sylius-payplug-plugin)
[![Total Downloads](https://poser.pugx.org/payplug/sylius-payplug-plugin/downloads)](https://packagist.org/packages/payplug/sylius-payplug-plugin)

<p align="center">
    <a href="https://sylius.com" target="_blank">
        <picture>
         <source media="(prefers-color-scheme: dark)" srcset="https://media.sylius.com/sylius-logo-800-dark.png">
         <source media="(prefers-color-scheme: light)" srcset="https://media.sylius.com/sylius-logo-800.png">
         <img alt="Sylius Logo." src="https://media.sylius.com/sylius-logo-800.png">
        </picture>
    </a>
</p>

<h1 align="center">Payplug payment plugin for Sylius</h1>

<p align="center">This plugin allows you to integrate Payplug payment with Sylius platform app including payment features and refunding orders.</p>

## Requirements

The PayPlug card payment method also supports currencies other than the euro: with the Hosted Fields display mode, and with the redirected display mode when the currency is enabled on your PayPlug account.

In the channel settings, the base currency must still be set to **EUR** for the integrated payment display mode and for the other payment methods (Oney, Bancontact, American Express, Apple Pay, Scalapay and Wero), because they only work in this currency.

In local environment, the plugin will not work properly because you will not be notified of the status of payments from the payment gateway.

> #### ⚠️ Refunds requirements 
> You need to make some adjustments in order to make our plugin worked normally due to a dependency to [refund-plugin](https://github.com/Sylius/RefundPlugin). Please follow those requirements:
> 
> To generate "Credit memos" when refunding, your server need to have the [**WKHTMLTOPDF**](https://wkhtmltopdf.org/) binary as explain in [refund-pluging documentation # Pre-requirements](https://github.com/Sylius/RefundPlugin/tree/master#pre---requirements)

## Compatibility

|        | Version |
|:-------|:--------|
| PHP    | ^8.2    |
| Sylius | ^2.1    |


### With Symfony Flex

#### 1. Allow contrib recipes and require the plugin

```bash
composer config extra.symfony.allow-contrib true
composer require payplug/sylius-payplug-plugin
```

#### 2. Install the Flex recipe

```bash
composer recipes:install payplug/sylius-payplug-plugin --force
```

This automatically registers the bundle, copies configuration files, and sets up assets (on Sylius 2.1+).

#### 3. Apply migrations to your database

```shell
bin/console doctrine:migrations:migrate
```

#### 4. Add Payplug to refundable payment methods for Sylius Refund Plugin in `config/services.yaml`

```yaml
parameters:
    locale: fr_FR
    sylius_refund.supported_gateways:
        - payplug
        - payplug_oney
        - payplug_bancontact
        - payplug_apple_pay
        - payplug_american_express
```

#### 5. Add Traits for Customer and PaymentMethod entities

* App\Entity\Customer\Customer

```php
<?php

declare(strict_types=1);

namespace App\Entity\Customer;

use Doctrine\ORM\Mapping as ORM;
use PayPlug\SyliusPayPlugPlugin\Entity\CardsOwnerInterface;
use PayPlug\SyliusPayPlugPlugin\Entity\Traits\CustomerTrait;
use Sylius\Component\Core\Model\Customer as BaseCustomer;

/**
* @ORM\Entity
* @ORM\Table(name="sylius_customer")
*/
#[ORM\Entity]
#[ORM\Table(name: 'sylius_customer')]
class Customer extends BaseCustomer implements CardsOwnerInterface
{
  use CustomerTrait;
}
```

* App\Entity\Payment\PaymentMethod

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
#[ORM\Entity]
#[ORM\Table(name: 'sylius_payment_method')]
class PaymentMethod extends BasePaymentMethod
{
   use PaymentMethodTrait;

   protected function createTranslation(): PaymentMethodTranslationInterface
   {
       return new PaymentMethodTranslation();
   }
}
```

* App\Entity\Payment\Payment

```php
<?php

declare(strict_types=1);

namespace App\Entity\Payment;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping as ORM;
use PayPlug\SyliusPayPlugPlugin\Entity\Traits\PaymentTrait;
use Sylius\Component\Core\Model\Payment as BasePayment;

/**
* @ORM\Entity
* @ORM\Table(name="sylius_payment")
*/
#[ORM\Entity]
#[ORM\Table(name: 'sylius_payment')]
class Payment extends BasePayment
{
  use PaymentTrait;
}
```

#### 6. Process translations

```bash
php bin/console translation:extract en PayPlugSyliusPayPlugPlugin --dump-messages
php bin/console translation:extract fr PayPlugSyliusPayPlugPlugin --dump-messages
```

#### 7. Clear cache

```bash
bin/console cache:clear
```

🎉 You are now ready to add Payplug Payment method.
In your back-office, go to `Configuration > Payment methods`, then click on `Create` and choose "**Payplug**".

## Logs

If you want to follow the logs in the production environment, you need to add the configuration in `config/packages/prod/monolog.yaml`, logs should be in `var/log/prod.log` which can be searched after the phrase `[Payum]` or `[Payplug]`:

 ```yaml
   monolog:
       handlers:
          ...
          
          payum:
              level: debug
              type: stream
              path: "%kernel.logs_dir%/%kernel.environment%.log"
```
 
## Customization

### Available services you can [decorate](https://symfony.com/doc/current/service_container/service_decoration.html) and forms you can [extend](http://symfony.com/doc/current/form/create_form_type_extension.html)

Run the below command to see what Symfony services are shared with this plugin:
 
```bash
$ bin/console debug:container payplug_sylius_payplug_plugin
```

## Development

See [How to contribute](CONTRIBUTING.md).

## License

This library is under the MIT license.

## Oney Integration

For better Oney integration, you can check the [Oney enhancement documentation](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Oney-Enhancement).

## Authorized Payment

Since 1.11.0, the plugin supports the authorized payment feature. You can check the [Deferred capture documentation](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Deferred-Capture).

## PPRO display eligibility

Bancontact, Wero and Scalapay are shown only for the cart amounts and billing countries PayPlug and the merchant accept. You can check the [PPRO display eligibility documentation](https://github.com/payplug/SyliusPayPlugPlugin/wiki/PPRO-Display-Eligibility).

## Scalapay widget

The Scalapay installment widget can be shown on the product page, the cart page and at checkout once the merchant turns it on (it is off by default). You can check the [Scalapay widget documentation](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Scalapay-Widget).

## PPRO display eligibility

Bancontact, Wero and Scalapay are shown only for the cart amounts and billing countries PayPlug and the merchant accept. You can check the [PPRO display eligibility documentation](https://github.com/payplug/SyliusPayPlugPlugin/wiki/PPRO-Display-Eligibility).

## Scalapay widget

The Scalapay installment widget can be shown on the product page, the cart page and at checkout once the merchant turns it on (it is off by default). You can check the [Scalapay widget documentation](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Scalapay-Widget).

## Headless payment request payload

On the Shop API, the shopper's Oney installment plan and saved card are sent in the `payload` of the payment request, checked against a strict contract per payment method. You can check the [Headless payment request payload documentation](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Headless-Payment-Request-Payload).

## Front return URLs

A decoupled front can send `return_url` and `cancel_url` in the payload of a Shop API payment request, so the shopper lands back on the front after paying or cancelling. The URLs each channel accepts are configured under `pay_plug_sylius_pay_plug.headless.allowed_return_urls`. You can check the configuration, the payload contract and what the front does on return in [UPGRADE.md](UPGRADE.md#front-return-and-cancel-urls-pre-3955).

## Card payments on the Shop API

A decoupled front can pay with Hosted Fields or Integrated Payment through the Shop API alone, without the Twig checkout. You can check the payloads, the errors and how to display the 3-D Secure page safely in [UPGRADE.md](UPGRADE.md#card-payments-on-the-shop-api-pre-3959).

## Oney and Scalapay on the Shop API

A decoupled front can read the Oney eligibility and simulation of a cart, and the Scalapay widget settings, as JSON from the Shop API. You can check the routes, the response shapes and the reason codes in [UPGRADE.md](UPGRADE.md#oney-and-scalapay-on-the-shop-api-pre-3960).

## Doc
- [Development](https://github.com/payplug/SyliusPayPlugPlugin/wiki/Development)
- [Release Process](RELEASE.md)
