<?php

declare(strict_types=1);

namespace SilverShop\Tests\Checkout;

use ReflectionMethod;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\OrderProcessor;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverShop\Page\Product;
use SilverShop\Tests\ShopTestBootstrap;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Omnipay\Model\Message\PaymentMessage;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Offsite-payment fixes: the failed-payment message, the order reference seen by onPlaceOrder, reference
 * uniqueness for the same order, and the payment description sent to the gateway.
 */
final class PaymentFixesTest extends SapphireTest
{
    private const GENERAL_MESSAGE
        = 'Your payment was not completed. Please try again or choose another payment method.';

    protected static $fixture_file = [
        __DIR__ . '/../Fixtures/Pages.yml',
        __DIR__ . '/../Fixtures/shop.yml',
    ];

    protected static $disable_theme = true;

    protected static $use_draft_site = true;

    protected $usesTransactions = false;

    protected static $required_extensions = [
        Order::class => [OrderProcessorTest_ReferenceRecorder::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        ShoppingCart::singleton()->clear();
        ShopTestBootstrap::setConfiguration();
        OrderProcessorTest_ReferenceRecorder::$seen = null;
    }

    private function cartWithItem(): Order
    {
        $socks = $this->objFromFixture(Product::class, 'socks');
        $socks->publishSingle();
        ShoppingCart::singleton()->add($socks);

        return ShoppingCart::singleton()->current();
    }

    private function cartPayment(): Payment
    {
        $payment = Payment::create()->init('Dummy', 8, 'NZD');
        $payment->OrderID = $this->cartWithItem()->ID;
        $payment->write();

        return $payment;
    }

    private function checkoutController(): CheckoutPageController
    {
        return CheckoutPageController::create($this->objFromFixture(CheckoutPage::class, 'checkout'));
    }

    private function addMessage(Payment $payment, string $type, ?string $text): void
    {
        $message = PaymentMessage::create();
        $message->Type = $type;
        $message->Message = $text;
        $message->PaymentID = $payment->ID;
        $message->write();
    }

    public function testFailedPaymentShowsAGeneralMessageByDefault(): void
    {
        $payment = $this->cartPayment();
        $controller = $this->checkoutController();
        $this->assertFalse($controller->PaymentErrorMessage(), 'no messages, no error');

        $this->addMessage($payment, 'PurchaseRequest', 'Redirecting to the gateway');
        $this->assertFalse($controller->PaymentErrorMessage(), 'a request message is not an error');

        // e.g. Mollie's error text is the payment as JSON
        $this->addMessage($payment, 'CompletePurchaseError', '{"resource":"payment","status":"canceled"}');
        $this->assertSame(self::GENERAL_MESSAGE, $controller->PaymentErrorMessage());
    }

    public function testFailedPaymentShowsTheGatewayTextWhenEnabled(): void
    {
        Config::modify()->set(CheckoutPageController::class, 'show_gateway_error_messages', true);
        $payment = $this->cartPayment();
        $controller = $this->checkoutController();

        $this->addMessage($payment, 'PurchaseError', 'The card was declined');
        $this->assertSame('The card was declined', $controller->PaymentErrorMessage());

        $this->addMessage($payment, 'NotificationError', 'The payment expired');
        $this->assertSame('The payment expired', $controller->PaymentErrorMessage(), 'the latest error wins');
    }

    public function testErrorWithoutTextShowsTheGeneralMessage(): void
    {
        Config::modify()->set(CheckoutPageController::class, 'show_gateway_error_messages', true);
        // same Created for every message: the ID decides which is the latest
        DBDatetime::set_mock_now('2026-11-23 12:00:00');
        $payment = $this->cartPayment();
        $controller = $this->checkoutController();

        $this->addMessage($payment, 'PurchaseError', 'An older error');
        $this->addMessage($payment, 'CompletePurchaseError', '');
        $this->assertNull($payment->Messages()->sort('ID', 'DESC')->first()->Message, 'empty text is stored as NULL');
        $this->assertSame(self::GENERAL_MESSAGE, $controller->PaymentErrorMessage());

        $this->addMessage($payment, 'CompletePurchaseError', null);
        $this->assertSame(self::GENERAL_MESSAGE, $controller->PaymentErrorMessage());
    }

    public function testOnPlaceOrderSeesTheFinalReference(): void
    {
        $order = $this->cartWithItem();
        $address = Address::create([
            'Address' => '1 Main Street',
            'City' => 'Amsterdam',
            'State' => 'Noord-Holland',
            'Country' => 'NL',
        ]);
        $address->write();
        $order->update([
            'FirstName' => 'Jane',
            'Surname' => 'Doe',
            'Email' => 'jane@example.com',
            'ShippingAddressID' => $address->ID,
            'BillingAddressID' => $address->ID,
        ]);
        $order->write();

        $this->assertTrue(OrderProcessor::create($order)->placeOrder());

        $this->assertNotSame('', (string) OrderProcessorTest_ReferenceRecorder::$seen, 'reference set before the hook');
        $this->assertSame($order->Reference, OrderProcessorTest_ReferenceRecorder::$seen);
        $this->assertSame(
            str_pad((string) $order->ID, Order::config()->get('reference_id_padding'), '0', STR_PAD_LEFT),
            $order->Reference
        );
    }

    public function testRegeneratingTheReferenceOfTheSameOrderKeepsIt(): void
    {
        $order = $this->objFromFixture(Order::class, 'unpaid');
        $order->Reference = null;
        $order->generateReference();
        $order->write();
        $reference = $order->Reference;

        // a second, stale instance of the same order regenerates its reference
        $stale = Order::get()->byID($order->ID);
        $stale->generateReference();
        $this->assertSame($reference, $stale->Reference, 'own row does not count as a duplicate');

        // another order that would produce the same reference still gets a suffix
        $other = $this->objFromFixture(Order::class, 'paid');
        $other->Reference = $reference;
        $other->write();
        $stale->generateReference();
        $this->assertSame($reference . '1', $stale->Reference);
    }

    public function testGatewayDataHasADescriptionThatCustomDataCanOverride(): void
    {
        $order = $this->objFromFixture(Order::class, 'unpaid');
        $order->Reference = '00042';
        $processor = OrderProcessor::create($order);
        $getGatewayData = new ReflectionMethod(OrderProcessor::class, 'getGatewayData');

        $this->assertSame('Order 00042', $getGatewayData->invoke($processor, [])['description']);
        $this->assertSame(
            'Shop order 00042',
            $getGatewayData->invoke($processor, ['description' => 'Shop order 00042'])['description']
        );
    }

    public function testDescriptionOfACartWithoutReferenceUsesThePaddedId(): void
    {
        $cart = $this->objFromFixture(Order::class, 'payablecart');
        $this->assertEmpty($cart->getField('Reference'));
        $getGatewayData = new ReflectionMethod(OrderProcessor::class, 'getGatewayData');

        $data = $getGatewayData->invoke(OrderProcessor::create($cart), []);

        $padded = str_pad((string) $cart->ID, Order::config()->get('reference_id_padding'), '0', STR_PAD_LEFT);
        $this->assertSame('Order ' . $padded, $data['description']);
        $this->assertEmpty($cart->getField('Reference'), 'no reference generated');
        $this->assertEmpty(Order::get()->byID($cart->ID)->getField('Reference'), 'no reference saved');
    }
}
