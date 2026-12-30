<?php

namespace App\Enum;

enum VerificationPurpose: string
{
    case REGISTRATION   = 'registration';
    case PASSWORD_RESET = 'password_reset';
    /** A guest registering, or a player changing their email. The code goes to the new address. */
    case EMAIL_CHANGE   = 'email_change';
}
