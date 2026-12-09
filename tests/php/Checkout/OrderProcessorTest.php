<?php

declare(strict_types=1);

namespace SilverShop\Tests\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Checkout\ShopMemberFactory;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Model\Product\OrderItem;
use SilverShop\Page\Product;
use SilverShop\Tests\ShopTestBootstrap;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

/**
 * Test OrderProcessor
 *
 * @package    silvershop
 * @subpackage tests
 */
final class OrderProcessorTest extends SapphireTest
{
    protected static $fixture_file   = __DIR__ . '/../Fixtures/shop.yml';

    protected static $disable_theme  = true;

    protected static $use_draft_site = true;

    protected $usesTransactions = false;

    protected $processor;

    protected static $extra_dataobjects = [
        OrderProcessorTest_CustomOrderItem::class
    ];

    /**
     * @var Product
     */
    protected $mp3player;

    /**
     * @var Product
     */
    protected $socks;

    /**
     * @var Product
     */
    protected $beachball;

    /**
     * @var Product
     */
    protected $hdtv;

    /**
     * @var ShoppingCart
     */
    protected $shoppingcart;

    protected function setUp(): void
    {
        parent::setUp();
        ShoppingCart::singleton()->clear();
        ShopTestBootstrap::setConfiguration();

        $this->mp3player = $this->objFromFixture(Product::class, 'mp3player');
        $this->socks = $this->objFromFixture(Product::class, 'socks');
        $this->beachball = $this->objFromFixture(Product::class, 'beachball');
        $this->hdtv = $this->objFromFixture(Product::class, 'hdtv');

        $this->mp3player->publishSingle();
        $this->socks->publishSingle();
        $this->beachball->publishSingle();
        $this->hdtv->publishSingle();

        $this->shoppingcart = ShoppingCart::singleton();
    }

    public function testCreatePayment(): void
    {
        $order = $this->objFromFixture(Order::class, "unpaid");
        $orderProcessor = OrderProcessor::create($order);
        $payment = $orderProcessor->createPayment('Dummy');
        $this->assertTrue((bool)$payment);
    }

    public function testPlaceOrder(): void
    {
        //place items in cart
        $this->shoppingcart->add($this->mp3player, 2);
        $this->shoppingcart->add($this->socks);

        $order = $this->shoppingcart->current();

        $shopMemberFactory = new ShopMemberFactory();
        $member = $shopMemberFactory->create(
            [
                'FirstName' => 'James',
                'Surname'   => 'Brown',
                'Email'     => 'james@example.com',
                'Password'  => '23u90oijlJKsa',
            ]
        );
        $this->assertTrue((bool)$member);
        $member->write();

        $order->calculate();
        //submit checkout page
        $this->assertTrue(
            $this->placeOrder(
                'James',
                'Brown',
                'james@example.com',
                '23 Small Street',
                'North Beach',
                'Springfield',
                'Waikato',
                '1234567',
                'NZ',
                'jbrown',
                'jbrown',
                $member
            ),
            "Order placed sucessfully"
        );

        $order = Order::get()->byID($order->ID); //update order variable to db-stored version

        $this->assertFalse((bool)$this->shoppingcart->current(), "Shopping cart is empty");
        $this->assertNotNull($order);
        $this->assertEquals(408, $order->GrandTotal(), 'grand total');
        $this->assertEquals(408, $order->TotalOutstanding(), 'total outstanding');
        $this->assertEquals(0, $order->TotalPaid(), 'total outstanding');

        $this->assertEquals($order->Status, 'Unpaid', 'status is "unpaid"');

        $this->assertEquals(false, $order->IsSent());
        $this->assertEquals(false, $order->IsProcessing());
        $this->assertEquals(false, $order->IsPaid());
        $this->assertEquals(false, $order->IsCart());

        $this->assertEquals('James', $order->FirstName, 'order first name');
        $this->assertEquals('Brown', $order->Surname, 'order surname');
        $this->assertEquals('james@example.com', $order->Email, 'order email');

        $address = $order->ShippingAddress();

        $this->assertEquals('23 Small Street', $address->Address, 'order address');
        $this->assertEquals('North Beach', $address->AddressLine2, 'order address2');
        $this->assertEquals('Springfield', $address->City, 'order city');
        $this->assertEquals('1234567', $address->PostalCode, 'order postcode');
        $this->assertEquals('NZ', $address->Country, 'order country');

        $billingaddress = $order->BillingAddress();

        $this->assertEquals('23 Small Street', $billingaddress->Address, 'order address');
        $this->assertEquals('North Beach', $billingaddress->AddressLine2, 'order address2');
        $this->assertEquals('Springfield', $billingaddress->City, 'order city');
        $this->assertEquals('1234567', $billingaddress->PostalCode, 'order postcode');
        $this->assertEquals('NZ', $billingaddress->Country, 'order country');

        $this->assertTrue($order->Member()->exists(), 'member exists now');
        $this->assertEquals('James', $order->Member()->FirstName, 'member first name matches');
        $this->assertEquals('Brown', $order->Member()->Surname, 'surname matches');
        $this->assertEquals('james@example.com', $order->Member()->Email, 'email matches');
    }

    public function testPlaceFailure(): void
    {
        if (!DB::get_conn()->supportsTransactions()) {
            $this->markTestSkipped(
                "The Database doesn't support transactions."
            );
        }

        // Add the erroneous extension
        Order::add_extension(OrderProcessorTest_PlaceFailExtension::class);

        Config::modify()->set(Product::class, 'order_item', OrderProcessorTest_CustomOrderItem::class);

        //log out the admin user
        Security::setCurrentUser();
        $member = $this->objFromFixture(Member::class, 'joebloggs');
        Security::setCurrentUser($member);

        $this->shoppingcart->add($this->mp3player);
        $cart = ShoppingCart::curr();
        $cart->calculate();

        $this->assertListContains(
            [
            ['ClassName' => OrderProcessorTest_CustomOrderItem::class]
            ],
            $cart->Items()
        );

        $versions = OrderItem::get()->filter(['OrderID' => $cart->ID])->column('ProductVersion');

        // The Product_OrderItem should not reference a product version while the order is not placed
        $this->assertEquals([0], $versions);

        $this->assertTrue($cart->has_extension(OrderProcessorTest_PlaceFailExtension::class));

        // Placing the order will fail.
        $this->assertFalse(
            $this->placeOrder(
                'Joseph',
                'Blog',
                'joe@example.com',
                '100 Melrose Place',
                null,
                'Martinsonville',
                'New Mexico',
                null,
                'EG',
                'newpassword',
                'newpassword',
                $member
            ),
            "Member order placed successfully"
        );

        $order = Order::get()->byID($cart->ID); //update order variable to db-stored version

        $this->assertNotNull($this->shoppingcart->current(), "Shopping is still present");
        $this->assertNotNull($order);
        $this->assertNull($order->Placed);
        $this->assertEquals($order->Status, 'Cart', 'Status should still be "Cart"');

        // When order failed, everything that was written during the placement should be rolled back

        $versions = OrderItem::get()->filter(['OrderID' => $cart->ID])->column('ProductVersion');

        // The Product_OrderItem should still not reference a product if the rollback worked
        $this->assertEquals([0], $versions);

        $this->assertEquals(
            0,
            OrderProcessorTest_CustomOrderItem::get()->filter(['OrderID' => $cart->ID])->first()->IsPlaced
        );

        Order::remove_extension(OrderProcessorTest_PlaceFailExtension::class);
        $this->shoppingcart->clear(false);
    }

    public function testMemberOrder(): void
    {
        //log out the admin user
        Security::setCurrentUser();
        $this->shoppingcart->add($this->mp3player);
        $member = $this->objFromFixture(Member::class, 'joebloggs');
        Security::setCurrentUser($member);
        $cart = ShoppingCart::curr();
        $cart->calculate();
        $this->assertTrue(
            $this->placeOrder(
                'Joseph',
                'Blog',
                'joe@example.com',
                '100 Melrose Place',
                null,
                'Martinsonville',
                'New Mexico',
                null,
                'EG',
                'newpassword',
                'newpassword',
                $member
            ),
            "Member order placed successfully"
        );

        $order = Order::get()->byID($cart->ID);
        $this->assertTrue((bool)$order, 'Order exists');
        $this->assertEquals($order->Status, 'Unpaid', 'status is now "unpaid"');
        $this->assertEquals($order->FirstName, 'Joseph', 'order first name');
        $this->assertEquals($order->Surname, 'Blog', 'order surname');
        $this->assertEquals($order->Email, 'joe@example.com', 'order email');

        $address = $order->ShippingAddress();

        $this->assertEquals($address->Address, '100 Melrose Place', 'order address');
        $this->assertNull($address->AddressLine2, 'order address2');
        $this->assertEquals($address->City, 'Martinsonville', 'order city');
        $this->assertNull($address->PostalCode, 'order postcode');
        $this->assertEquals($address->Country, 'EG', 'order country');

        //ASSUMPTION: member details are NOT updated with order
        $this->assertEquals($order->MemberID, $member->ID, 'Order associated with member');
        $this->assertEquals($order->Member()->FirstName, 'Joe', 'member first name has not changed');
        $this->assertTrue(
            $order->Member()->inGroup($this->objFromFixture(Group::class, "customers"), true),
            "Member has been added to ShopMembers group"
        );
    }

    public function testNoMemberOrder(): void
    {
        //log out the admin user
        Security::setCurrentUser();

        $this->shoppingcart->add($this->socks);
        $order = $this->shoppingcart->current();
        $order->calculate();

        $success = $this->placeOrder(
            'Donald',
            'Duck',
            'donald@example.com',
            '4 The Strand',
            null,
            'Melbourne',
            'Victoria',
            null,
            'AU'
        );
        $error = $this->processor->getError();
        $this->assertTrue($success, 'Non-member order placed successfully ...' . $error);

        $order = Order::get()->byID($order->ID); //update $order
        $this->assertTrue((bool)$order, 'Order exists');
        $this->assertEquals($order->Status, 'Unpaid', 'status is now "unpaid"');
        $this->assertEquals($order->MemberID, 0, 'No associated member');
        $this->assertEquals($order->GrandTotal(), 8, 'grand total');
        $this->assertEquals($order->TotalOutstanding(), 8, 'total outstanding');
        $this->assertEquals($order->TotalPaid(), 0, 'total outstanding');
        $this->assertEquals($order->FirstName, 'Donald', 'order first name');
        $this->assertEquals($order->Surname, 'Duck', 'order surname');
        $this->assertEquals($order->Email, 'donald@example.com', 'order email');

        $address = $order->ShippingAddress();

        $this->assertEquals($address->Address, '4 The Strand');
        $this->assertNull($address->AddressLine2, 'order address2');
        $this->assertEquals($address->City, 'Melbourne', 'order city');
        $this->assertNull($address->PostalCode, 'order postcode');
        $this->assertEquals($address->Country, 'AU', 'order country');
    }

    public function testPlaceOrderMarksAsPaidWithNoOutstandingAmount(): void
    {
        Config::modify()->set(ShopConfigExtension::class, 'email_from', 'shopadmin@example.com');

        // Create a new order
        $this->shoppingcart->add($this->socks);
        $order = $this->shoppingcart->current();
        $order->Email = 'receipt@example.com';
        $order->calculate();

        // Create a payment for the order
        $payment = Payment::create()->init('Dummy', 8, 'NZD');
        $payment->Status = 'Captured';
        $payment->OrderID = $order->ID;
        $payment->write();

        // Complete the payment with the order processor
        $orderProcessor = OrderProcessor::create($order);
        $orderProcessor->completePayment();

        // Order paid date and status should be updated
        $this->assertNotNull($order->Paid, 'Sets paid date');
        $this->assertEquals('Paid', $order->Status, 'Sets paid status');

        $subject = _t(
            'SilverShop\ShopEmail.ReceiptSubject',
            'Order #{OrderNo} receipt',
            '',
            ['OrderNo' => $order->Reference]
        );
        // Ensure receipt was sent
        $this->assertEmailSent('receipt@example.com', 'shopadmin@example.com', $subject);
    }

    /**
     * Regression test: placing the order clears the cart, which removed the lines that can't be bought any more from
     * the order just placed (with a stock module: the lines that took the last stock). Placed through the cart's own
     * copy of the order, or through another copy, as a payment does (PaymentExtension).
     */
    #[DataProvider('provideThroughAnotherCopy')]
    public function testPlacedOrderKeepsLinesThatCanNoLongerBeBought(bool $throughAnotherCopy): void
    {
        Order::add_extension(OrderProcessorTest_SoldOutOnPlacement::class);
        Product::add_extension(OrderProcessorTest_SoldOutOnPlacement::class);
        try {
            $this->shoppingcart->add($this->socks);
            $this->shoppingcart->add($this->mp3player);
            $cart = $this->shoppingcart->current();
            $cart->update(['FirstName' => 'Donald', 'Surname' => 'Duck', 'Email' => 'donald@example.com'])->write();
            $order = $throughAnotherCopy ? Order::get()->byID($cart->ID) : $cart;

            $this->assertTrue(OrderProcessor::create($order)->placeOrder(), 'placed');
        } finally {
            Order::remove_extension(OrderProcessorTest_SoldOutOnPlacement::class);
            Product::remove_extension(OrderProcessorTest_SoldOutOnPlacement::class);
            OrderProcessorTest_SoldOutOnPlacement::$soldOut = false;
        }

        $this->assertFalse(Order::get()->byID($cart->ID)->IsCart(), 'placed');
        $this->assertSame(2, OrderItem::get()->filter('OrderID', $cart->ID)->count(), 'no line removed');
    }

    public static function provideThroughAnotherCopy(): array
    {
        return [
            'the cart itself' => [false],
            'another copy' => [true],
        ];
    }

    /**
     * Helper function that populates a form with data and submits it.
     */
    protected function placeOrder(
        $firstname,
        $surname,
        $email,
        $address1,
        $address2 = null,
        $city = null,
        $state = null,
        $postcode = null,
        $country = null,
        $password = null,
        $confirmpassword = null,
        $member = null
    ): bool {
        $data = [
            'FirstName' => $firstname,
            'Surname'   => $surname,
            'Email'     => $email,
            'Address'   => $address1,
            'City'      => $city,
            'State'     => $state,
        ];
        if ($address2) {
            $data['AddressLine2'] = $address2;
        }

        if ($postcode) {
            $data['PostalCode'] = $postcode;
        }

        if ($country) {
            $data['Country'] = $country;
        }

        if ($password) {
            $data['Password[_Password]'] = $password;
        }

        if ($confirmpassword) {
            $data['Password[_ConfirmPassword]'] = $confirmpassword;
        }

        $order = $this->shoppingcart->current();
        $order->update($data);

        $address = Address::create();
        $address->update($data);
        $address->write();

        $order->ShippingAddressID = $address->ID;
        $order->BillingAddressID = $address->ID; //same (for now)
        if ($member) {
            $order->MemberID = $member->ID;
        }

        $order->write();
        $this->processor = OrderProcessor::create($order);
        return $this->processor->placeOrder();
    }
}
