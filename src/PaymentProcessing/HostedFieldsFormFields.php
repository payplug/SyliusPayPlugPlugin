<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentProcessing;

/**
 * Names of the card fields, shared by the checkout form and the Shop API payload.
 */
final class HostedFieldsFormFields
{
    public const PREFIX = 'hostedfields_';

    public const TOKEN = 'hostedfields_token';

    public const SELECTED_BRAND = 'hostedfields_selected_brand';

    public const SAVE_CARD = 'hostedfields_save_card';

    public const LAST4 = 'hostedfields_last4';

    public const EXP_MONTH = 'hostedfields_exp_month';

    public const EXP_YEAR = 'hostedfields_exp_year';

    public const COUNTRY = 'hostedfields_country';

    public const CARD_HOLDER_NAME = 'hostedfields_card_holder_name';
}
