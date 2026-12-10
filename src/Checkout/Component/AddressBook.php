<?php

declare(strict_types=1);

namespace SilverShop\Checkout\Component;

use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Core\Validation\ValidationException;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Config;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\i18n\i18nEntityProvider;
use SilverStripe\Security\Security;

/**
 * Adds the ability to use the member's address book for choosing addresses
 */
abstract class AddressBook extends Address implements i18nEntityProvider
{
    /**
     * The composite field tag to use
     */
    private static string $composite_field_tag = 'div';

    protected bool $addtoaddressbook = true;

    public function getFormFields(Order $order): FieldList
    {
        $fieldList = parent::getFormFields($order);

        if (($existingaddressfields = $this->getExistingAddressFields()) instanceof FieldList) {
            // Checkout UI (address book toggle + payment methods) is loaded via {@see CheckoutForm}.
            // add the fields for a new address after the dropdown field
            $existingaddressfields->merge($fieldList);
            // group under a composite field (invisible by default) so we
            // easily know which fields to show/hide
            $label = _t(
                sprintf('SilverShop\Model\Address.%sAddress', $this->addresstype),
                $this->addresstype . ' Address'
            );

            return FieldList::create(
                CompositeField::create($existingaddressfields)
                    ->addExtraClass('silvershop-has-existing-values')
                    ->setLegend($label)
                    ->setTag(Config::inst()->get(self::class, 'composite_field_tag'))
            );
        }

        return $fieldList;
    }

    /**
     * Allow choosing from an existing address
     *
     * @return FieldList|null fields for
     */
    public function getExistingAddressFields(): ?FieldList
    {
        $member = Security::getCurrentUser();
        if ($member && $member->AddressBook()->exists()) {
            $addressoptions = $member->AddressBook()->sort('Created', 'DESC')->map('ID', 'toString')->toArray();
            $addressoptions['newaddress'] = _t('SilverShop\Model\Address.CreateNewAddress', 'Create new {AddressType} address', '', ["AddressType" => $this->addresstype]);
            $fieldtype = count($addressoptions) > 3 ? DropdownField::class : OptionsetField::class;

            $label = _t(sprintf('SilverShop\Model\Address.Existing%sAddress', $this->addresstype), sprintf('Existing %s Address', $this->addresstype));

            return FieldList::create(
                $fieldtype::create(
                    $this->addresstype . 'AddressID',
                    $label,
                    $addressoptions,
                    $member->{'Default' . $this->addresstype . 'AddressID'}
                )->addExtraClass('silvershop-existing-values')
            );
        }

        return null;
    }

    public function getData(Order $order): array
    {
        $data = parent::getData($order);
        $member = Security::getCurrentUser();
        if (!$member || !$member->AddressBook()->exists()) {
            return $data;
        }

        $addressIDField = $this->addresstype . 'AddressID';
        $selectedAddressID = isset($data[$addressIDField]) ? (int)$data[$addressIDField] : 0;
        $address = $selectedAddressID > 0 ? $member->AddressBook()->byID($selectedAddressID) : null;

        if (!$address) {
            $address = $member->{'Default' . $this->addresstype . 'Address'}();
            if (!$address || !$address->exists() || !$member->AddressBook()->byID((int)$address->ID)) {
                $address = $member->AddressBook()->sort('Created', 'DESC')->first();
            }
        }

        if ($address && $address->exists()) {
            // Only overwrite the address fields the form already exposes — don't leak record metadata
            // (ID, ClassName, Created, LastEdited, MemberID, …) into the prefill data.
            foreach ($address->toMap() as $field => $value) {
                if (array_key_exists($field, $data)) {
                    $data[$field] = $value;
                }
            }
            $data[$addressIDField] = $address->ID;
        }

        return $data;
    }

    /**
     * We don't know at the front end which fields are required so we defer to validateData
     *
     */
    public function getRequiredFields(Order $order): array
    {
        return [];
    }

    /**
     * @throws ValidationException
     */
    public function validateData(Order $order, array $data): bool
    {
        $validationResult = ValidationResult::create();
        $existingID =
            empty($data[$this->addresstype . 'AddressID']) ? 0 : (int)$data[$this->addresstype . 'AddressID'];

        if ($existingID !== 0) {
            $member = Security::getCurrentUser();
            // If existing address selected, check that it exists in $member->AddressBook
            if (!$member || !$member->AddressBook()->byID($existingID)) {
                $validationResult->addFieldError(
                    $this->addresstype . 'AddressID',
                    _t(__CLASS__ . '.InvalidAddress', 'Invalid address supplied')
                );
                throw ValidationException::create($validationResult);
            }
        } else {
            // Otherwise, require the normal address fields
            $required = parent::getRequiredFields($order);
            $addressLabels = singleton(\SilverShop\Model\Address::class)->fieldLabels(false);

            foreach ($required as $fieldName) {
                if (empty($data[$fieldName])) {
                    // attempt to get the translated field name
                    $fieldLabel = isset($addressLabels[$fieldName]) ? $addressLabels[$fieldName] : $fieldName;
                    $errorMessage = _t(
                        'SilverShop\Forms.FIELDISREQUIRED',
                        '{name} is required',
                        ['name' => $fieldLabel]
                    );

                    $validationResult->addFieldError($fieldName, $errorMessage);
                    throw ValidationException::create($validationResult);
                }
            }
        }

        return true;
    }

    /**
     * Create a new address if the existing address has changed, or is not yet
     * created.
     *
     * @param  Order $order order to get addresses from
     * @param  array $data  data to set
     * @throws ValidationException
     */
    public function setData(Order $order, array $data): Order
    {
        $existingID =
            empty($data[$this->addresstype . 'AddressID']) ? 0 : (int)$data[$this->addresstype . 'AddressID'];
        if ($existingID > 0) {
            $order->{$this->addresstype . 'AddressID'} = $existingID;
            $order->write();
            $address = \SilverShop\Model\Address::get()->byID($existingID);
            $order->extend('onSet' . $this->addresstype . 'Address', $address);
        } else {
            parent::setData($order, $data);
        }

        return $order;
    }

    /**
     * Provide translatable entities for this class
     */
    public function provideI18nEntities(): array
    {
        if ($this->addresstype !== '' && $this->addresstype !== '0') {
            return [

                sprintf('SilverShop\Model\Address.%sAddress', $this->addresstype) => [
                    $this->addresstype . ' Address',
                    sprintf('Label for the %s address', $this->addresstype),
                ],
                sprintf('SilverShop\Model\Address.Existing%sAddress', $this->addresstype) => [
                    sprintf('Existing %s Address', $this->addresstype),
                    sprintf('Label to select an existing %s Address', $this->addresstype),
                ],
            ];
        }

        return [];
    }
}
