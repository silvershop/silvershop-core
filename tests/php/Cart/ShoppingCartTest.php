<?php

declare(strict_types=1);

namespace SilverShop\Tests\Cart;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\OrderItem;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Tests\ShopTestBootstrap;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

final class ShoppingCartTest extends SapphireTest
{
    protected static $fixture_file  = [
        '../Fixtures/shop.yml',
        '../Fixtures/variations.yml'
    ];

    public static $disable_theme  = true;

    protected static $use_draft_site = false;

    /**
     * @var Product
     */
    protected $product;

    /**
     * @var ShoppingCart
     */
    protected $cart;

    protected function setUp(): void
    {
        parent::setUp();
        ShopTestBootstrap::setConfiguration(); //reset config
        Config::modify()->set(Order::class, 'extensions', [ShoppingCartTest_TestShoppingCartHooksExtension::class]);

        ShoppingCart::singleton()->clear();
        ShoppingCartTest_TestShoppingCartHooksExtension::reset();

        $this->cart = ShoppingCart::singleton();
        $this->product = $this->objFromFixture(Product::class, 'mp3player');
        $this->product->publishSingle();
    }

    public function testAddToCart(): void
    {
        $this->assertTrue((bool)$this->cart->add($this->product), "add one item");
        $this->assertEquals(
            ['onStartOrder', 'beforeAdd', 'afterAdd'],
            ShoppingCartTest_TestShoppingCartHooksExtension::$stack
        );

        $this->assertTrue((bool)$this->cart->add($this->product), "add another item");
        $this->assertEquals(
            ['onStartOrder', 'beforeAdd', 'afterAdd', 'beforeAdd', 'afterAdd'],
            ShoppingCartTest_TestShoppingCartHooksExtension::$stack
        );

        $item = $this->cart->get($this->product);
        $this->assertEquals($item->Quantity, 2, "quantity is 2");
    }

    public function testRemoveWithNoCartIsNoOp(): void
    {
        $this->assertNull($this->cart->current(), 'fixture starts without a cart');
        $this->assertTrue((bool) $this->cart->remove($this->product), 'remove with no cart is a successful no-op');
    }

    public function testRemoveFromCart(): void
    {
        $this->assertTrue((bool)$this->cart->add($this->product), "add item");
        $this->assertEquals(
            ['onStartOrder', 'beforeAdd', 'afterAdd'],
            ShoppingCartTest_TestShoppingCartHooksExtension::$stack
        );

        $this->assertTrue($this->cart->remove($this->product), "item was removed");
        $this->assertEquals(
            ['onStartOrder', 'beforeAdd', 'afterAdd', 'beforeRemove', 'afterRemove'],
            ShoppingCartTest_TestShoppingCartHooksExtension::$stack
        );
        $item = $this->cart->get($this->product);
        $this->assertFalse((bool)$item, "item not in cart");
        $this->assertFalse($this->cart->remove($this->product), "try remove non-existent item");
    }

    public function testSetQuantity(): void
    {
        $this->assertTrue((bool)$this->cart->setQuantity($this->product, 25), "quantity set");

        $this->assertEquals(
            ['onStartOrder', 'beforeSetQuantity', 'afterSetQuantity'],
            ShoppingCartTest_TestShoppingCartHooksExtension::$stack
        );

        $item = $this->cart->get($this->product);
        $this->assertEquals($item->Quantity, 25, "quantity is 25");
    }

    public function testClear(): void
    {
        $this->assertTrue((bool)$this->cart->add($this->product), "add one item");
        $this->assertTrue((bool)$this->cart->add($this->product), "add another item");
        $this->assertInstanceOf(Order::class, $this->cart->current(), "there's a cart");
        $this->assertTrue($this->cart->clear(), "clear the cart");
        $this->assertFalse((bool)$this->cart->current(), "there is no cart");
    }

    public function testCartSingleton(): void
    {
        $this->assertTrue((bool)$this->cart->add($this->product), "add one item");
        $order = $this->cart->current();

        $this->assertEquals($order->ID, ShoppingCart::curr()->ID, "if singleton order ids will match");
    }

    public function testErrorInCartHooks(): void
    {
        Config::modify()->set(Order::class, 'extensions', [ShoppingCartTest_TestShoppingCartErroringHooksExtension::class]);

        ShoppingCart::singleton()->clear();
        $shoppingCart = ShoppingCart::singleton();

        $this->assertTrue((bool)$this->cart->add($this->product, 1), "add one item");
        $item = $shoppingCart->get($this->product);
        $this->assertFalse(
            (bool)$this->cart->add($this->product, 1),
            "Cannot add more than one item, extension will error"
        );
        $this->assertEquals($item->Quantity, 1, "quantity is 1");

        $this->assertTrue((bool)$shoppingCart->setQuantity($this->product, 10), "quantity set");
        $item = $shoppingCart->get($this->product);
        $this->assertEquals($item->Quantity, 10, "quantity is 10");

        $this->assertFalse((bool)$shoppingCart->setQuantity($this->product, 11), "Cannot set quantity to more than 10 items");
        $item = $shoppingCart->get($this->product);
        $this->assertEquals($item->Quantity, 10, "quantity is 10");
    }

    public function testProductVariations(): void
    {
        /** @var Variation $variation */
        $variation = $this->objFromFixture(Variation::class, 'redLarge');

        /** @var Variation $ball2 */
        $ball2 = $this->objFromFixture(Variation::class, 'redSmall');

        $this->assertTrue((bool)$this->cart->add($variation), "add one item");

        $this->assertEquals(
            ['onStartOrder', 'beforeAdd', 'afterAdd'],
            ShoppingCartTest_TestShoppingCartHooksExtension::$stack
        );

        $this->assertTrue((bool)$this->cart->add($ball2), "add another item");
        $this->assertTrue($this->cart->remove($variation), "remove first item");

        $this->assertEquals(
            ['onStartOrder', 'beforeAdd', 'afterAdd', 'beforeAdd', 'afterAdd', 'beforeRemove', 'afterRemove'],
            ShoppingCartTest_TestShoppingCartHooksExtension::$stack
        );

        $this->assertFalse((bool)$this->cart->get($variation), "first item not in cart");
        $this->assertNotNull($this->cart->get($ball2), "second item is in cart");

        /** @var Product $dataObject */
        $dataObject = $this->objFromFixture(Product::class, 'ball');

        $redLarge = $this->objFromFixture(Variation::class, 'redLarge');
        $redLarge->Price = 0;
        $redLarge->write();

        $dataObject->BasePrice = 0;
        $dataObject->write();

        $item = $this->cart->add($dataObject);
        $this->assertNotNull($item, "Product with variations can be added to cart");
        $this->assertInstanceOf(OrderItem::class, $item, 'A variation should be added to cart.');
        $this->assertEquals(20, $item->Buyable()->Price, 'The buyable variation was added');
    }

    public function testAddVariationWithExplicitQuantity(): void
    {
        /** @var Variation $variation */
        $variation = $this->objFromFixture(Variation::class, 'redLarge');

        $this->assertTrue((bool) $this->cart->add($variation, 4), 'add four of one variation');
        $item = $this->cart->get($variation);
        $this->assertNotNull($item);
        $this->assertSame(4, (int) $item->Quantity);
    }

    public function testRemovedUnavailableCountIsKeptPerOrder(): void
    {
        $this->cart->add($this->product);
        $order = $this->cart->current();
        $this->makeProductUnavailable();

        $this->assertNull($this->cart->get($this->product), 'removed');
        $this->assertSame(1, $this->cart->getRemovedUnavailableCount());
        $this->assertSame(1, $this->cart->getRemovedUnavailableCount($order));
        $this->assertSame(0, $this->cart->getRemovedUnavailableCount($this->objFromFixture(Order::class, 'cart')));

        $this->cart->setCurrent($order);
        $this->assertSame(1, $this->cart->getRemovedUnavailableCount($order), 'still known for the same order');
    }

    public function testCurrentKeepsTheLinesOfAPlacedOrder(): void
    {
        $this->cart->add($this->product);
        $order = $this->cart->current();
        // Placed, but still loaded as the cart, as while OrderProcessor::placeOrder() runs its hooks.
        $order->Status = 'Unpaid';
        $order->write();
        $this->makeProductUnavailable();

        $this->cart->current();

        $this->assertSame(1, $order->Items()->count(), 'the placed order keeps its line');
        $this->assertSame(0, $this->cart->getRemovedUnavailableCount($order));
        $this->cart->clear(false);
    }

    public function testClearFindsTheSessionCartWhenItWasNotLoadedYet(): void
    {
        $this->cart->add($this->product);
        $orderID = $this->cart->current()->ID;

        // A new request: the session holds the cart, nothing has loaded it yet.
        $cart = ShoppingCart::create();

        $this->assertTrue($cart->clear());
        $this->assertNull($cart->current(), 'the session no longer holds the cart');
        $this->assertNotNull(Order::get()->byID($orderID), 'the cart was kept');
    }

    protected function makeProductUnavailable(): void
    {
        $this->product->AllowPurchase = false;
        $this->product->write();
        $this->product->publishSingle();
    }
}
