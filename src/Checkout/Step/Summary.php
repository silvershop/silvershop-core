<?php

declare(strict_types=1);

namespace SilverShop\Checkout\Step;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\Checkout;
use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\Notes;
use SilverShop\Checkout\Component\Terms;
use SilverShop\Extension\OrderManipulationExtension;
use SilverShop\Forms\PaymentForm;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Security\Security;
use SilverStripe\Model\ArrayData;

class Summary extends CheckoutStep
{
    private static array $allowed_actions = [
        'summary',
        'ConfirmationForm',
    ];

    public function summary(): HTTPResponse|array
    {
        if (($redirect = $this->redirectToFirstIncompleteCheckoutStep()) !== null) {
            return $redirect;
        }

        $paymentForm = $this->ConfirmationForm();
        return [
            'OrderForm' => $paymentForm,
        ];
    }

    public function ConfirmationForm(): ?PaymentForm
    {
        $order = ShoppingCart::curr();
        if (!$order instanceof Order) {
            // The cart is gone: the order was just placed (the form sent twice, the back button) or the session
            // ended. Show the order just placed, else the checkout page.
            $placed = $this->lastPlacedOrder();
            $this->getOwner()->redirect(
                $placed instanceof Order ? $this->getOwner()->Link('order/' . $placed->ID) : $this->getOwner()->Link()
            );
            return null;
        }

        $checkoutComponentConfig = CheckoutComponentConfig::create($order, false);
        $checkoutComponentConfig->addComponent(Notes::create());
        $checkoutComponentConfig->addComponent(Terms::create());

        $this->getOwner()->extend('updateConfirmationComponentConfig', $checkoutComponentConfig);

        $paymentForm = PaymentForm::create($this->getOwner(), 'ConfirmationForm', $checkoutComponentConfig);
        $paymentForm->setFailureLink($this->getOwner()->Link('summary'));

        $this->getOwner()->extend('updateConfirmationForm', $paymentForm);

        return $paymentForm;
    }

    /**
     * The most recent order placed in this session, if any.
     */
    protected function lastPlacedOrder(): ?Order
    {
        $ids = OrderManipulationExtension::get_session_order_ids() ?? [];
        if (!$ids) {
            return null;
        }
        $order = Order::get()->byID((int) max($ids));

        return $order instanceof Order && !$order->IsCart() ? $order : null;
    }

    public function getFirstIncompleteCheckoutStep(): ?string
    {
        $order = ShoppingCart::curr();
        if (!$order instanceof Order) {
            return null;
        }

        $steps = $this->getOwner()->getSteps();
        $checkout = Checkout::get($order);
        $firstIncompleteStep = null;
        if (isset($steps['membership']) && $checkout && !$checkout->validateMember(Security::getCurrentUser())) {
            $firstIncompleteStep = 'membership';
        }

        if (!$firstIncompleteStep && isset($steps['contactdetails']) && !$this->hasContactDetails($order)) {
            $firstIncompleteStep = 'contactdetails';
        }

        if (!$firstIncompleteStep
            && isset($steps['shippingaddress'])
            && !$this->hasValidAddress((int) $order->ShippingAddressID, $order->ShippingAddress())
        ) {
            $firstIncompleteStep = 'shippingaddress';
        }

        if (!$firstIncompleteStep
            && isset($steps['billingaddress'])
            && !$this->hasValidAddress((int) $order->BillingAddressID, $order->BillingAddress())
        ) {
            $firstIncompleteStep = 'billingaddress';
        }

        if (!$firstIncompleteStep
            && isset($steps['paymentmethod'])
            && $checkout
            && !$checkout->getSelectedPaymentMethod()
        ) {
            $firstIncompleteStep = 'paymentmethod';
        }

        $stepResult = ArrayData::create([
            'Step' => $firstIncompleteStep,
        ]);
        $this->getOwner()->extend('updateFirstIncompleteCheckoutStep', $stepResult, $order, $steps, $checkout);

        return $stepResult->getField('Step');
    }

    public function getFirstIncompleteCheckoutStepLink(): ?string
    {
        $step = $this->getFirstIncompleteCheckoutStep();

        if (!$step) {
            return null;
        }

        return $this->getOwner()->Link($step);
    }

    protected function redirectToFirstIncompleteCheckoutStep(): ?HTTPResponse
    {
        $link = $this->getFirstIncompleteCheckoutStepLink();
        if (!$link) {
            return null;
        }

        return $this->getOwner()->redirect($link);
    }

    protected function hasContactDetails(Order $order): bool
    {
        $hasContactDetailsResult = ArrayData::create([
            'HasContactDetails' => !empty($order->FirstName) && !empty($order->Surname) && !empty($order->Email),
        ]);
        $this->getOwner()->extend('updateHasContactDetails', $hasContactDetailsResult, $order);

        return (bool) $hasContactDetailsResult->getField('HasContactDetails');
    }

    protected function hasValidAddress(int $addressID, Address $address): bool
    {
        return $address->exists() && $addressID > 0 && $address->validate()->isValid();
    }
}
