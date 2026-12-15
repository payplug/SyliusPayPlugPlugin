<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Gateway\Form\Extension;

use PayPlug\SyliusPayPlugPlugin\Gateway\Form\Extension\PayPlugGatewayConfigurationTypeExtension;
use PayPlug\SyliusPayPlugPlugin\Gateway\Form\Type\AbstractGatewayConfigurationType;
use PayPlug\SyliusPayPlugPlugin\Gateway\Form\Type\PayPlugGatewayConfigurationType;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use Sylius\Bundle\PaymentBundle\Validator\Constraints\SafeGatewayConfigValues;
use Sylius\Bundle\PaymentBundle\Validator\Constraints\SafeGatewayConfigValuesValidator;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Submits the PayPlug gateway config form against Sylius's SafeGatewayConfigValues constraint
 * (Sylius 2.2.13+), with a real validator, in the `sylius` validation group used in production.
 */
final class PayPlugGatewayConfigurationSafeGatewayConfigValuesTest extends TypeTestCase
{
    private const FORBIDDEN_VALUE_MESSAGE = 'sylius.gateway_config.config.forbidden_value';

    protected function setUp(): void
    {
        if (!class_exists(SafeGatewayConfigValues::class)) {
            self::markTestSkipped('Sylius < 2.2.13: SafeGatewayConfigValues does not exist.');
        }

        parent::setUp();
    }

    protected function getExtensions(): array
    {
        return [
            ...parent::getExtensions(),
            new ValidatorExtension($this->createValidator(), false),
        ];
    }

    protected function getTypes(): array
    {
        return [
            new PayPlugGatewayConfigurationType($this->createTranslator()),
        ];
    }

    protected function getTypeExtensions(): array
    {
        return [
            new PayPlugGatewayConfigurationTypeExtension($this->createTranslator()),
        ];
    }

    public function testSubmit_storedConfigWithLegacyPayumHttpClient_passesSafeGatewayConfigValues(): void
    {
        $form = $this->createRootForm([
            PayPlugGatewayFactory::ONE_CLICK => true,
            PayPlugGatewayFactory::DEFERRED_CAPTURE => false,
            PayPlugGatewayFactory::INTEGRATED_PAYMENT => true,
            PayPlugGatewayFactory::HOSTED_FIELDS => false,
            'payum.http_client' => '@payplug_sylius_payplug_plugin.api_client.payplug',
        ]);

        $form->submit($this->integratedPaymentSubmission());

        self::assertTrue($form->isSubmitted());
        self::assertCount(0, $form->getErrors(true), (string) $form->getErrors(true));
        self::assertTrue($form->isValid());
    }

    public function testSubmit_newConfig_passesSafeGatewayConfigValues(): void
    {
        $form = $this->createRootForm([]);

        $form->submit($this->integratedPaymentSubmission());

        self::assertTrue($form->isSubmitted());
        self::assertCount(0, $form->getErrors(true), (string) $form->getErrors(true));
        self::assertTrue($form->isValid());
    }

    public function testSubmit_storedConfigWithAnotherServiceReference_isRejectedBySafeGatewayConfigValues(): void
    {
        $form = $this->createRootForm([
            PayPlugGatewayFactory::ONE_CLICK => false,
            'some_other_key' => '@some_service',
        ]);

        $form->submit($this->integratedPaymentSubmission());

        self::assertTrue($form->isSubmitted());
        self::assertFalse($form->isValid());

        $messages = [];
        foreach ($form->getErrors(true) as $error) {
            $messages[] = $error->getMessage();
        }
        self::assertSame([self::FORBIDDEN_VALUE_MESSAGE], $messages);
    }

    private function createValidator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                (new SafeGatewayConfigValues())->validatedBy() => new SafeGatewayConfigValuesValidator(),
            ]))
            ->getValidator()
        ;
    }

    private function createTranslator(): TranslatorInterface
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id) => $id);

        return $translator;
    }

    /**
     * @return array<string, mixed>
     */
    private function integratedPaymentSubmission(): array
    {
        return [
            'gatewayConfig' => [
                'config' => [
                    PayPlugGatewayFactory::ONE_CLICK => false,
                    PayPlugGatewayFactory::DEFERRED_CAPTURE => false,
                    PayPlugGatewayFactory::DISPLAY_MODE_FIELD => PayPlugGatewayFactory::DISPLAY_MODE_INTEGRATED_PAYMENT,
                    PayPlugGatewayFactory::HF_IDENTIFIER => '',
                ],
            ],
        ];
    }

    /**
     * Builds root -> gatewayConfig -> config, with the constraint Sylius maps on
     * GatewayConfig::config attached to the config form.
     *
     * @param array<string, mixed> $storedConfig
     */
    private function createRootForm(array $storedConfig): FormInterface
    {
        $paymentMethod = new class() {
            public function getId(): ?int
            {
                return 1;
            }
        };

        $root = $this->factory->createBuilder(FormType::class, $paymentMethod, ['data_class' => null]);

        $gatewayConfig = $root->create('gatewayConfig', FormType::class, ['mapped' => false]);
        $gatewayConfig->add('config', PayPlugGatewayConfigurationType::class, [
            'constraints' => [new SafeGatewayConfigValues(groups: ['sylius'])],
            'validation_groups' => AbstractGatewayConfigurationType::VALIDATION_GROUPS,
        ]);

        $root->add($gatewayConfig);

        $form = $root->getForm();
        $form->get('gatewayConfig')->get('config')->setData($storedConfig);

        return $form;
    }
}
