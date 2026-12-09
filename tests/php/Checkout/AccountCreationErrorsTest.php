<?php

declare(strict_types=1);

namespace SilverShop\Tests\Checkout;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\CheckoutConfig;
use SilverShop\Checkout\Component\Membership;
use SilverShop\Checkout\ShopMemberFactory;
use SilverShop\Checkout\SinglePageCheckoutComponentConfig;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\Product;
use SilverShop\Tests\ShopTestBootstrap;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\Member;

/**
 * Creating an account during checkout: a missing email is caught before the checkout saves anything and reported on
 * the email field, and the errors ShopMemberFactory still raises are reported on their fields.
 */
class AccountCreationErrorsTest extends FunctionalTest
{
    protected static $fixture_file = [
        __DIR__ . '/../Fixtures/Pages.yml',
        __DIR__ . '/../Fixtures/shop.yml',
    ];

    protected static $required_extensions = [
        Member::class => [AccountCreationErrorsTest_MemberExtension::class],
    ];

    protected static bool $use_draft_site = true;

    protected $autoFollowRedirection = false;

    private const PASSWORD = 'Correct-Horse-42';

    private const NS = 'SilverShop-Checkout-Component-';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        ShopTestBootstrap::setConfiguration();
        Config::modify()
            ->set(CheckoutConfig::class, 'member_creation_enabled', true)
            ->set(CheckoutConfig::class, 'membership_required', false);
        $this->logOut();
        $this->order = Order::create();
        $this->order->write();
    }

    public function testAPasswordWithoutAnEmailIsReportedOnTheEmailFieldBeforeSaving(): void
    {
        $this->assertSame(
            [['Email', ValidationResult::TYPE_ERROR]],
            $this->errors(fn () => Membership::create()->validateData(
                $this->order,
                ['Email' => '', 'Password' => self::PASSWORD]
            ))
        );
    }

    public function testRequiredMembershipWithoutAnyEmailIsReportedOnTheEmailField(): void
    {
        Config::modify()->set(CheckoutConfig::class, 'membership_required', true);

        $errors = $this->errors(fn () => Membership::create()->validateData($this->order, []));

        $this->assertContains(['Email', ValidationResult::TYPE_ERROR], $errors);
        $this->assertContains(['Password', ValidationResult::TYPE_ERROR], $errors);
    }

    public function testWithoutASubmittedEmailTheOrdersEmailIsUsed(): void
    {
        $this->order->Email = 'buyer@example.test';
        $this->order->write();
        $data = ['Password' => self::PASSWORD];

        $this->assertTrue(Membership::create()->validateData($this->order, $data));
        Membership::create()->setData($this->order, $data);

        $this->assertNotNull(Member::get()->find('Email', 'buyer@example.test'), 'account made with the order email');
    }

    public function testAnExistingAccountEnteredWithSpacesIsFound(): void
    {
        Member::create(['Email' => 'taken@example.test'])->write();

        $this->assertSame(
            [['Email', ValidationResult::TYPE_ERROR]],
            $this->errors(fn () => Membership::create()->validateData(
                $this->order,
                ['Email' => '  taken@example.test ', 'Password' => self::PASSWORD]
            ))
        );
    }

    public function testNoAccountIsNeededWithoutAPassword(): void
    {
        $this->assertTrue(Membership::create()->validateData($this->order, ['Email' => '', 'Password' => '']));
    }

    /**
     * On a new order the one-page checkout shows the customer's email and the account email. An account email left
     * empty must not hide the customer's email.
     */
    public function testTheOnePageCheckoutUsesTheCustomerEmailWhenTheAccountEmailIsLeftEmpty(): void
    {
        $config = SinglePageCheckoutComponentConfig::create($this->order);
        $data = $this->onePageData('jane@example.test');

        $this->assertTrue($config->validateData($data));
        $config->setData($data);

        $this->assertNotNull(Member::get()->find('Email', 'jane@example.test'), 'account made with the customer email');
    }

    /**
     * An existing account is refused before the one-page checkout saves the customer details or the addresses.
     */
    public function testAnExistingAccountStopsTheOnePageCheckoutBeforeAnythingIsSaved(): void
    {
        $this->objFromFixture(CheckoutPage::class, 'checkout')->publishSingle();
        $socks = $this->objFromFixture(Product::class, 'socks');
        $socks->publishSingle();
        ShoppingCart::singleton()->clear();
        ShoppingCart::singleton()->add($socks);
        $cart = ShoppingCart::curr();
        Member::create(['Email' => 'taken@example.test'])->write();

        $data = $this->onePageData('taken@example.test');
        $data[self::NS . 'Membership_Password'] = ['_Password' => self::PASSWORD, '_ConfirmPassword' => self::PASSWORD];
        $data['action_checkoutSubmit'] = 1;
        $this->post('/checkout/OrderForm', $data);

        $this->assertCount(1, Member::get()->filter('Email', 'taken@example.test'), 'no account created');
        $order = Order::get()->byID($cart->ID);
        $this->assertEmpty($order->FirstName, 'customer details not saved');
        $this->assertEmpty($order->Email, 'customer details not saved');
        $this->assertSame(0, (int) $order->ShippingAddressID, 'shipping address not saved');
        $this->assertSame(0, (int) $order->BillingAddressID, 'billing address not saved');

        $result = unserialize($this->session()->get('FormInfo.PaymentForm_OrderForm.result'));
        $messages = array_column($result->getMessages(), 'message', 'fieldName');
        $this->assertStringContainsString('taken@example.test', $messages[self::NS . 'Membership_Email'] ?? '');
    }

    public function testTheFactoryReportsAMissingEmailOnTheEmailField(): void
    {
        $this->assertSame(
            [['Email', ValidationResult::TYPE_ERROR]],
            $this->errors(fn () => (new ShopMemberFactory())->create(['Password' => self::PASSWORD]))
        );
    }

    public function testTheFactoryReportsAMissingPasswordOnThePasswordField(): void
    {
        $this->assertSame(
            [['Password', ValidationResult::TYPE_ERROR]],
            $this->errors(fn () => (new ShopMemberFactory())->create(['Email' => 'new@example.test']))
        );
    }

    public function testTheFactoryReportsAnExistingAccountOnTheEmailField(): void
    {
        Member::create(['Email' => 'taken@example.test'])->write();

        $this->assertSame(
            [['Email', ValidationResult::TYPE_ERROR]],
            $this->errors(fn () => (new ShopMemberFactory())->create(
                ['Email' => 'taken@example.test', 'Password' => self::PASSWORD]
            ))
        );
    }

    public function testTheFactoryKeepsTheFieldTypeCodeAndCastOfMemberValidationMessages(): void
    {
        try {
            (new ShopMemberFactory())->create(
                ['Email' => AccountCreationErrorsTest_MemberExtension::REFUSED_EMAIL, 'Password' => self::PASSWORD]
            );
            $this->fail('Expected a validation error');
        } catch (ValidationException $exception) {
            $messages = $exception->getResult()->getMessages();
        }

        $this->assertSame(
            [
                'PASSWORD_BREACHED' => ['Password', ValidationResult::TYPE_ERROR, ValidationResult::CAST_TEXT],
                'ACCOUNT_REVIEW' => ['', ValidationResult::TYPE_WARNING, ValidationResult::CAST_HTML],
            ],
            array_map(
                static fn (array $message): array => [
                    $message['fieldName'],
                    $message['messageType'],
                    $message['messageCast'],
                ],
                $messages
            )
        );
    }

    /**
     * The one-page checkout namespaces its fields, so an error the factory raises while saving must be too.
     */
    public function testAFactoryErrorInTheOnePageCheckoutIsReportedOnTheNamespacedField(): void
    {
        $config = SinglePageCheckoutComponentConfig::create($this->order);
        $data = $this->onePageData(AccountCreationErrorsTest_MemberExtension::REFUSED_EMAIL);
        $this->assertTrue($config->validateData($data));

        $this->assertContains(
            [self::NS . 'Membership_Password', ValidationResult::TYPE_ERROR],
            $this->errors(fn () => $config->setData($data))
        );
    }

    public function testRefusedAccountCreationStaysAFormMessage(): void
    {
        Config::modify()->set(CheckoutConfig::class, 'member_creation_enabled', false);

        $this->assertSame(
            [['', ValidationResult::TYPE_ERROR]],
            $this->errors(fn () => (new ShopMemberFactory())->create(
                ['Email' => 'new@example.test', 'Password' => self::PASSWORD]
            ))
        );
    }

    /**
     * One-page checkout data for a new order: the customer's email filled in, the account email left empty.
     *
     * @return array<string, mixed>
     */
    private function onePageData(string $email): array
    {
        $data = [
            'CustomerDetails_FirstName' => 'Jane',
            'CustomerDetails_Surname' => 'Smith',
            'CustomerDetails_Email' => $email,
            'Membership_Email' => '',
            'Membership_Password' => self::PASSWORD,
            'Payment_PaymentMethod' => 'Dummy',
            'Terms_ReadTermsAndConditions' => '1',
        ];
        foreach (['ShippingAddress', 'BillingAddress'] as $address) {
            $data += [
                $address . '_Country' => 'NZ',
                $address . '_Address' => '1234 Green Lane',
                $address . '_City' => 'Wellington',
                $address . '_State' => 'Wellington',
            ];
        }

        return array_combine(
            array_map(static fn (string $key): string => self::NS . $key, array_keys($data)),
            $data
        );
    }

    /**
     * @return array<int, array{0: string, 1: string}> [fieldName, messageType] per error
     */
    private function errors(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $exception) {
            return array_values(array_map(
                static fn (array $message): array => [(string) $message['fieldName'], (string) $message['messageType']],
                $exception->getResult()->getMessages()
            ));
        }
        $this->fail('Expected a validation error');
    }
}
