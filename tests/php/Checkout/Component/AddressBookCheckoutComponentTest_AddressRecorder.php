<?php

declare(strict_types=1);

namespace SilverShop\Tests\Checkout\Component;

use SilverShop\Model\Address;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Records the address that onSetBillingAddress handlers get.
 *
 * @extends Extension<\SilverShop\Model\Order>
 */
class AddressBookCheckoutComponentTest_AddressRecorder extends Extension implements TestOnly
{
    public static ?Address $seen = null;

    public function onSetBillingAddress(?Address $address): void
    {
        self::$seen = $address;
    }
}
