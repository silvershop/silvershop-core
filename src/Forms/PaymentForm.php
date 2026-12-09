<?php

declare(strict_types=1);

namespace SilverShop\Forms;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\Checkout;
use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\CheckoutComponentNamespaced;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Order;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\RequestHandler;
use SilverStripe\Forms\Form;
use SilverStripe\Omnipay\GatewayFieldsFactory;
use SilverStripe\Omnipay\GatewayInfo;

class PaymentForm extends CheckoutForm
{
    protected const SUMMARY_CONFIRMATION_FORM_NAME = 'ConfirmationForm';

    /**
     * @var string URL to redirect the user to on payment success.
     * Not the same as the "confirm" action in {@link PaymentGatewayController}.
     */
    protected string $successlink = '';

    /**
     * @var string URL to redirect the user to on payment failure.
     * Not the same as the "cancel" action in {@link PaymentGatewayController}.
     */
    protected string $failurelink = '';

    /**
     * @var OrderProcessor
     */
    protected $orderProcessor;

    public function __construct(RequestHandler $requestHandler, $name, CheckoutComponentConfig $checkoutComponentConfig)
    {
        parent::__construct($requestHandler, $name, $checkoutComponentConfig);

        $this->orderProcessor = OrderProcessor::create($checkoutComponentConfig->getOrder());
    }

    public function setSuccessLink(string $link): void
    {
        $this->successlink = $link;
    }

    public function getSuccessLink(): string
    {
        return $this->successlink;
    }

    public function setFailureLink(string $link): void
    {
        $this->failurelink = $link;
    }

    public function getFailureLink(): string
    {
        return $this->failurelink;
    }

    public function checkoutSubmit($data, $form): HTTPResponse
    {
        if ($this->shouldRedirectToFirstIncompleteCheckoutStep()) {
            $stepLink = $this->controller->getFirstIncompleteCheckoutStepLink();
            if ($stepLink) {
                return $this->controller->redirect($stepLink);
            }
        }

        // form validation has passed by this point, so we can save data
        $this->config->setData($form->getData());
        $order = $this->config->getOrder();

        // Lines removed in this request: stop here too, the payment page doesn't show the order (the data is saved).
        $itemsRemovedResponse = $this->redirectIfItemsRemoved($order, $form);
        if ($itemsRemovedResponse instanceof HTTPResponse) {
            return $itemsRemovedResponse;
        }

        $gateway = Checkout::get($order)->getSelectedPaymentMethod(false);
        if (GatewayInfo::isOffsite($gateway)
            || GatewayInfo::isManual($gateway)
            || $this->config->hasComponentWithPaymentData()
        ) {
            return $this->submitpayment($data, $form);
        }

        return $this->controller->redirect(
            $this->controller->Link('payment') //assumes CheckoutPage
        );
    }

    protected function shouldRedirectToFirstIncompleteCheckoutStep(): bool
    {
        return $this->getName() === self::SUMMARY_CONFIRMATION_FORM_NAME
            && $this->controller
            && $this->controller->hasMethod('getFirstIncompleteCheckoutStepLink');
    }

    /**
     * Behaviour can be overwritten by creating a processPaymentResponse method
     * on the controller owning this form. It takes a Symfony\Component\HttpFoundation\Response argument,
     * and expects an SS_HTTPResponse in return.
     */
    public function submitpayment($data, $form)
    {
        $data = $form->getData();

        $cancelUrl = in_array($this->getFailureLink(), ['', '0'], true) ? $this->controller->Link() : $this->getFailureLink();

        $order = $this->config->getOrder();

        $itemsRemovedResponse = $this->redirectIfItemsRemoved($order, $form);
        if ($itemsRemovedResponse instanceof HTTPResponse) {
            return $itemsRemovedResponse;
        }

        // final recalculation, before making payment
        $order->calculate();
        
        if ($order->isChanged()) {
            $order->write();
        }

        // Never take a payment for a cart that can't become an order (no items left, for example).
        if ($order->IsCart() && !$this->orderProcessor->canPlace($order)) {
            $form->sessionMessage($this->orderProcessor->getError(), 'bad');
            return $this->redirectToFailureLink();
        }
        
        // handle cases where order total is 0. Note that the order will appear
        // as "paid", but without a Payment record attached.
        if ($order->GrandTotal() == 0 && Order::config()->get('allow_zero_order_total')) {
            if (!$this->orderProcessor->placeOrder()) {
                $form->sessionMessage($this->orderProcessor->getError());
                return $this->controller->redirectBack();
            }

            return $this->controller->redirect($this->getSuccessLink());
        }

        // try to place order before payment, if configured
        if (Order::config()->get('place_before_payment')) {
            if (!$this->orderProcessor->placeOrder()) {
                $form->sessionMessage($this->orderProcessor->getError());
                return $this->controller->redirectBack();
            }

            $cancelUrl = $this->orderProcessor->getReturnUrl();
        }

        // if we got here from checkoutSubmit and there's a namespaced Component that provides payment data,
        // we need to strip the inputs down to only the checkout component.
        $arrayList = $this->config->getComponents();
        if ($arrayList->first() instanceof CheckoutComponentNamespaced) {
            foreach ($arrayList as $component) {
                if ($component->Proxy()->providesPaymentData()) {
                    $data = array_merge($data, $component->unnamespaceData($data));
                }
            }
        }

        $gateway = Checkout::get($order)->getSelectedPaymentMethod(false);
        $gatewayFieldsFactory = GatewayFieldsFactory::create($gateway);

        // This is where the payment is actually attempted
        $paymentResponse = $this->orderProcessor->makePayment(
            $gateway,
            $gatewayFieldsFactory->normalizeFormData($data),
            $this->getSuccessLink(),
            $cancelUrl
        );

        $response = null;
        if ($this->controller->hasMethod('processPaymentResponse')) {
            $response = $this->controller->processPaymentResponse($paymentResponse, $form);
        } elseif ($paymentResponse && !$paymentResponse->isError()) {
            $response = $paymentResponse->redirectOrRespond();
        } else {
            $form->sessionMessage($this->orderProcessor->getError(), 'bad');
            $response = $this->controller->redirectBack();
        }

        return $response;
    }

    /**
     * Lines were removed from this cart while this request loaded it (no longer for sale): the customer hasn't seen
     * the order as it is now, so don't take a payment for it. Returns the redirect back to the order, or null.
     */
    protected function redirectIfItemsRemoved(Order $order, Form $form): ?HTTPResponse
    {
        if (!$order->IsCart() || ShoppingCart::singleton()->getRemovedUnavailableCount($order) === 0) {
            return null;
        }

        $form->sessionMessage(
            _t(
                __CLASS__ . '.ItemsRemoved',
                'Some items in your order are no longer available and were removed. Please check your order and '
                . 'place it again.'
            ),
            'bad'
        );

        return $this->redirectToFailureLink();
    }

    /**
     * To the failure link when set (the summary step, for its confirmation form), else back to the previous page.
     */
    protected function redirectToFailureLink(): HTTPResponse
    {
        $failureLink = $this->getFailureLink();

        return in_array($failureLink, ['', '0'], true)
            ? $this->controller->redirectBack()
            : $this->controller->redirect($failureLink);
    }

    public function setOrderProcessor(OrderProcessor $orderProcessor): void
    {
        $this->orderProcessor = $orderProcessor;
    }

    /**
     * @return OrderProcessor
     */
    public function getOrderProcessor()
    {
        return $this->orderProcessor;
    }
}
