<?php

declare(strict_types=1);

namespace SilverShop\Tests\Model\Variation;

use SilverShop\Forms\VariationForm;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Page\ProductController;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * Covers variation price resolution: #1 fallback to the product BasePrice and
 * #2 the per-product "price all variations from base" flag.
 */
final class VariationPricingTest extends SapphireTest
{
    protected static $fixture_file = __DIR__ . '/../../Fixtures/variations.yml';

    protected static bool $use_draft_site = true;

    private function ballWith(float $variationPrice): array
    {
        $product = $this->objFromFixture(Product::class, 'ball'); // BasePrice 22.00
        $variation = $this->objFromFixture(Variation::class, 'redLarge');
        $variation->Price = $variationPrice;
        $variation->write();

        return [$product, $variation];
    }

    public function testFallbackToBasePriceWhenVariationHasNoPrice(): void
    {
        [, $variation] = $this->ballWith(0);
        // price_fallback defaults true → an unpriced variation inherits BasePrice.
        $this->assertSame(22.0, $variation->sellingPrice());
    }

    public function testVariationOwnPriceWins(): void
    {
        [, $variation] = $this->ballWith(18.5);
        $this->assertSame(18.5, $variation->sellingPrice());
    }

    public function testNoFallbackWhenDisabled(): void
    {
        Config::modify()->set(Variation::class, 'price_fallback', false);
        [, $variation] = $this->ballWith(0);
        $this->assertSame(0.0, $variation->sellingPrice());
    }

    public function testNoFallbackWhenZeroPriceAllowed(): void
    {
        Config::modify()->set(Product::class, 'allow_zero_price', true);
        [, $variation] = $this->ballWith(0);
        $this->assertSame(0.0, $variation->sellingPrice(), 'a deliberate 0 price is respected');
    }

    public function testFlatPricingUsesBasePriceRegardlessOfVariationPrice(): void
    {
        [$product, $variation] = $this->ballWith(18.5);
        $product->PriceVariationsFromBase = true;
        $product->write();

        $this->assertSame(22.0, $variation->sellingPrice(), 'flat pricing ignores the variation price');
    }

    public function testVariationAtBasePriceCanBeChosen(): void
    {
        [$product, $variation] = $this->ballWith(0); // redLarge at the base price of 22, redSmall has its own 20

        $this->assertTrue($variation->canPurchase());
        $this->assertSame(['Small', 'Large'], $this->sizesToChooseFrom($product));
        $this->assertContains($variation->ID, $this->variationsInForm($product));
        $this->assertEquals(20, $product->PriceRange()->Min->getValue());
        $this->assertEquals(22, $product->PriceRange()->Max->getValue());
    }

    public function testProductWithOnlyVariationsAtBasePriceCanBeChosen(): void
    {
        [$product] = $this->ballWith(0);
        $redSmall = $this->objFromFixture(Variation::class, 'redSmall');
        $redSmall->Price = 0;
        $redSmall->write();

        $this->assertSame(['Small', 'Large'], $this->sizesToChooseFrom($product));
        $this->assertFalse($product->PriceRange()->HasRange);
        $this->assertEquals(22, $product->PriceRange()->Min->getValue());
    }

    public function testFlatPricedVariationCanBeChosenWithoutTheFallback(): void
    {
        Config::modify()->set(Variation::class, 'price_fallback', false);
        [$product, $variation] = $this->ballWith(0);
        $product->PriceVariationsFromBase = true;
        $product->write();

        $this->assertTrue($variation->canPurchase());
        $this->assertSame(['Small', 'Large'], $this->sizesToChooseFrom($product));
        $this->assertContains($variation->ID, $this->variationsInForm($product));
    }

    public function testVariationWithoutAnyPriceCanNotBeChosen(): void
    {
        [$product, $variation] = $this->ballWith(0);
        $product->BasePrice = 0;
        $product->write();

        $this->assertFalse($variation->canPurchase());
        $this->assertSame(['Small'], $this->sizesToChooseFrom($product));
        $this->assertNotContains($variation->ID, $this->variationsInForm($product));
        $this->assertEquals(20, $product->PriceRange()->Min->getValue());
    }

    public function testVariationWithoutPriceCanNotBeChosenWhenTheFallbackIsOff(): void
    {
        Config::modify()->set(Variation::class, 'price_fallback', false);
        [$product, $variation] = $this->ballWith(0);

        $this->assertFalse($variation->canPurchase());
        $this->assertSame(['Small'], $this->sizesToChooseFrom($product));
        $this->assertNotContains($variation->ID, $this->variationsInForm($product));
        $this->assertFalse($product->PriceRange()->HasRange);
    }

    public function testFreeVariationCanBeChosenWhenZeroPriceIsAllowed(): void
    {
        Config::modify()->set(Product::class, 'allow_zero_price', true);
        [$product, $variation] = $this->ballWith(0);

        $this->assertSame(['Small', 'Large'], $this->sizesToChooseFrom($product));
        $this->assertContains($variation->ID, $this->variationsInForm($product));
        $this->assertEquals(0, $product->PriceRange()->Min->getValue());
    }

    public function testValidateVariantAnswersWithTheBasePrice(): void
    {
        [$product, $variation] = $this->ballWith(0);
        $request = new HTTPRequest('POST', '/', [], ['ValidateVariant' => 1]);
        $request->setSession(new Session([]));
        $controller = ProductController::create($product);
        $controller->setRequest($request);
        $form = VariationForm::create($controller, 'Form');

        $answer = json_decode($form->addtocart([
            'ProductAttributes' => $variation->AttributeValues()->map('TypeID', 'ID')->toArray(),
            'Quantity' => 1,
        ], $form), true);

        $this->assertTrue($answer['Success']);
        $this->assertEquals(22, $answer['Price']);
    }

    private function sizesToChooseFrom(Product $product): array
    {
        $size = $this->objFromFixture(AttributeType::class, 'size');

        return $product->possibleValuesForAttributeType($size)->sort('ID')->column('Value');
    }

    private function variationsInForm(Product $product): array
    {
        $form = VariationForm::create(ProductController::create($product), 'Form');

        return array_keys(json_decode($form->Fields()->dataFieldByName('VariationOptions')->getValue(), true));
    }
}
