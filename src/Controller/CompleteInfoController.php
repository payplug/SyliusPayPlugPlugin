<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\OneyCompleteInfoOwnershipChecker;
use PayPlug\SyliusPayPlugPlugin\Handler\OneyCompleteInfoEmailHandler;
use PayPlug\SyliusPayPlugPlugin\Handler\OneyCompleteInfoEmailResult;
use PayPlug\SyliusPayPlugPlugin\Model\OneyCompleteInfoDTO;
use PayPlug\SyliusPayPlugPlugin\Validator\OneyInvalidDataRetriever;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Order\Context\CartContextInterface;
use Sylius\Component\Order\Context\CartNotFoundException;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;
use Webmozart\Assert\Assert;

#[AsController]
final class CompleteInfoController extends AbstractController
{
    public function __construct(
        private OneyInvalidDataRetriever $invalidDataRetriever,
        private RepositoryInterface $orderRepository,
        private OneyCompleteInfoOwnershipChecker $ownershipChecker,
        private OneyCompleteInfoEmailHandler $emailHandler,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/{_locale}/payplug/oney_complete_info', name: 'payplug_sylius_oney_complete_info', methods: ['GET', 'POST'])]
    public function __invoke(
        Request $request,
        CartContextInterface $cartContext,
        EntityManagerInterface $entityManager,
    ): Response {
        $sessionCart = $this->findSessionCart($cartContext);
        $order = $this->findOrderByToken($request) ?? $sessionCart;

        if (null === $order || !$this->ownershipChecker->isOwner($order, $sessionCart, $this->getUser())) {
            throw $this->createAccessDeniedException();
        }

        $data = $this->invalidDataRetriever->getForOrder($order);
        $form = $this->createFormForOrder($order, $data);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var OneyCompleteInfoDTO $completeInfo */
            $completeInfo = $form->getData();
            if (
                \array_key_exists('email', $data) &&
                OneyCompleteInfoEmailResult::Taken === $this->emailHandler->handle($order, $completeInfo->email)
            ) {
                $form->get('email')->addError(new FormError(
                    $this->translator->trans('payplug_sylius_payplug_plugin.form.complete_info.email_unavailable'),
                ));

                return $this->renderPopin($form);
            }

            if (\array_key_exists('billing_phone', $data)) {
                Assert::notNull($order->getBillingAddress());
                $order->getBillingAddress()->setPhoneNumber($completeInfo->phone);
            }

            if (\array_key_exists('shipping_phone', $data)) {
                Assert::notNull($order->getShippingAddress());
                $order->getShippingAddress()->setPhoneNumber($completeInfo->phone);
            }
            $entityManager->flush();

            return $this->json([]);
        }

        return $this->renderPopin($form);
    }

    private function findSessionCart(CartContextInterface $cartContext): ?OrderInterface
    {
        try {
            /** @var OrderInterface $cart */
            $cart = $cartContext->getCart();

            return $cart;
        } catch (CartNotFoundException) {
            return null;
        }
    }

    private function findOrderByToken(Request $request): ?OrderInterface
    {
        $tokenValue = $request->query->getString('tokenValue');
        if ('' === $tokenValue) {
            return null;
        }

        $order = $this->orderRepository->findOneBy(['tokenValue' => $tokenValue]);

        return $order instanceof OrderInterface ? $order : null;
    }

    private function renderPopin(FormInterface $form): Response
    {
        return $this->render('@PayPlugSyliusPayPlugPlugin/form/complete_info_popin.html.twig', [
            'form' => $form,
        ]);
    }

    private function createFormForOrder(OrderInterface $order, array $fields): FormInterface
    {
        $completeInfo = new OneyCompleteInfoDTO();
        Assert::notNull($order->getShippingAddress());
        $completeInfo->countryCode = (string) $order->getShippingAddress()->getCountryCode();

        if (\array_key_exists('shipping_phone', $fields) || \array_key_exists('billing_phone', $fields)) {
            // Ask only one phone field
            $fields['phone'] = $fields['shipping_phone'] ?? $fields['billing_phone'];
            unset($fields['shipping_phone'], $fields['billing_phone']);
        }

        $formBuilder = $this->createFormBuilder($completeInfo);
        foreach ($fields as $field => $type) {
            /** @var class-string<FormTypeInterface> $type */
            $formBuilder->add($field, $type, ['required' => true, 'constraints' => [new NotBlank()]]);
        }

        $formBuilder->add('submit', SubmitType::class);

        return $formBuilder->getForm();
    }
}
