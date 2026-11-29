<?php

namespace App\Enums;

/**
 * Staff roles — see SPEC §2.
 *
 * Deliberately a tiny fixed set rather than a dynamic permission system.
 * Adding a role is an enum case plus the ability map below.
 */
enum UserRole: string
{
    /**
     * Platform operator. The only role that reaches the admin panel: creates
     * clinics, doctors and staff accounts, and nothing clinical.
     */
    case SUPER_ADMIN = 'super_admin';

    /**
     * Shared clinic-side account. Everything inside its own clinic, including
     * money and reports — all of it through the mobile app, never the panel.
     */
    case CLINIC = 'clinic';

    public function label(): string
    {
        return __('user.role.'.$this->value);
    }

    /**
     * @return list<string>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::SUPER_ADMIN => [
                'clinics.manage',
                'staff.manage',
            ],
            self::CLINIC => [
                'bookings.manage',
                'queue.manage',
                'patients.view',
                'settings.manage',
                'prices.view',
                'reports.view',
                // Gated further per account: see StaffPermission.
                StaffPermission::MANAGE_SCHEDULE->value,
                StaffPermission::MANAGE_BRANCHES->value,
                // The doctor only: see User::OWNER_ONLY_ABILITIES.
                'team.manage',
            ],
        };
    }

    public function can(string $ability): bool
    {
        return in_array($ability, $this->abilities(), true);
    }

    /** Roles that sign in to the mobile app. */
    public function usesMobileApp(): bool
    {
        return $this === self::CLINIC;
    }

    /**
     * Roles that sign in to the operator's Filament panel (`admin`).
     *
     * Only the platform operator. A doctor runs their clinic from the app, and
     * reads their clinics side by side on their own dashboard — the separate
     * `doctor` panel, which User::canAccessPanel() opens to a clinic's owner.
     */
    public function usesPanel(): bool
    {
        return $this === self::SUPER_ADMIN;
    }

    /** Whether the account is scoped to one or more clinics. */
    public function requiresClinic(): bool
    {
        return $this !== self::SUPER_ADMIN;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_reduce(
            self::cases(),
            fn (array $carry, self $case) => $carry + [$case->value => $case->label()],
            [],
        );
    }
}
