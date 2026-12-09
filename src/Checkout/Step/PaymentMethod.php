<?php

declare(strict_types=1);

namespace SilverShop\Checkout\Step;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\Checkout;
use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\Payment;
use SilverShop\Forms\CheckoutForm;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormAction;
use SilverStripe\Omnipay\GatewayInfo;

class PaymentMethod extends CheckoutStep
{
    private static array $allowed_actions = [
        'paymentmethod',
        'PaymentMethodForm',
    ];

    protected function checkoutconfig(): CheckoutComponentConfig
    {
        $checkoutComponentConfig = CheckoutComponentConfig::create(ShoppingCart::curr(), false);
        $checkoutComponentConfig->addComponent(Payment::create());

        return $checkoutComponentConfig;
    }

    public function paymentmethod(): HTTPResponse|array
    {
        $gateways = GatewayInfo::getSupportedGateways();
        if (count($gateways) === 1) {
            return $this->getOwner()->redirect($this->NextStepLink());
        }

        return [
            'OrderForm' => $this->PaymentMethodForm(),
        ];
    }

    public function PaymentMethodForm(): CheckoutForm
    {
        $checkoutForm = CheckoutForm::create($this->getOwner(), 'PaymentMethodForm', $this->checkoutconfig());
        $checkoutForm->setActions(
            FieldList::create(
                FormAction::create('setpaymentmethod', _t('SilverShop\Checkout\Step\CheckoutStep.Continue', 'Continue'))
            )
        );
        $this->getOwner()->extend('updatePaymentMethodForm', $checkoutForm);

        return $checkoutForm;
    }

    public function setpaymentmethod($data, $form): HTTPResponse
    {
        // The form's own config: it also holds components other modules added through updatePaymentMethodForm.
        $config = $form instanceof CheckoutForm ? $form->getConfig() : $this->checkoutconfig();
        $config->setData($form->getData());
        return $this->getOwner()->redirect($this->NextStepLink());
    }

    public function SelectedPaymentMethod(): string|array
    {
        return Checkout::get($this->getOwner()->Cart())->getSelectedPaymentMethod(true);
    }
}
