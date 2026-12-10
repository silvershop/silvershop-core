<?php

declare(strict_types=1);

namespace SilverShop\Tests\Forms;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Forms\AddProductForm;
use SilverShop\Forms\VariationForm;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Page\ProductController;
use SilverShop\Tests\ShopTestBootstrap;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\SecurityToken;

/**
 * The add to cart form of a product with variations, submitted the way a browser does.
 */
final class VariationFormTest extends FunctionalTest
{
    protected static $fixture_file = '../Fixtures/variations.yml';

    protected $autoFollowRedirection = false;

    private Product $ball;

    protected function setUp(): void
    {
        parent::setUp();
        ShopTestBootstrap::useShopTestTheme();
        ShopTestBootstrap::setConfiguration();
        ShoppingCart::singleton()->clear();
        SecurityToken::disable();

        $this->logInWithPermission('ADMIN');
        $this->ball = $this->objFromFixture(Product::class, 'ball');
        $this->ball->publishSingle();
        $this->logOut();
    }

    protected function tearDown(): void
    {
        SecurityToken::enable();
        parent::tearDown();
    }

    public function testCompleteChoiceIsAdded(): void
    {
        $this->submit('size_small', 'color_red');

        $this->assertSame([$this->idFromFixture(Variation::class, 'redSmall')], $this->variationsInCart());
    }

    public function testEmptyChoiceIsRefused(): void
    {
        $this->submit(null, null);

        $this->assertSame([], $this->variationsInCart(), 'the first variation is not added instead');
    }

    public function testPartOfTheChoiceIsRefused(): void
    {
        $this->submit(null, 'color_red');
        $this->assertSame([], $this->variationsInCart(), 'a color without a size does not say which ball');

        $this->submit('size_small', null);
        $this->assertSame([], $this->variationsInCart(), 'a size without a color does not say which ball');
    }

    public function testMissingChoiceIsReportedOnItsOwnField(): void
    {
        $this->submit('size_small', null);

        $form = VariationForm::create(ProductController::create($this->ball), 'Form');
        $form->restoreFormState();

        $this->assertStringContainsString('Color', (string) $this->attributeField($form, 'color')->getMessage());
        $this->assertEmpty($this->attributeField($form, 'size')->getMessage());
        $this->assertEquals(
            $this->idFromFixture(AttributeValue::class, 'size_small'),
            $this->attributeField($form, 'size')->getValue(),
            'the choice that was made is kept'
        );
    }

    public function testUnavailableCombinationIsRefused(): void
    {
        // Both values are for sale, but not together
        $blueLarge = Variation::create(['ProductID' => $this->ball->ID, 'Price' => 22]);
        $blueLarge->write();
        $blueLarge->AttributeValues()->setByIDList([
            $this->idFromFixture(AttributeValue::class, 'size_large'),
            $this->idFromFixture(AttributeValue::class, 'color_blue'),
        ]);

        $this->submit('size_small', 'color_blue');

        $this->assertSame([], $this->variationsInCart());
    }

    public function testRequiredFieldOfAModuleIsChecked(): void
    {
        AddProductForm::add_extension(VariationFormTest_EngravingExtension::class);

        $this->submit('size_small', 'color_red', ['Engraving' => '']);
        $this->assertSame([], $this->variationsInCart(), 'refused without the required text');

        $this->submit('size_small', 'color_red', ['Engraving' => 'Anna']);
        $this->assertSame([$this->idFromFixture(Variation::class, 'redSmall')], $this->variationsInCart());
    }

    public function testEmptyQuantityStillCountsAsOne(): void
    {
        $this->submit('size_small', 'color_red', ['Quantity' => '']);

        $this->assertSame([$this->idFromFixture(Variation::class, 'redSmall')], $this->variationsInCart());
        $this->assertEquals(1, ShoppingCart::curr()->Items()->first()->Quantity);
    }

    public function testInvalidQuantityIsReportedAsInvalid(): void
    {
        $this->submit('size_small', 'color_red', ['Quantity' => 'two']);

        $form = VariationForm::create(ProductController::create($this->ball), 'Form');
        $form->restoreFormState();

        $this->assertSame([], $this->variationsInCart());
        $this->assertSame('Invalid number', $form->Fields()->dataFieldByName('Quantity')->getMessage());
    }

    public function testValidateVariantStillAnswersBeforeEverythingIsFilledIn(): void
    {
        AddProductForm::add_extension(VariationFormTest_EngravingExtension::class);

        $response = $this->submit('size_small', 'color_red', ['ValidateVariant' => 1]);
        $answer = json_decode((string) $response->getBody(), true);

        $this->assertTrue($answer['Success'] ?? null);
        $this->assertSame([], $this->variationsInCart());
    }

    private function submit(?string $size, ?string $color, array $extra = []): HTTPResponse
    {
        return $this->post($this->ball->Link('Form'), $extra + [
            'ProductAttributes' => [
                $this->idFromFixture(AttributeType::class, 'size') =>
                    $size ? $this->idFromFixture(AttributeValue::class, $size) : '',
                $this->idFromFixture(AttributeType::class, 'color') =>
                    $color ? $this->idFromFixture(AttributeValue::class, $color) : '',
            ],
            'Quantity' => 1,
            'action_addtocart' => 1,
        ]);
    }

    private function attributeField(VariationForm $form, string $type)
    {
        return $form->Fields()->dataFieldByName(
            sprintf('ProductAttributes[%d]', $this->idFromFixture(AttributeType::class, $type))
        );
    }

    /**
     * @return int[]
     */
    private function variationsInCart(): array
    {
        $order = ShoppingCart::curr();

        return $order ? array_map(intval(...), $order->Items()->column('ProductVariationID')) : [];
    }
}
