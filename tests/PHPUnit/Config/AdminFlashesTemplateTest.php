<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use Doctrine\Common\Collections\ArrayCollection;
use PayPlug\SyliusPayPlugPlugin\Checker\GatewayChannelConflictChecker;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\HasNoGatewayChannelConflict;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\HasNoGatewayChannelConflictValidator;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * `payplug_error` flashes are messages holding HTML (support links), rendered raw; only the values
 * placed into them may be escaped.
 */
final class AdminFlashesTemplateTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const STRUCTURED_KEY = 'payplug_sylius_payplug_plugin.test.structured';

    private const CHANNEL_CONFLICT_KEY = 'payplug_sylius_payplug_plugin.form.gateway_channel_conflict';

    public function testAnEmptyFlashBagRendersTheContainerOnly(): void
    {
        self::assertSame('<div class="container-xl" data-test-payplug-flashes-container>' . "\n" . '</div>', trim($this->render('fr', [])));
    }

    public function testAStringFlashIsRenderedInsideTheErrorAlert(): void
    {
        $html = $this->render('fr', ['payplug_sylius_payplug_plugin.admin.payment_method_disabled']);

        self::assertStringContainsString('alert-danger', $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertSame(
            ['⚠️ La méthode de paiement a été désactivée car certains critères de validation ne sont pas remplis.'],
            $this->descriptions($html),
        );
    }

    /**
     * @dataProvider locales
     */
    public function testTheDisabledMethodKeyIsTranslated(string $locale, string $expected): void
    {
        self::assertSame([$expected], $this->descriptions($this->render($locale, ['payplug_sylius_payplug_plugin.admin.payment_method_disabled'])));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'fr' => ['fr', '⚠️ La méthode de paiement a été désactivée car certains critères de validation ne sont pas remplis.'];
        yield 'en' => ['en', '⚠️ The payment method has been disabled because some validation criteria are not met.'];
        yield 'it' => ['it', '⚠️ Il metodo di pagamento è stato disattivato perché alcuni criteri di validazione non sono soddisfatti.'];
    }

    /**
     * Violation messages whose key is in the validators domain reach the flash bag already translated, support links included.
     *
     * @dataProvider violationMessagesWithLinks
     */
    public function testAViolationMessageKeepsItsSupportLink(string $locale, string $key, string $link): void
    {
        $message = $this->translator($locale)->trans($key, [], 'validators');
        self::assertStringContainsString($link, $message);

        self::assertSame([trim($message)], $this->descriptions($this->render($locale, [$message])));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function violationMessagesWithLinks(): iterable
    {
        $mailto = '<a href="mailto:support@payplug.com" target="_blank">support@payplug.com</a>';

        foreach (['fr', 'en', 'it'] as $locale) {
            yield $locale . ' permission' => [$locale, 'payplug_sylius_payplug_plugin.permission.error', $mailto];
            yield $locale . ' one click' => [$locale, 'payplug_sylius_payplug_plugin.one_click.can_not_save_cards', $mailto];
        }
        yield 'fr bancontact' => [
            'fr',
            'payplug_sylius_payplug_plugin.payplug_bancontact.can_not_save_method_no_access',
            '<a href="https://support.payplug.com/hc/fr/requests/new?ticket_form_id=4583813991452" target="_blank" style="color:black;">ce formulaire</a>',
        ];
    }

    /**
     * The key has no entry in the `validators` domain the validator translates in, so the violation
     * and the flash carry the raw key. Once it is translated there, the message assertions flip and
     * the escaped parameters keep the names as text in the flash.
     */
    public function testTheChannelConflictViolationReachesTheFlashUntranslatedWithEscapedParameters(): void
    {
        $repository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $repository->method('findEnabledByGatewayName')->willReturn([
            $this->paymentMethod(7, '<script>alert(1)</script>', 'WEB<b>'),
        ]);

        $validator = Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                HasNoGatewayChannelConflictValidator::class => new HasNoGatewayChannelConflictValidator(
                    new GatewayChannelConflictChecker($repository),
                ),
            ]))
            ->setTranslator($this->translator('fr'))
            ->setTranslationDomain('validators')
            ->getValidator();

        $violations = $validator->validate(
            $this->paymentMethod(8, 'CB', 'WEB<b>'),
            [new HasNoGatewayChannelConflict()],
            ['Default', 'sylius'],
        );

        self::assertCount(1, $violations);
        self::assertSame(self::CHANNEL_CONFLICT_KEY, $violations[0]->getMessage());
        self::assertSame(
            ['%channel%' => 'WEB&lt;b&gt;', '%payment_method%' => '&lt;script&gt;alert(1)&lt;/script&gt;'],
            $violations[0]->getParameters(),
        );
        self::assertSame([self::CHANNEL_CONFLICT_KEY], $this->descriptions($this->render('fr', [$violations[0]->getMessage()])));
    }

    public function testAStructuredFlashKeepsTheMarkupOfItsMessage(): void
    {
        $html = $this->render('fr', [[
            'message' => self::STRUCTURED_KEY,
            'parameters' => ['%channel%' => 'WEB_FR', '%count%' => 2],
        ]]);

        self::assertSame(
            ['Le canal <strong>WEB_FR</strong> (2) : <a href="mailto:support@payplug.com" target="_blank">support@payplug.com</a>'],
            $this->descriptions($html),
        );
    }

    public function testAStructuredFlashRendersExactlyLikeTheSameMessageGivenAsAString(): void
    {
        $parameters = ['%channel%' => 'WEB_FR', '%count%' => 2];

        self::assertSame(
            $this->render('fr', [$this->translator('fr')->trans(self::STRUCTURED_KEY, $parameters, 'flashes')]),
            $this->render('fr', [['message' => self::STRUCTURED_KEY, 'parameters' => $parameters]]),
        );
    }

    public function testAScriptInAStructuredFlashParameterIsShownAsText(): void
    {
        $html = $this->render('fr', [[
            'message' => self::STRUCTURED_KEY,
            'parameters' => ['%channel%' => '<script>alert(1)</script>', '%count%' => 'R&D'],
        ]]);

        self::assertStringNotContainsString('<script>', $html);
        self::assertSame(
            ['Le canal <strong>&lt;script&gt;alert(1)&lt;/script&gt;</strong> (R&amp;D) : <a href="mailto:support@payplug.com" target="_blank">support@payplug.com</a>'],
            $this->descriptions($html),
        );
    }

    /**
     * @param list<string|array<string, mixed>> $flashes
     */
    private function render(string $locale, array $flashes): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::ROOT . '/templates', 'PayPlugSyliusPayPlugPlugin');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension($this->translator($locale)));
        $twig->addFunction(new TwigFunction('sylius_test_html_attribute', static fn (string $name): string => 'data-test-' . $name, ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('ux_icon', static fn (string $name): string => '<svg data-icon="' . $name . '"></svg>', ['is_safe' => ['html']]));

        $session = new Session(new MockArraySessionStorage());
        // A session without attributes counts as empty for `|default`, an admin session never is.
        $session->set('_security_admin', 'token');
        foreach ($flashes as $flash) {
            $session->getFlashBag()->add('payplug_error', $flash);
        }

        $app = new class($session) {
            public function __construct(public readonly Session $session)
            {
            }
        };

        return $twig->render('@PayPlugSyliusPayPlugPlugin/admin/shared/flashes.html.twig', ['app' => $app]);
    }

    private function translator(string $locale): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addLoader('array', new ArrayLoader());
        foreach (['messages', 'validators', 'flashes'] as $domain) {
            $translator->addResource('yaml', sprintf('%s/translations/%s.%s.yml', self::ROOT, $domain, $locale), $locale, $domain);
        }
        $translator->addResource('array', [
            self::STRUCTURED_KEY => 'Le canal <strong>%channel%</strong> (%count%) : <a href="mailto:support@payplug.com" target="_blank">support@payplug.com</a>',
        ], $locale, 'flashes');

        return $translator;
    }

    /**
     * @return list<string>
     */
    private function descriptions(string $html): array
    {
        preg_match_all('#<div class="alert-description">\s*(.*?)\s*</div>#s', $html, $matches);

        return $matches[1];
    }

    private function paymentMethod(int $id, string $name, string $channelCode): PaymentMethodInterface
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn(PayPlugGatewayFactory::FACTORY_NAME);

        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn($channelCode);

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getId')->willReturn($id);
        $paymentMethod->method('getName')->willReturn($name);
        $paymentMethod->method('isEnabled')->willReturn(true);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('getChannels')->willReturn(new ArrayCollection([$channel]));

        return $paymentMethod;
    }
}
