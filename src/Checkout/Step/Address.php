<?php

declare(strict_types=1);

namespace SilverShop\Checkout\Step;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Checkout\Component\BillingAddress;
use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\ShippingAddress;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormAction;

class Address extends CheckoutStep
{
    private static array $allowed_actions = [
        'shippingaddress',
        'ShippingAddressForm',
        'setshippingaddress',
        'billingaddress',
        'BillingAddressForm',
        'setbillingaddress',
    ];

    public function shippingconfig(): CheckoutComponentConfig
    {
        $checkoutComponentConfig = CheckoutComponentConfig::create(ShoppingCart::curr());
        $checkoutComponentConfig->addComponent(ShippingAddress::create());

        return $checkoutComponentConfig;
    }

    public function shippingaddress(): array
    {
        $checkoutForm = $this->ShippingAddressForm();
        $checkoutForm->Fields()->push(
            CheckboxField::create(
                'SeperateBilling',
                _t(__CLASS__ . '.SeperateBilling', 'Bill to a different address from this')
            )
        );
        $order = $this->shippingconfig()->getOrder();
        if ($order->BillingAddressID !== $order->ShippingAddressID) {
            $checkoutForm->loadDataFrom(['SeperateBilling' => 1]);
        }

        return ['OrderForm' => $checkoutForm];
    }

    public function ShippingAddressForm(): CheckoutForm
    {
        $checkoutForm = CheckoutForm::create($this->getOwner(), 'ShippingAddressForm', $this->shippingconfig());
        $checkoutForm->setActions(
            FieldList::create(
                FormAction::create('setshippingaddress', _t('SilverShop\Checkout\Step\CheckoutStep.Continue', 'Continue'))
            )
        );
        $this->getOwner()->extend('updateShippingAddressForm', $checkoutForm);

        return $checkoutForm;
    }

    public function setshippingaddress(array $data, $form): HTTPResponse
    {
        // The form's own config: it also holds components other modules added through updateShippingAddressForm.
        $config = $form instanceof CheckoutForm ? $form->getConfig() : $this->shippingconfig();
        $config->setData($form->getData());
        $step = null;
        if (isset($data['SeperateBilling']) && $data['SeperateBilling']) {
            $step = 'billingaddress';
        } else {
            //ensure billing address = shipping address, when appropriate
            $order = $config->getOrder();
            $order->BillingAddressID = $order->ShippingAddressID;
            $order->write();
        }

        return $this->getOwner()->redirect($this->NextStepLink($step));
    }

    public function billingconfig(): CheckoutComponentConfig
    {
        $checkoutComponentConfig = CheckoutComponentConfig::create(ShoppingCart::curr());
        $checkoutComponentConfig->addComponent(BillingAddress::create());

        return $checkoutComponentConfig;
    }

    public function billingaddress(): array
    {
        return ['OrderForm' => $this->BillingAddressForm()];
    }

    public function BillingAddressForm(): CheckoutForm
    {
        $checkoutForm = CheckoutForm::create($this->getOwner(), 'BillingAddressForm', $this->billingconfig());
        $checkoutForm->setActions(
            FieldList::create(
                FormAction::create('setbillingaddress', _t('SilverShop\Checkout\Step\CheckoutStep.Continue', 'Continue'))
            )
        );
        $this->getOwner()->extend('updateBillingAddressForm', $checkoutForm);

        return $checkoutForm;
    }

    public function setbillingaddress($data, $form): HTTPResponse
    {
        $config = $form instanceof CheckoutForm ? $form->getConfig() : $this->billingconfig();
        $config->setData($form->getData());
        return $this->getOwner()->redirect($this->NextStepLink());
    }
}
