<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * PRE-3628's per-channel rule, as a constraint rather than only a form listener.
 *
 * `PaymentMethodTypeExtension` enforces it on the admin form, which is where a merchant meets it.
 * This constraint widens that to writes carrying no form — but only as far as
 * `PaymentMethodValidator::process()` reaches: `PostSavePaymentMethodEventListener::onUpdate()` when
 * `renew_oauth` is not set, and the OAuth callback once it succeeds. A method created, or renewed
 * while it holds no credentials, stays disabled until that callback.
 *
 * So the rule is *not* enforced on:
 *  - updates that renew the OAuth credentials of a connected method and are not completed: they
 *    take the `startOAuth()` branch and leave the method as it is;
 *  - anything bypassing the resource controller entirely (fixtures, console commands, a direct
 *    `$paymentMethod->enable()`).
 *
 * A conflicting config written outside the resource controller is therefore caught on its next
 * ordinary update rather than when written. This is a pre-existing gap — the `canBeCreated()` check
 * that preceded PRE-3628 had the identical hole — and closing it properly means a class-level
 * constraint on `PaymentMethodInterface` in the resource's validation config, not another hook
 * here. Until then the invariant is a strong default, not a guarantee: read it as such wherever
 * code assumes at most one enabled gateway per factory per channel.
 *
 * @Annotation
 */
final class HasNoGatewayChannelConflict extends Constraint
{
    /** @var string */
    public $message = 'payplug_sylius_payplug_plugin.form.gateway_channel_conflict';

    public function validatedBy(): string
    {
        return HasNoGatewayChannelConflictValidator::class;
    }
}
