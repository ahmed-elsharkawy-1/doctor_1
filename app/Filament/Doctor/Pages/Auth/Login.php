<?php

namespace App\Filament\Doctor\Pages\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * The doctor's dashboard sign-in. An assistant — an active clinic account
 * that is not an owner — with the right password is told this dashboard is
 * the doctor's, rather than that its password is wrong. Everyone else turned
 * away (an inactive account, a super admin, an owner whose clinics are all
 * off) gets the usual error, which says nothing about the password.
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
        $this->notAnOwner = ! $allowed
            && $user instanceof User
            && $user->is_active
            && $user->role === UserRole::CLINIC
            && ! $user->is_owner;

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
