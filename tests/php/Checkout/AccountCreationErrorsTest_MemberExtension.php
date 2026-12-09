<?php

declare(strict_types=1);

namespace SilverShop\Tests\Checkout;

use SilverStripe\Core\Extension;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Security\Member;

/**
 * Refuses a new member with the email REFUSED_EMAIL: an error on the Password field and a form message, each with
 * a code.
 *
 * @extends Extension<Member>
 */
class AccountCreationErrorsTest_MemberExtension extends Extension implements TestOnly
{
    public const REFUSED_EMAIL = 'refused@example.test';

    protected function updateValidate(ValidationResult $validationResult): void
    {
        if ($this->getOwner()->Email !== self::REFUSED_EMAIL) {
            return;
        }

        $validationResult->addFieldError(
            'Password',
            'This password appeared in a data breach',
            ValidationResult::TYPE_ERROR,
            'PASSWORD_BREACHED'
        );
        $validationResult->addError(
            '<strong>Accounts</strong> are reviewed first',
            ValidationResult::TYPE_WARNING,
            'ACCOUNT_REVIEW',
            ValidationResult::CAST_HTML
        );
    }
}
