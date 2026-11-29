<?php

namespace App\Filament\Doctor\Pages\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * The doctor's dashboard sign-in. An account with the right password that is
 * not a clinic's owner — an assistant — is told this dashboard is the
 * doctor's, rather than that its password is wrong. Nothing is given away:
 * the password was right.
 */
class Login extends BaseLogin
{
    private bool $notAnOwner = false;

    public function getHeading(): string|Htmlable|null
    {
        return __('doctor_panel.login.heading');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('doctor_panel.login.subheading');
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        $allowed = parent::isUserAllowedToAccessPanel($user);
        $this->notAnOwner = ! $allowed;

        return $allowed;
    }

    protected function throwFailureValidationException(): never
    {
        if ($this->notAnOwner) {
            throw ValidationException::withMessages([
                'data.email' => __('doctor_panel.login.owners_only'),
            ]);
        }

        parent::throwFailureValidationException();
    }
}
