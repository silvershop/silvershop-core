<?php

declare(strict_types=1);

namespace SilverShop\Checkout;

use ErrorException;
use Exception;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Currency\CurrencyService;
use SilverShop\Extension\OrderManipulationExtension;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Order;
use SilverShop\ShopTools;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Omnipay\Exception\InvalidConfigurationException;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\Service\ServiceFactory;
use SilverStripe\Omnipay\Service\ServiceResponse;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Security;

/**
 * Handles tasks to be performed on orders, particularly placing and processing/fulfilment.
 * Placing, Emailing Reciepts, Status Updates, Printing, Payments - things you do with a completed order.
 *
 * @package shop
 */
class OrderProcessor
{
    use Injectable;
    use Configurable;

    private static bool $send_admin_notification = false;

    private static bool $send_confirmation = false;

    protected Order $order;

    /**
     * @var OrderEmailNotifier
     */
    protected $notifier;

    protected string $error = '';

    /**
     * Assign the order to a local variable
     */
    public function __construct(Order $order)
    {
        $this->order = $order;
        $this->notifier = OrderEmailNotifier::create($order);
    }

    /**
     * URL to display success message to the user.
     * Happens after any potential offsite gateway redirects.
     *
     * @return string Relative URL
     */
    public function getReturnUrl(): string
    {
        return $this->order->Link();
    }

    /**
     * Create a payment model, and provide link to redirect to external gateway,
     * or redirect to order link.
     *
     * @param string $gateway the gateway to use
     * @param array $gatewaydata the data that should be passed to the gateway
     * @param string $successUrl (optional) return URL for successful payments.
     *                            If left blank, the default return URL will be
     *                            used @see getReturnUrl
     * @param string $cancelUrl (optional) return URL for cancelled/failed payments
     *
     * @return ServiceResponse|null
     * @throws InvalidConfigurationException
     */
    public function makePayment($gateway, $gatewaydata = [], $successUrl = null, $cancelUrl = null)
    {
        $payment = $this->createPayment($gateway);

        if (!$payment) {
            return null;
        }

        $payment->setSuccessUrl($successUrl ? $successUrl : $this->getReturnUrl());

        // Explicitly set the cancel URL
        if ($cancelUrl) {
            $payment->setFailureUrl($cancelUrl);
        }

        /** @var ServiceFactory $serviceFactory */
        $serviceFactory = ServiceFactory::create();
        $paymentService = $serviceFactory->getService($payment, ServiceFactory::INTENT_PAYMENT);

        // Initiate payment, get the result back
        try {
            $serviceResponse = $paymentService->initiate($this->getGatewayData($gatewaydata));
        } catch (\SilverStripe\Omnipay\Exception\Exception $exception) {
            // error out when an exception occurs
            $this->error($exception->getMessage());
            return null;
        }

        // Check if the service response itself contains an error
        if ($serviceResponse->isError()) {
            if ($opResponse = $serviceResponse->getOmnipayResponse()) {
                $this->error($opResponse->getMessage());
            } else {
                $this->error(
                    $this->extractServiceResponseErrorMessage($serviceResponse)
                    ?? 'An unspecified payment error occurred. Please check the payment messages.'
                );
            }
        }

        // For an OFFSITE payment, serviceResponse will now contain a redirect
        // For an ONSITE payment, ShopPayment::onCaptured will have been called, which will have called completePayment

        return $serviceResponse;
    }

    /**
     * Map shop data to omnipay fields
     *
     * @param array $customData Usually user submitted data.
     */
    protected function getGatewayData($customData): array
    {
        $shipping = $this->order->getShippingAddress();
        $billing = $this->order->getBillingAddress();

        $numPayments = Payment::get()
            ->filter(['OrderID' => $this->order->ID])
            ->count() - 1;

        $transactionId = $this->order->Reference . ($numPayments > 0 ? '-' . $numPayments : '');

        // A cart has no reference yet: show its ID padded like the default reference, without generating one
        // (extensions may reserve gap-free numbers in generateReference()).
        $reference = $this->order->getField('Reference') ?: str_pad(
            (string) $this->order->ID,
            $this->order->config()->get('reference_id_padding'),
            '0',
            STR_PAD_LEFT
        );

        return array_merge(
            [
                // Some gateways (e.g. Mollie) require a description; custom data can still override it.
                'description' => _t(
                    __CLASS__ . '.PaymentDescription',
                    'Order {reference}',
                    ['reference' => $reference]
                ),
            ],
            $customData,
            [
                'transactionId'    => $transactionId,
                'firstName'        => $this->order->FirstName,
                'lastName'         => $this->order->Surname,
                'email'            => $this->order->Email,
                'company'          => $billing->Company,
                'billingAddress1'  => $billing->Address,
                'billingAddress2'  => $billing->AddressLine2,
                'billingCity'      => $billing->City,
                'billingPostcode'  => $billing->PostalCode,
                'billingState'     => $billing->State,
                'billingCountry'   => $billing->Country,
                'billingPhone'     => $billing->Phone,
                'shippingAddress1' => $shipping->Address,
                'shippingAddress2' => $shipping->AddressLine2,
                'shippingCity'     => $shipping->City,
                'shippingPostcode' => $shipping->PostalCode,
                'shippingState'    => $shipping->State,
                'shippingCountry'  => $shipping->Country,
                'shippingPhone'    => $shipping->Phone,
            ]
        );
    }

    /**
     * Create a new payment for an order
     */
    public function createPayment($gateway): bool|Payment
    {
        if (!GatewayInfo::isSupported($gateway)) {
            $this->error(
                _t(
                    __CLASS__ . ".InvalidGateway",
                    "`{gateway}` isn't a valid payment gateway.",
                    'gateway is the name of the payment gateway',
                    ['gateway' => $gateway]
                )
            );
            return false;
        }

        if (!$this->order->canPay(Security::getCurrentUser())) {
            $this->error(_t(__CLASS__ . ".CantPay", "Order can't be paid for."));
            return false;
        }

        $payment = Payment::create()->init(
            $gateway,
            $this->order->TotalOutstanding(true),
            ShopConfigExtension::get_site_currency()
        );
        $this->order->Payments()->add($payment);
        return $payment;
    }

    /**
     * Complete payment processing
     *    - send receipt
     *    - update order status according to the payment status
     *    - fire event hooks
     */
    public function completePayment(): void
    {
        if (!$this->order->IsPaid()) {
            $this->order->extend('onPayment');

            if ($this->canPlace($this->order)) {
                $this->placeOrder();
            } elseif ($this->order->Locale) {
                ShopTools::install_locale($this->order->Locale);
            }

            if (($this->order->GrandTotal() > 0 && $this->order->TotalOutstanding(false) <= 0)
                // Zero-dollar order (e.g. paid with loyalty points)
                || ($this->order->GrandTotal() == 0 && Order::config()->get('allow_zero_order_total'))
            ) {
                //set order as paid
                $this->order->setStatus('Paid', 'payment_received');
                $this->order->write();
            }
        }
    }

    /**
     * Determine if an order can be placed.
     */
    public function canPlace(?Order $order): bool
    {
        if (!$order instanceof Order) {
            $this->error(_t(__CLASS__ . ".NoOrder", "Order does not exist."));
            return false;
        }

        //order status is applicable
        if (!$order->IsCart()) {
            $this->error(_t(__CLASS__ . ".NotCart", "Order is not a cart."));
            return false;
        }

        //order has products
        if ($order->Items()->Count() <= 0) {
            $this->error(_t(__CLASS__ . ".NoItems", "Order has no items."));
            return false;
        }

        return true;
    }

    /**
     * Takes an order from being a cart to awaiting payment.
     *
     * @return bool - success/failure
     */
    public function placeOrder(): bool
    {
        if (!$this->order->exists()) {
            $this->error(_t(__CLASS__ . ".NoOrderStarted", "A new order has not yet been started."));
            return false;
        }

        if (!$this->canPlace($this->order)) { //final cart validation
            return false;
        }

        if ($this->order->Locale) {
            ShopTools::install_locale($this->order->Locale);
        }

        if (DB::get_conn()->supportsTransactions()) {
            DB::get_conn()->transactionStart();
        }

        //update status
        if ($this->order->TotalOutstanding(false) !== 0.0) {
            $this->order->setStatus('Unpaid', 'placed_unpaid');
        } else {
            $this->order->setStatus('Paid', 'placed_paid');
        }

        if (!$this->order->Placed) {
            $this->order->setField('Placed', DBDatetime::now()->Rfc2822()); //record placed order datetime
            $this->order->IPAddress = Controller::curr()->getRequest()->getIP(); //record client IP
        }

        // Add an error handler that throws an exception upon error, so that we can catch errors as exceptions
        // in the following block.
        set_error_handler(
            function ($severity, $message, $file, $line): bool {
                if ((error_reporting() & $severity) === 0) {
                    // suppressed error, for example from exif_read_data in image manipulation
                    return false;
                }

                throw new ErrorException($message, 0, $severity, $file, $line);
            },
            E_ALL & ~(E_NOTICE | E_DEPRECATED | E_USER_DEPRECATED)
        );

        try {
            //re-write all attributes and modifiers to make sure they are up-to-date before they can't be changed again
            $items = $this->order->Items();
            if ($items->exists()) {
                foreach ($items as $item) {
                    $item->onPlacement();
                    $item->write();
                }
            }

            $modifiers = $this->order->Modifiers();
            if ($modifiers->exists()) {
                foreach ($modifiers as $modifier) {
                    $modifier->write();
                }
            }

            //add member to order & customers group
            if ($member = Security::getCurrentUser()) {
                if (!$this->order->MemberID) {
                    $this->order->MemberID = $member->ID;
                }

                $cgroup = ShopConfigExtension::current()->CustomerGroup();
                if ($cgroup->exists()) {
                    $member->Groups()->add($cgroup);
                }
            }

            // Store the exchange rate at time of placement for historical records
            if (!$this->order->ExchangeRate) {
                $currencyService = Injector::inst()->get(CurrencyService::class);
                $baseCurrency = ShopConfigExtension::get_site_currency();
                if (!$this->order->Currency) {
                    $this->order->Currency = $currencyService->getActiveCurrency();
                }

                $this->order->ExchangeRate = $currencyService->getExchangeRate($baseCurrency, $this->order->Currency);
            }

            // Assign the order reference before the hook, so onPlaceOrder handlers (e.g. emails) see the final
            // reference rather than the bare ID. write() would otherwise only generate it afterwards.
            if (!$this->order->getField('Reference')) {
                $this->order->generateReference();
            }

            //allow decorators to do stuff when order is saved.
            $this->order->extend('onPlaceOrder');
            $this->order->write();
        } catch (Exception $exception) {
            // Rollback the transaction if an error occurred
            if (DB::get_conn()->supportsTransactions()) {
                DB::get_conn()->transactionRollback();
            }

            $this->error($exception->getMessage());
            return false;
        } finally {
            // restore the error handler, no matter what
            restore_error_handler();
        }

        // Everything went through fine, complete the transaction
        if (DB::get_conn()->supportsTransactions()) {
            DB::get_conn()->transactionEnd();
        }

        //remove from session
        ShoppingCart::singleton()->clear(false);
        /*
        $cart = ShoppingCart::curr();
        if ($cart && $cart->ID == $this->order->ID) {
            // clear the cart, but don't write the order in the process (order is finalized and should NOT be overwritten)
        }
        */

        //send confirmation if configured and receipt hasn't been sent
        if (self::config()->get('send_confirmation')
            && !$this->order->ReceiptSent
        ) {
            $this->notifier->sendConfirmation();
        }

        //notify admin, if configured
        if (self::config()->get('send_admin_notification')) {
            $this->notifier->sendAdminNotification();
        }

        // Save order reference to session
        OrderManipulationExtension::add_session_order($this->order);

        return true; //report success
    }


    public function getOrder(): Order
    {
        return $this->order;
    }


    public function getError(): ?string
    {
        return $this->error;
    }


    protected function error(string $message): self
    {
        $this->error = $message;

        return $this;
    }

    /**
     * Tries to resolve a useful gateway message when Omnipay has no response payload.
     */
    protected function extractServiceResponseErrorMessage(ServiceResponse $serviceResponse): ?string
    {
        $payment = $serviceResponse->getPayment();
        if (!$payment || !$payment->exists()) {
            return null;
        }

        $message = $payment->Messages()
            ->exclude('Message', '')
            ->sort('Created', 'DESC')
            ->first();

        if (!$message || !isset($message->Message) || !is_string($message->Message) || $message->Message === '') {
            return null;
        }

        return $message->Message;
    }
}
