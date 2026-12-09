<?php

declare(strict_types=1);

namespace SilverShop\Tests\Extension;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\Checkout;
use SilverShop\Extension\MemberExtension;
use SilverShop\Extension\OrderManipulationExtension;
use SilverShop\Extension\SteppedCheckoutExtension;
use SilverShop\Forms\PaymentForm;
use SilverShop\Model\Modifiers\Shipping\Simple;
use SilverShop\Model\Order;
use SilverShop\Page\AccountPage;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverShop\Page\Product;
use SilverShop\Tests\Model\Product\CustomProduct_OrderItem;
use SilverShop\Tests\ShopTestBootstrap;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

final class SteppedCheckoutExtensionTest extends FunctionalTest
{
    protected static $fixture_file = [
        __DIR__ . '/../Fixtures/Pages.yml',
        __DIR__ . '/../Fixtures/shop.yml',
    ];

    // This seems to be required, because we query the OrderItem table and thus this gets included…
    // TODO: Remove once we figure out how to circumvent that…
    protected static $extra_dataobjects = [
        CustomProduct_OrderItem::class,
    ];

    protected static bool $use_draft_site = true;

     //so we don't need to publish
    protected $autoFollowRedirection = false;

    protected CheckoutPageController $checkout;

    protected Product $socks;

    protected Order $cart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInWithPermission('ADMIN');

        Config::modify()->merge(GatewayInfo::class, 'Dummy', [
            'is_offsite' => false
        ]);

        ShopTestBootstrap::setConfiguration();
        ShoppingCart::singleton()->clear();
        //set up steps
        SteppedCheckoutExtension::setupSteps(); //use default steps

        $this->socks = $this->objFromFixture(Product::class, "socks");
        $this->socks->publishSingle();

        /**
         * @var CheckoutPage $dataObject
         */
        $dataObject = $this->objFromFixture(CheckoutPage::class, "checkout");
        $dataObject->publishSingle();
        // Order::Link() of a member's order
        $this->objFromFixture(AccountPage::class, 'accountpage')->publishSingle();

        $this->checkout = CheckoutPageController::create($dataObject);

        $this->cart = $this->objFromFixture(Order::class, "cart");
        ShoppingCart::singleton()->setCurrent($this->cart);
    }

    public function testTemplateFunctionsForFirstStep(): void
    {
        //put us at the first step index == membership
        $this->checkout->handleRequest($this->buildTestRequest(''));

        $this->assertTrue($this->checkout->StepExists('membership'));
        $this->assertFalse($this->checkout->IsPastStep('membership'));
        $this->assertTrue($this->checkout->IsCurrentStep('membership'));
        $this->assertFalse($this->checkout->IsFutureStep('membership'));

        $this->checkout->NextStepLink();

        $this->assertTrue($this->checkout->StepExists('contactdetails'));
        $this->assertFalse($this->checkout->IsPastStep('contactdetails'));
        $this->assertFalse($this->checkout->IsCurrentStep('contactdetails'));
        $this->assertTrue($this->checkout->IsFutureStep('contactdetails'));
    }

    public function testTemplateFunctionsForOtherSteps(): void
    {
        $this->completeCheckoutUpToSummary();

        $this->checkout->handleRequest($this->buildTestRequest('summary')); //change to summary step
        $this->assertTrue($this->checkout->StepExists('summary'));
        $this->assertFalse($this->checkout->IsPastStep('summary'));
        $this->assertTrue($this->checkout->IsCurrentStep('summary'));
        $this->assertFalse($this->checkout->IsFutureStep('summary'));

        $this->assertFalse($this->checkout->StepExists('nosuchstep'));
    }

    public function testMembershipStep(): void
    {
        $this->logOut();
        ShoppingCart::singleton()->clear();
        $data = [
            'FirstName' => 'Michael',
            'Surname' => 'Black',
            'Email' => 'mb@example.com',
            'Password' => [
                '_Password' => 'pass1234',
                '_ConfirmPassword' => 'pass1234',
            ],
            'action_docreateaccount' => 'Create New Account',
        ];
        $this->post('/checkout/CreateAccountForm', $data); //redirect to next step

        $member = MemberExtension::get_by_identifier("mb@example.com");
        $this->assertTrue((bool)$member, "Check new account was created");
        $this->assertEquals('Michael', $member->FirstName);
        $this->assertEquals('Black', $member->Surname);
    }

    public function testContactDetails(): void
    {
        $this->post(
            '/checkout/ContactDetailsForm',
            [
                'SilverShop-Checkout-Component-CustomerDetails_Email' => 'p.richardson@example.com',
                'SilverShop-Checkout-Component-CustomerDetails_FirstName' => 'Pauline',
                'SilverShop-Checkout-Component-CustomerDetails_Surname' => 'Richardson',
            ]
        );
        $order = ShoppingCart::curr();
        $this->assertEquals(
            'Pauline',
            $order->FirstName,
            'Order FirstName should be updated'
        );
        $this->assertEquals(
            'Richardson',
            $order->Surname,
            'Order Surname should be updated'
        );
        $this->assertEquals(
            'p.richardson@example.com',
            $order->Email,
            'Order Email should be updated'
        );
    }

    public function testShippingAddress(): void
    {
        $this->post(
            '/checkout/ShippingAddressForm',
            [
                'SilverShop-Checkout-Component-ShippingAddress_Company' => 'Acme Inc',
                'SilverShop-Checkout-Component-ShippingAddress_Address' => '2b Baba place',
                'SilverShop-Checkout-Component-ShippingAddress_AddressLine2' => 'Level 2',
                'SilverShop-Checkout-Component-ShippingAddress_City' => 'Newton',
                'SilverShop-Checkout-Component-ShippingAddress_State' => 'Wellington',
                'SilverShop-Checkout-Component-ShippingAddress_Country' => 'NZ',
                'SilverShop-Checkout-Component-ShippingAddress_Phone' => '12345678'
            ]
        );
        $order = ShoppingCart::curr();
        $address = $order->getShippingAddress();
        $this->assertEquals(
            'Acme Inc',
            $address->Company,
            'Shipping Company should be updated'
        );
        $this->assertEquals(
            '2b Baba place',
            $address->Address,
            'Shipping address should be updated'
        );
        $this->assertEquals(
            'Level 2',
            $address->AddressLine2,
            'Shipping address line 2 should be updated'
        );
        $this->assertEquals(
            'Newton',
            $address->City,
            'Shipping city should be updated'
        );
        $this->assertEquals(
            'Wellington',
            $address->State,
            'Shipping state should be updated'
        );
        $this->assertEquals(
            'NZ',
            $address->Country,
            'Shipping country should be updated'
        );
        $this->assertEquals(
            '12345678',
            $address->Phone,
            'Shipping phone number should be updated'
        );
    }

    public function testBillingAddress(): void
    {
        $this->post(
            '/checkout/BillingAddressForm',
            [
                'SilverShop-Checkout-Component-BillingAddress_Address' => '3 Art Cresent',
                'SilverShop-Checkout-Component-BillingAddress_AddressLine2' => '',
                'SilverShop-Checkout-Component-BillingAddress_City' => 'Walkworth',
                'SilverShop-Checkout-Component-BillingAddress_State' => 'New Caliphoneya',
                'SilverShop-Checkout-Component-BillingAddress_Country' => 'ZA',
                'SilverShop-Checkout-Component-BillingAddress_Phone' => '12345678'
            ]
        );
        $order = ShoppingCart::curr();
        $address = $order->BillingAddress();
        $this->assertEquals(
            '3 Art Cresent',
            $address->Address,
            'Billing address should be updated'
        );
        $this->assertEquals(
            'Walkworth',
            $address->City,
            'Billing city should be updated'
        );
        $this->assertEquals(
            'New Caliphoneya',
            $address->State,
            'Billing state should be updated'
        );
        $this->assertEquals(
            'ZA',
            $address->Country,
            'Billing country should be updated'
        );
        $this->assertEquals(
            '12345678',
            $address->Phone,
            'Billing phone should be updated'
        );
    }

    public function testPaymentMethod(): void
    {
        $data = [
            'PaymentMethod' => 'Dummy',
            'action_setpaymentmethod' => 1,
        ];
        $this->post('/checkout/PaymentMethodForm', $data);
        $this->assertEquals('Dummy', Checkout::get($this->cart)->getSelectedPaymentMethod());
    }

    public function testSummaryRedirectsToFirstIncompleteStep(): void
    {
        $response = $this->checkout->handleRequest($this->buildTestRequest('summary'));

        $this->assertInstanceOf(HTTPResponse::class, $response);
        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('/checkout/contactdetails', $response->getHeader('location'));
    }

    public function testSummarySubmissionRedirectsToFirstIncompleteStep(): void
    {
        $httpResponse = $this->post(
            '/checkout/ConfirmationForm',
            [
                'Notes' => 'Leave it around the back',
                'ReadTermsAndConditions' => 1,
            ]
        );

        $this->assertEquals(302, $httpResponse->getStatusCode());
        $this->assertStringContainsString('/checkout/contactdetails', $httpResponse->getHeader('location'));
        $this->assertEmpty(Order::get()->byID($this->cart->ID)->Notes);
        $this->assertEquals('Cart', $this->cart->Status, "Order is still in cart");
    }

    public function testSummary(): void
    {
        $this->completeCheckoutUpToSummary();
        $this->checkout->handleRequest($this->buildTestRequest('summary'));
        /**
         * @var PaymentForm $paymentForm
         */
        $paymentForm = $this->checkout->ConfirmationForm();
        $data = [
            'Notes' => 'Leave it around the back',
            'ReadTermsAndConditions' => 1,
        ];
        $member = $this->objFromFixture(Member::class, "joebloggs");
        Security::setCurrentUser($member);
        $paymentForm->loadDataFrom($data);
        $this->assertTrue($paymentForm->validate()->isValid(), "Checkout data is valid");
        $httpResponse = $this->post('/checkout/ConfirmationForm', $data);
        $this->assertEquals('Cart', $this->cart->Status, "Order is still in cart");

        $order = Order::get()->byID($this->cart->ID);

        $this->assertEquals("Leave it around the back", $order->Notes);

        //redirect to make payment
        $this->assertEquals(302, $httpResponse->getStatusCode());
        $this->assertStringContainsString(
            '/checkout/payment',
            $httpResponse->getHeader('location')
        );
    }

    /**
     * Regression test: the Pages.yml fixture sets a terms page, so the summary step must refuse an order without the
     * terms accepted (Terms::getRequiredFields(); its validateData() accepts anything).
     */
    public function testSummaryRequiresTheTermsToBeAccepted(): void
    {
        $this->completeCheckoutUpToSummary();
        $this->checkout->handleRequest($this->buildTestRequest('summary'));

        $paymentForm = $this->checkout->ConfirmationForm();
        $paymentForm->loadDataFrom(['Notes' => 'Leave it around the back']);

        $this->assertFalse($paymentForm->validate()->isValid(), 'An order must not be placed without accepting the terms');
    }

    public function testShippingAddressStepSavesComponentsAddedByOtherModules(): void
    {
        CheckoutPageController::add_extension(SteppedCheckoutExtensionTest_AddressNotes::class);
        try {
            $this->post(
                '/checkout/ShippingAddressForm',
                [
                    'SilverShop-Checkout-Component-ShippingAddress_Address' => '2b Baba place',
                    'SilverShop-Checkout-Component-ShippingAddress_City' => 'Newton',
                    'SilverShop-Checkout-Component-ShippingAddress_State' => 'Wellington',
                    'SilverShop-Checkout-Component-ShippingAddress_Country' => 'NZ',
                    'SilverShop-Checkout-Component-Notes_Notes' => 'Ring twice',
                ]
            );
        } finally {
            CheckoutPageController::remove_extension(SteppedCheckoutExtensionTest_AddressNotes::class);
        }

        $order = Order::get()->byID($this->cart->ID);
        $this->assertSame('2b Baba place', $order->ShippingAddress()->Address);
        $this->assertSame('Ring twice', $order->Notes, 'the added component is saved with the address');
    }

    public function testFirstIncompleteStepForACartWithoutAddressIds(): void
    {
        $order = Order::create(['FirstName' => 'Pauline', 'Surname' => 'Richardson', 'Email' => 'p@example.com']);
        $order->write();
        ShoppingCart::singleton()->setCurrent($order);

        $this->assertSame('shippingaddress', $this->checkout->getFirstIncompleteCheckoutStep());
    }

    public function testSummaryAfterAnItemIsNoLongerForSaleTakesNoPayment(): void
    {
        $this->completeCheckoutUpToSummary();
        $this->makeSocksUnavailable();

        $httpResponse = $this->post(
            '/checkout/ConfirmationForm',
            ['Notes' => 'Leave it around the back', 'ReadTermsAndConditions' => 1]
        );

        $this->assertEquals(302, $httpResponse->getStatusCode());
        $this->assertStringContainsString('/checkout/summary', $httpResponse->getHeader('location'));
        $order = Order::get()->byID($this->cart->ID);
        $this->assertSame('Cart', $order->Status, 'not placed');
        $this->assertSame('Leave it around the back', $order->Notes, 'the customer\'s input is kept');
        $this->assertSame(0, $order->Payments()->count(), 'nothing charged');
        $this->assertStringContainsString('no longer available', $this->formMessage('ConfirmationForm'));
    }

    public function testSummaryWithAManualGatewayTakesNoPaymentWhenAnItemIsNoLongerForSale(): void
    {
        $mp3player = $this->objFromFixture(Product::class, 'mp3player');
        $mp3player->publishSingle();
        ShoppingCart::singleton()->add($mp3player);
        $this->completeCheckoutUpToSummary('Manual');
        $this->makeSocksUnavailable();

        $httpResponse = $this->post(
            '/checkout/ConfirmationForm',
            ['Notes' => 'Leave it around the back', 'ReadTermsAndConditions' => 1]
        );

        $this->assertEquals(302, $httpResponse->getStatusCode());
        $this->assertStringContainsString('/checkout/summary', $httpResponse->getHeader('location'));
        $order = Order::get()->byID($this->cart->ID);
        $this->assertSame('Cart', $order->Status, 'not placed');
        $this->assertSame(1, $order->Items()->count(), 'only the socks were removed');
        $this->assertSame(0, $order->Payments()->count(), 'nothing charged');
        $this->assertStringContainsString('no longer available', $this->formMessage('ConfirmationForm'));
    }

    public function testSummaryForACartWithoutItemsTakesNoPayment(): void
    {
        // Shipping, so the empty cart still has an amount to pay.
        Config::modify()->set(Order::class, 'modifiers', [Simple::class]);
        $this->completeCheckoutUpToSummary('Manual');
        // The last line went in an earlier request: none is removed in this one.
        foreach ($this->cart->Items() as $item) {
            $item->delete();
        }

        $httpResponse = $this->post(
            '/checkout/ConfirmationForm',
            ['Notes' => 'Leave it around the back', 'ReadTermsAndConditions' => 1]
        );

        $this->assertEquals(302, $httpResponse->getStatusCode());
        $this->assertStringContainsString('/checkout/summary', $httpResponse->getHeader('location'));
        $order = Order::get()->byID($this->cart->ID);
        $this->assertSame('Cart', $order->Status, 'not placed');
        $this->assertSame(0, $order->Payments()->count(), 'nothing charged');
        $this->assertStringContainsString('no items', $this->formMessage('ConfirmationForm'));
    }

    public function testOnsitePaymentTakesNoPaymentWhenAnItemIsNoLongerForSale(): void
    {
        $mp3player = $this->objFromFixture(Product::class, 'mp3player');
        $mp3player->publishSingle();
        ShoppingCart::singleton()->add($mp3player);
        $this->completeCheckoutUpToSummary();
        $this->makeSocksUnavailable();

        $httpResponse = $this->post(
            '/checkout/PaymentForm',
            [
                'name' => 'Tester Mc. Testerson',
                'number' => '4242424242424242',
                'expiryMonth' => '10',
                'expiryYear' => (string) ((int) date('Y') + 1),
                'cvv' => '123',
                'action_submitpayment' => 1,
            ]
        );

        $this->assertEquals(302, $httpResponse->getStatusCode());
        $this->assertStringEndsWith('/checkout', rtrim((string) $httpResponse->getHeader('location'), '/'));
        $order = Order::get()->byID($this->cart->ID);
        $this->assertSame('Cart', $order->Status, 'not placed');
        $this->assertSame(1, $order->Items()->count(), 'only the socks were removed');
        $this->assertSame(0, $order->Payments()->count(), 'nothing charged');
        $this->assertStringContainsString('no longer available', $this->formMessage('PaymentForm'));
    }

    public function testSummarySentAgainAfterTheOrderWasPlacedShowsThatOrder(): void
    {
        $placed = $this->objFromFixture(Order::class, 'unpaid');
        OrderManipulationExtension::add_session_order($placed);
        ShoppingCart::singleton()->clear(false);
        $data = ['Notes' => 'Leave it around the back', 'ReadTermsAndConditions' => 1];

        // Order::Link(): on the account page for a member...
        $httpResponse = $this->post('/checkout/ConfirmationForm', $data);

        $this->assertEquals(302, $httpResponse->getStatusCode(), 'no error');
        $this->assertStringContainsString('/account/order/' . $placed->ID, $httpResponse->getHeader('location'));

        // ...and on the checkout page for a guest.
        $this->logOut();
        OrderManipulationExtension::add_session_order($placed);
        $httpResponse = $this->post('/checkout/ConfirmationForm', $data);

        $this->assertEquals(302, $httpResponse->getStatusCode(), 'no error');
        $this->assertStringContainsString('/checkout/order/' . $placed->ID, $httpResponse->getHeader('location'));
    }

    public function testSummarySentWithoutCartOrPlacedOrderGoesToTheCheckout(): void
    {
        ShoppingCart::singleton()->clear(false);

        $httpResponse = $this->post('/checkout/ConfirmationForm', ['ReadTermsAndConditions' => 1]);

        $this->assertEquals(302, $httpResponse->getStatusCode(), 'no error');
        $this->assertStringEndsWith('/checkout', rtrim((string) $httpResponse->getHeader('location'), '/'));
    }

    protected function buildTestRequest($url, $method = 'GET'): HTTPRequest
    {
        $httpRequest = new HTTPRequest($method, $url);
        $httpRequest->setSession($this->mainSession->session());
        return $httpRequest;
    }

    /**
     * The message the given PaymentForm stored in the session for its next display.
     */
    protected function formMessage(string $formName): string
    {
        $result = unserialize((string) $this->session()->get('FormInfo.PaymentForm_' . $formName . '.result'));
        if (!$result instanceof ValidationResult) {
            return '';
        }

        return implode(' ', array_column($result->getMessages(), 'message'));
    }

    protected function makeSocksUnavailable(): void
    {
        $this->socks->AllowPurchase = false;
        $this->socks->write();
        $this->socks->publishSingle();
    }

    protected function completeCheckoutUpToSummary(string $paymentMethod = 'Dummy'): void
    {
        $this->post(
            '/checkout/ContactDetailsForm',
            [
                'SilverShop-Checkout-Component-CustomerDetails_Email' => 'p.richardson@example.com',
                'SilverShop-Checkout-Component-CustomerDetails_FirstName' => 'Pauline',
                'SilverShop-Checkout-Component-CustomerDetails_Surname' => 'Richardson',
            ]
        );

        $this->post(
            '/checkout/ShippingAddressForm',
            [
                'SilverShop-Checkout-Component-ShippingAddress_Company' => 'Acme Inc',
                'SilverShop-Checkout-Component-ShippingAddress_Address' => '2b Baba place',
                'SilverShop-Checkout-Component-ShippingAddress_AddressLine2' => 'Level 2',
                'SilverShop-Checkout-Component-ShippingAddress_City' => 'Newton',
                'SilverShop-Checkout-Component-ShippingAddress_State' => 'Wellington',
                'SilverShop-Checkout-Component-ShippingAddress_Country' => 'NZ',
                'SilverShop-Checkout-Component-ShippingAddress_Phone' => '12345678'
            ]
        );

        $this->post(
            '/checkout/PaymentMethodForm',
            [
                'PaymentMethod' => $paymentMethod,
                'action_setpaymentmethod' => 1,
            ]
        );
    }
}
