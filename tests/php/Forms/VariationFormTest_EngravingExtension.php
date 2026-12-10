<?php

declare(strict_types=1);

namespace SilverShop\Tests\Forms;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\TextField;

/**
 * Adds a required field to the add to cart forms, the way a module does.
 */
class VariationFormTest_EngravingExtension extends Extension implements TestOnly
{
    protected function updateAddProductForm(): void
    {
        $form = $this->getOwner();
        $form->Fields()->push(TextField::create('Engraving', 'Engraving'));
        $form->getValidator()->addRequiredField('Engraving');
    }
}
