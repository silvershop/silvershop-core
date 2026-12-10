<?php

declare(strict_types=1);

namespace SilverShop\Forms;

use SilverStripe\Forms\Validation\RequiredFieldsValidator;

/**
 * @package shop
 */
class VariationFormValidator extends RequiredFieldsValidator
{
//    public $form;

    public function php($data): bool
    {
        // An empty quantity counts as one (see VariationForm::addtocart()), an invalid one is reported by its field
        $data['Quantity'] = ($data['Quantity'] ?? null) ?: 1;

        // A ValidateVariant request only asks about a variation and doesn't change the cart, so the rest of the
        // form doesn't have to be filled in yet
        $valid = $this->form->getController()->getRequest()->requestVar('ValidateVariant') || parent::php($data);

        if ($valid && !$this->form->getBuyable($_POST)) {
            $this->validationError(
                '',
                _t(
                    'SilverShop\Forms\VariationForm.ProductNotAvailable',
                    'This product is not available with the selected options.'
                )
            );

            $valid = false;
        }

        return $valid;
    }
}
