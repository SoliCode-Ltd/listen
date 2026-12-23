<?php

namespace App\Rules;

use App\Support\Mail\NeverEmail;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an address the site never writes to (App\Support\Mail\NeverEmail): an account made
 * with it could not be sent its confirmation link or a password reset.
 */
class CanBeEmailed implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && NeverEmail::holds($value)) {
            $fail(__('ui.backend.auth_email_not_reachable'));
        }
    }
}
