<?php

declare(strict_types=1);

namespace SilverShop\Tests\Checkout;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Like a stock module: placing the order takes the last stock, so its products can't be bought any more.
 * Added to Order (onPlaceOrder) and Product (canPurchase).
 *
 * @extends Extension<static>
 */
class OrderProcessorTest_SoldOutOnPlacement extends Extension implements TestOnly
{
    public static bool $soldOut = false;

    public function onPlaceOrder(): void
    {
        self::$soldOut = true;
    }

    public function canPurchase($member = null, $quantity = 1): bool
    {
        return !self::$soldOut;
    }
}
