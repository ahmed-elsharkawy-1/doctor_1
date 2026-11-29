<?php

namespace App\Filament\Admin\Resources\Users\Schemas;

use App\Enums\StaffPermission;
use App\Enums\UserRole;
use App\Models\Clinic;
use App\Models\User;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        /** @var User|null $actor */
        $actor = Auth::user();
        $isSuperAdmin = $actor?->isSuperAdmin() ?? false;

        return $schema->components([
            Section::make(__('filament.user.section.account'))
                ->schema([
                    TextInput::make('name')
                        ->label(__('filament.user.name'))
                        ->required()
                        ->maxLength(255),

                    TextInput::make('email')
                        ->label(__('filament.user.email'))
                        ->email()
                        ->required()
                        ->unique(ignoreRecord: true)
                        ->maxLength(255),

                    TextInput::make('phone')
                        ->label(__('filament.user.phone'))
                        ->tel()
                        ->maxLength(20),

                    TextInput::make('password')
                        ->label(__('filament.user.password'))
                        ->password()
                        ->revealable()
                        ->minLength(8)
                        ->maxLength(255)
                        // Required on create; on edit, leaving it blank keeps
                        // the existing password.
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->helperText(fn (string $operation): ?string => $operation === 'edit'
                            ? __('filament.user.password_hint')
                            : null),
                ])
                ->columns(2),

            Section::make(__('filament.user.section.access'))
                ->schema([
                    Select::make('role')
                        ->label(__('filament.user.role'))
                        ->options(fn (): array => $isSuperAdmin
                            ? UserRole::options()
                            : [UserRole::CLINIC->value => UserRole::CLINIC->label()])
                        ->required()
                        ->live()
                        ->default(UserRole::CLINIC->value),

                    Select::make('clinics')
                        ->label(__('filament.user.clinics'))
                        ->relationship('clinics', 'name')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->live()
                        // Super admins are platform-wide; everyone else must
                        // belong to at least one clinic.
                        ->visible(fn ($get): bool => $get('role') !== UserRole::SUPER_ADMIN->value)
                        ->required(fn ($get): bool => $get('role') !== UserRole::SUPER_ADMIN->value)
                        ->disabled(! $isSuperAdmin)
                        ->default(fn (): array => $isSuperAdmin ? [] : array_filter([$actor?->activeClinicId()])),

                    Select::make('doctor_id')
                        ->label(__('filament.user.doctor'))
                        ->relationship('doctor', 'name')
                        ->searchable()
                        ->preload()
                        ->visible(fn ($get): bool => $get('role') === UserRole::CLINIC->value)
                        ->helperText(__('filament.user.doctor_hint')),

                    Select::make('locale')
                        ->label(__('filament.user.locale'))
                        ->options(array_combine(
                            config('clinic.api.locales'),
                            config('clinic.api.locales'),
                        ))
                        ->default(config('clinic.api.default_locale')),

                    Toggle::make('is_active')
                        ->label(__('filament.common.is_active'))
                        ->default(true),

                    // Stands in for per-clinic roles until they exist. The
                    // report carries income and patients' phones.
                    Toggle::make('can_access_reports')
                        ->label(__('filament.user.can_access_reports'))
                        ->default(false)
                        ->visible(fn ($get): bool => $get('role') === UserRole::CLINIC->value)
                        ->helperText(__('filament.user.can_access_reports_hint')),

                    // ELA-17: the doctor holds everything; anyone else the
                    // daily work plus what is ticked below.
                    Toggle::make('is_owner')
                        ->label(__('filament.user.is_owner'))
                        ->default(false)
                        ->live()
                        ->visible(fn ($get): bool => $get('role') === UserRole::CLINIC->value)
                        ->helperText(__('filament.user.is_owner_hint')),

                    // A login linked to several clinics may own some and work
                    // at the others: the doctor's dashboard shows the money of
                    // these only. With one clinic, an owner owns it.
                    Select::make('owned_clinics')
                        ->label(__('filament.user.owned_clinics'))
                        ->multiple()
                        ->options(fn ($get): array => Clinic::query()->whereIn('id', (array) $get('clinics'))->pluck('name', 'id')->all())
                        ->visible(fn ($get): bool => $get('role') === UserRole::CLINIC->value && $get('is_owner') && count((array) $get('clinics')) > 1)
                        ->required(fn ($get): bool => $get('role') === UserRole::CLINIC->value && $get('is_owner') && count((array) $get('clinics')) > 1)
                        ->dehydrated(false)
                        ->helperText(__('filament.user.owned_clinics_hint')),

                    // ELA-17: a team member works only at these. The doctor
                    // works at every branch and needs none.
                    Select::make('branches')
                        ->label(__('filament.user.branches'))
                        ->relationship(
                            'branches',
                            'name',
                            modifyQueryUsing: fn (Builder $query, $get) => $query->whereIn('clinic_id', (array) $get('clinics')),
                        )
                        ->multiple()
                        ->preload()
                        ->visible(fn ($get): bool => $get('role') === UserRole::CLINIC->value && ! $get('is_owner'))
                        ->required(fn ($get): bool => $get('role') === UserRole::CLINIC->value && ! $get('is_owner'))
                        ->helperText(__('filament.user.branches_hint')),

                    CheckboxList::make('permissions')
                        ->label(__('filament.user.permissions'))
                        ->options(StaffPermission::options())
                        // What every assistant had before ELA-17, as the
                        // migration and onboarding give it.
                        ->default([StaffPermission::MANAGE_SCHEDULE->value])
                        ->visible(fn ($get): bool => $get('role') === UserRole::CLINIC->value && ! $get('is_owner'))
                        ->helperText(__('filament.user.permissions_hint')),
                ])
                ->columns(2),
        ]);
    }
}
