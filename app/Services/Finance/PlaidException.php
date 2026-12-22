<?php

namespace App\Services\Finance;

use RuntimeException;

/**
 * Raised when Plaid answers with an error, or can't be reached at all. Plaid
 * errors carry an `error_type` and an `error_code`; `display_message`, when
 * Plaid gives one, is written for the user.
 */
class PlaidException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $errorType = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $displayMessage = null,
    ) {
        parent::__construct($message);
    }

    /**
     * The bank wants the user to sign in again: its login changed, or its
     * consent ran out. Link's update mode mends it; nothing else will.
     */
    public function needsLogin(): bool
    {
        return in_array($this->errorCode, ['ITEM_LOGIN_REQUIRED', 'PENDING_EXPIRATION', 'PENDING_DISCONNECT'], true);
    }
}
