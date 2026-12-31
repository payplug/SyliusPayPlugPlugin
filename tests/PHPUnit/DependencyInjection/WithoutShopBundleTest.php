<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\DependencyInjection;

use PayPlug\SyliusPayPlugPlugin\DependencyInjection\PayPlugSyliusPayPlugExtension;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProvider;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProviderInterface;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The Sylius test application cannot boot without the ShopBundle (its own configuration imports
 * it), so the plugin's service definitions are checked here instead.
 */
final class WithoutShopBundleTest extends TestCase
{
    private const ALLOWLIST = ['WEB_FR' => ['https://front.test/']];

    public function testNoPluginServiceRequiresAShopService(): void
    {
        $required = [];
        foreach ($this->pluginContainer()->getDefinitions() as $id => $definition) {
            foreach ($this->references($definition) as $reference) {
                if (
                    str_starts_with((string) $reference, 'sylius_shop.') &&
                    ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE === $reference->getInvalidBehavior()
                ) {
                    $required[] = $id . ' -> ' . $reference;
                }
            }
        }

        self::assertSame([], $required);
    }

    public function testNoPluginClassAutowiresAShopService(): void
    {
        $autowired = [];
        foreach ($this->pluginContainer()->getDefinitions() as $definition) {
            $class = $definition->getClass();
            if (null === $class || !str_starts_with($class, 'PayPlug\\SyliusPayPlugPlugin\\') || !class_exists($class)) {
                continue;
            }

            $constructor = (new \ReflectionClass($class))->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                foreach ($parameter->getAttributes(Autowire::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    $value = $attribute->newInstance()->value;
                    if (\is_string($value) || $value instanceof Reference) {
                        if (str_contains((string) $value, 'sylius_shop')) {
                            $autowired[] = $class . '::$' . $parameter->getName();
                        }
                    }
                }
            }
        }

        self::assertSame([], $autowired);
    }

    public function testTheReturnUrlProviderTakesTheShopProvidersOnlyIfTheyExist(): void
    {
        $arguments = $this->pluginContainer()->getDefinition(ReturnUrlProvider::class)->getArguments();

        foreach (['$shopAfterPayUrlProvider', '$shopFinalUrlProvider'] as $name) {
            self::assertInstanceOf(Reference::class, $arguments[$name]);
            self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $arguments[$name]->getInvalidBehavior());
        }
    }

    public function testTheReturnUrlProviderCompilesAndServesAFrontUrlWithoutTheShopBundle(): void
    {
        $plugin = $this->pluginContainer();
        $container = new ContainerBuilder();
        $container->setParameter(
            'payplug_sylius_payplug_plugin.headless.allowed_return_urls',
            $plugin->getParameter('payplug_sylius_payplug_plugin.headless.allowed_return_urls'),
        );
        $container->register(UrlGeneratorInterface::class)->setSynthetic(true)->setPublic(true);
        foreach ([ReturnUrlProvider::class, FrontUrlResolver::class, FrontUrlValidator::class] as $id) {
            $definition = $plugin->getDefinition($id);
            // The other bindings of the plugin prototype target services this container leaves out.
            $definition->setBindings(array_intersect_key($definition->getBindings(), ['$allowedReturnUrls' => true]));
            $container->setDefinition($id, $definition);
        }
        $container->setAlias(ReturnUrlProviderInterface::class, ReturnUrlProvider::class)->setPublic(true);
        $container->getDefinition(FrontUrlResolver::class)->setPublic(true);

        $container->compile();
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://shop.test/payplug/payment-requests/h/return');
        $container->set(UrlGeneratorInterface::class, $urlGenerator);

        /** @var ReturnUrlProviderInterface $provider */
        $provider = $container->get(ReturnUrlProviderInterface::class);
        /** @var FrontUrlResolver $frontUrlResolver */
        $frontUrlResolver = $container->get(FrontUrlResolver::class);
        $paymentRequest = $this->paymentRequest(['return_url' => 'https://front.test/return']);

        self::assertSame(
            'https://shop.test/payplug/payment-requests/h/return',
            $provider->getReturnUrl($paymentRequest, $frontUrlResolver->resolve($paymentRequest)),
        );
        self::assertNull($provider->getFinalUrl(new Payment()));
    }

    private function pluginContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new PayPlugSyliusPayPlugExtension())->load([['headless' => ['allowed_return_urls' => self::ALLOWLIST]]], $container);

        return $container;
    }

    /**
     * @return iterable<Reference>
     */
    private function references(mixed $value): iterable
    {
        if ($value instanceof Reference) {
            yield $value;

            return;
        }

        if ($value instanceof Definition) {
            yield from $this->references($value->getArguments());
            yield from $this->references($value->getProperties());
            yield from $this->references($value->getMethodCalls());
            yield from $this->references($value->getFactory());
            yield from $this->references($value->getConfigurator());

            return;
        }

        if ($value instanceof ArgumentInterface) {
            yield from $this->references($value->getValues());

            return;
        }

        if (\is_array($value)) {
            foreach ($value as $item) {
                yield from $this->references($item);
            }
        }
    }

    /**
     * @param array<string, string> $payload
     */
    private function paymentRequest(array $payload): PaymentRequest
    {
        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $order = new Order();
        $order->setChannel($channel);
        $payment = new Payment();
        $payment->setOrder($order);
        $paymentRequest = new PaymentRequest($payment, new PaymentMethod());
        $paymentRequest->setPayload($payload);
        (new \ReflectionProperty(PaymentRequest::class, 'hash'))->setValue($paymentRequest, Uuid::v4());

        return $paymentRequest;
    }
}
