<?php

declare(strict_types=1);

namespace SilverShop\Tests\Extension;

use SilverShop\Checkout\Component\Notes;
use SilverShop\Forms\CheckoutForm;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\Form;

/**
 * Adds a component to the shipping address step, as another module would through updateShippingAddressForm.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class SteppedCheckoutExtensionTest_AddressNotes extends Extension implements TestOnly
{
    public function updateShippingAddressForm(Form $form): void
    {
        if (!$form instanceof CheckoutForm) {
            return;
        }
        $config = $form->getConfig();
        $config->addComponent(Notes::create());
        $component = $config->getComponents()->last();
        foreach ($component->getFormFields($config->getOrder()) as $field) {
            $form->Fields()->push($field);
        }
    }
}
