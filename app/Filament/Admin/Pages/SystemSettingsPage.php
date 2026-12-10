<?php

namespace App\Filament\Admin\Pages;

use App\Enums\OtpChannel;
use App\Models\OtpAlarm;
use App\Models\OtpSendAttempt;
use App\Models\User;
use App\Services\Messaging\Otp\OtpChannelResolver;
use App\Services\Messaging\Otp\OtpDispatcher;
use App\Services\Messaging\Otp\OtpSendReport;
use App\Services\Messaging\OtpAlarmMonitor;
use App\Services\Settings\SystemSettings;
use App\Support\PhoneNumber;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use UnitEnum;

/**
 * Project-wide settings a super admin changes here instead of in the
 * server's .env. Each field shows what the app is using now; saving stores
 * only what was changed, so everything else keeps following .env. Every rule
 * lives in SystemSettings.
 */
class SystemSettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'platform';

    protected static ?int $navigationSort = 90;

    protected static ?string $slug = 'system-settings';

    protected string $view = 'filament.admin.system-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->isSuperAdmin() ?? false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav.platform');
    }

    public static function getNavigationLabel(): string
    {
        return __('filament.system_settings.title');
    }

    public function getTitle(): string
    {
        return __('filament.system_settings.title');
    }

    public function getSubheading(): ?string
    {
        return __('filament.system_settings.subheading');
    }

    public function mount(): void
    {
        $this->form->fill($this->settings()->formState());
    }

    public function form(Schema $schema): Schema
    {
        $toggle = fn (string $key) => Toggle::make($key)
            ->label(__("filament.system_settings.fields.{$key}"))
            ->helperText(__("filament.system_settings.hints.{$key}"));

        $number = fn (string $key, int $min, int $max) => TextInput::make($key)
            ->label(__("filament.system_settings.fields.{$key}"))
            ->helperText(__("filament.system_settings.hints.{$key}"))
            ->numeric()
            ->integer()
            ->minValue($min)
            ->maxValue($max)
            ->required();

        $text = fn (string $key) => TextInput::make($key)
            ->label(__("filament.system_settings.fields.{$key}"))
            ->maxLength(255);

        return $schema
            ->components([
                Section::make(__('filament.system_settings.section.self_booking'))
                    ->schema([
                        $toggle(SystemSettings::REQUIRE_OTP),
                        $toggle('self_booking.show_price'),
                        $number('self_booking.otp.resend_cooldown', 30, 600),
                        $number('self_booking.otp.max_per_phone_hour', 1, 20),
                        $number('self_booking.otp.max_per_ip_hour', 1, 100),
                    ])
                    ->columns(2),

                $this->otpChannelsSection(),

                Section::make(__('filament.system_settings.section.otp_alarm'))
                    ->description(__('filament.system_settings.section.otp_alarm_hint'))
                    ->schema([
                        $toggle('otp_alarm.enabled'),
                        $text('otp_alarm.emails')
                            ->helperText(__('filament.system_settings.hints.otp_alarm.emails'))
                            ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                                foreach (OtpAlarmMonitor::split((string) $value) as $email) {
                                    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                                        $fail(__('filament.system_settings.bad_email', ['email' => $email]));
                                    }
                                }
                            }),
                        $text('otp_alarm.whatsapp_numbers')
                            ->helperText(__('filament.system_settings.hints.otp_alarm.whatsapp_numbers'))
                            ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                                foreach (OtpAlarmMonitor::split((string) $value) as $number) {
                                    try {
                                        PhoneNumber::parse($number);
                                    } catch (InvalidArgumentException) {
                                        $fail(__('filament.system_settings.bad_phone', ['phone' => $number]));
                                    }
                                }
                            }),
                        $number('otp_alarm.min_codes', 2, 50),
                        $number('otp_alarm.min_phones', 1, 20),
                        $number('otp_alarm.window_minutes', 15, 240),
                        $number('otp_alarm.grace_minutes', 1, 15),
                    ])
                    ->columns(2),

                Section::make(__('filament.system_settings.section.no_show_block'))
                    ->description(__('filament.system_settings.section.no_show_block_hint'))
                    ->schema([
                        $number('self_booking.reliability.ban_points', 1, 20),
                        $number('self_booking.reliability.ban_window_days', 7, 180),
                        $number('self_booking.reliability.late_cancel_hours', 1, 48),
                    ])
                    ->columns(3),

                Section::make(__('filament.system_settings.section.queue'))
                    ->schema([
                        $toggle('tracking.show_estimate'),
                        $number('turn_alert.first_patients_lead_minutes', 0, 120),
                        $number('waiting_list.max_per_day', 1, 100),
                    ])
                    ->columns(2),

                Section::make(__('filament.system_settings.section.reports'))
                    ->schema([
                        $toggle('reports.morning_whatsapp'),
                        TimePicker::make('reports.send_at')
                            ->label(__('filament.system_settings.fields.reports.send_at'))
                            ->helperText(__('filament.system_settings.hints.reports.send_at'))
                            ->seconds(false)
                            ->format('H:i')
                            ->rule('date_format:H:i')
                            ->validationMessages(['date_format' => __('filament.system_settings.time_format')])
                            ->required(),
                    ])
                    ->columns(2),

                Section::make(__('filament.system_settings.section.site'))
                    ->description(__('filament.system_settings.section.site_hint'))
                    ->schema([
                        $text('site.whatsapp')->tel(),
                        $text('site.phone')->tel(),
                        $text('site.email')->email(),
                        $text('site.social.facebook')->url(),
                        $text('site.social.instagram')->url(),
                        $text('site.social.linkedin')->url(),
                        $toggle('site.show_login'),
                    ])
                    ->columns(2),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->guardOtpChannels($this->form->getState());

        /** @var User|null $user */
        $user = Auth::user();

        $settings = $this->settings();

        // Only what changed is stored: an untouched field keeps following
        // .env, instead of freezing today's value into the database.
        foreach (array_keys(SystemSettings::DEFINITIONS) as $key) {
            $submitted = Arr::get($state, $key);

            if ($this->normalise($submitted) !== $this->normalise($settings->value($key))) {
                $settings->set($key, $submitted, $user);
            }
        }

        $this->form->fill($settings->formState());

        Notification::make()->success()->title(__('filament.system_settings.saved'))->send();
    }

    /**
     * The "OTP / Activation code" section: which channels may carry a code,
     * the one patients see, the fallback, a test send, and how the last week
     * went.
     */
    private function otpChannelsSection(): Section
    {
        $sms = OtpChannelResolver::SMS_ENABLED;
        $whatsapp = OtpChannelResolver::WHATSAPP_ENABLED;
        $both = fn (Get $get): bool => (bool) $get($sms) && (bool) $get($whatsapp);

        // A fallback toggle that is greyed out but still drawn "on" reads as
        // a fallback that will happen. Off as soon as it cannot apply; the
        // save turns it off the same way (guardOtpChannels).
        $fallbackOffUnlessBoth = function (Get $get, Set $set) use ($both): void {
            if (! $both($get)) {
                $set(OtpChannelResolver::FALLBACK, false);
            }
        };

        return Section::make(__('filament.system_settings.section.otp_channels'))
            ->key('otp_channels')
            ->description(__('filament.system_settings.section.otp_channels_hint'))
            ->afterHeader([
                Action::make('sendTestOtp')
                    ->label(__('filament.system_settings.otp_test.button'))
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->modalHeading(__('filament.system_settings.otp_test.heading'))
                    ->modalSubmitActionLabel(__('filament.system_settings.otp_test.send'))
                    ->schema([
                        TextInput::make('phone')
                            ->label(__('filament.system_settings.otp_test.phone'))
                            ->tel()
                            ->required()
                            ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                                if (PhoneNumber::tryParse((string) $value) === null) {
                                    $fail(__('filament.system_settings.bad_phone', ['phone' => $value]));
                                }
                            }),
                        Radio::make('channel')
                            ->label(__('filament.system_settings.otp_test.channel'))
                            ->options($this->channelOptions())
                            ->default(fn (): string => app(OtpChannelResolver::class)->active()->value)
                            ->required(),
                    ])
                    ->action(fn (array $data) => $this->sendTestOtp($data)),
            ])
            ->schema([
                Callout::make(__('filament.system_settings.otp_override.heading'))
                    ->key('otp_override')
                    ->description(__('filament.system_settings.otp_override.body'))
                    ->warning()
                    ->visible(fn (): bool => app(OtpChannelResolver::class)->smsAlarmOverride())
                    ->actions([
                        Action::make('smsWorksAgain')
                            ->label(__('filament.system_settings.otp_override.close'))
                            ->requiresConfirmation()
                            ->action(fn () => $this->closeSmsAlarm()),
                    ])
                    ->columnSpanFull(),
                Toggle::make($sms)
                    ->label(__("filament.system_settings.fields.{$sms}"))
                    ->rule(fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get, $whatsapp): void {
                        if (! $value && ! $get($whatsapp)) {
                            $fail(__('filament.system_settings.otp_none_enabled'));
                        }
                    })
                    ->live()
                    ->afterStateUpdated($fallbackOffUnlessBoth),
                Toggle::make($whatsapp)
                    ->label(__("filament.system_settings.fields.{$whatsapp}"))
                    ->helperText(__("filament.system_settings.hints.{$whatsapp}"))
                    ->live()
                    ->afterStateUpdated($fallbackOffUnlessBoth),
                Radio::make(OtpChannelResolver::ACTIVE)
                    ->label(__('filament.system_settings.fields.'.OtpChannelResolver::ACTIVE))
                    ->helperText(__('filament.system_settings.hints.'.OtpChannelResolver::ACTIVE))
                    ->options($this->channelOptions())
                    ->disableOptionWhen(fn (string $value, Get $get): bool => ! $get($value === OtpChannel::SMS->value ? $sms : $whatsapp))
                    ->validationMessages(['in' => __('filament.system_settings.otp_active_disabled')])
                    ->required()
                    ->inline(),
                Toggle::make(OtpChannelResolver::FALLBACK)
                    ->label(__('filament.system_settings.fields.'.OtpChannelResolver::FALLBACK))
                    ->helperText(__('filament.system_settings.hints.'.OtpChannelResolver::FALLBACK))
                    ->formatStateUsing(fn (mixed $state, Get $get): bool => (bool) $state && $both($get))
                    ->disabled(fn (Get $get): bool => ! $both($get)),
                View::make('filament.admin.otp-channel-status')
                    ->viewData(fn (): array => [
                        'stats' => app(OtpSendReport::class)->lastDays(7),
                        'changes' => app(OtpSendReport::class)->recentChanges(),
                    ])
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    /** @return array<string, string> */
    private function channelOptions(): array
    {
        return collect(OtpChannel::cases())
            ->mapWithKeys(fn (OtpChannel $channel): array => [$channel->value => $channel->label()])
            ->all();
    }

    /**
     * The rules a save must keep. At least one channel stays on. The active
     * channel must be one that is on: turning the active one off means
     * picking the other in the same save. The fallback needs both, and is
     * turned off with either.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function guardOtpChannels(array $state): array
    {
        $sms = (bool) Arr::get($state, OtpChannelResolver::SMS_ENABLED);
        $whatsapp = (bool) Arr::get($state, OtpChannelResolver::WHATSAPP_ENABLED);
        $active = OtpChannel::tryFrom((string) Arr::get($state, OtpChannelResolver::ACTIVE));

        if (! $sms && ! $whatsapp) {
            throw ValidationException::withMessages([
                'data.'.OtpChannelResolver::SMS_ENABLED => __('filament.system_settings.otp_none_enabled'),
            ]);
        }

        $on = $active === OtpChannel::SMS ? $sms : ($active === OtpChannel::WHATSAPP && $whatsapp);

        if (! $on) {
            throw ValidationException::withMessages([
                'data.'.OtpChannelResolver::ACTIVE => __('filament.system_settings.otp_active_disabled'),
            ]);
        }

        // A disabled toggle is not submitted at all.
        Arr::set($state, OtpChannelResolver::FALLBACK, $sms && $whatsapp && (bool) Arr::get($state, OtpChannelResolver::FALLBACK));

        return $state;
    }

    /**
     * Only reached through the action, after its form is validated: not a
     * public Livewire method a request could call with anything.
     *
     * @param  array{phone: string, channel: string}  $data
     */
    private function sendTestOtp(array $data): void
    {
        /** @var User $user */
        $user = Auth::user();

        if (! RateLimiter::attempt('otp-test:'.$user->id, 5, fn () => true, 60)) {
            Notification::make()->danger()->title(__('filament.system_settings.otp_test.too_many'))->send();

            return;
        }

        $channel = OtpChannel::from($data['channel']);
        $phone = PhoneNumber::parse($data['phone'])->e164;

        $attempt = app(OtpDispatcher::class)->sendTest($channel, $phone);

        if ($attempt->status === OtpSendAttempt::SENT) {
            Notification::make()->success()
                ->title(__('filament.system_settings.otp_test.sent', ['channel' => $channel->label()]))
                ->body($attempt->provider_message_id)
                ->send();

            return;
        }

        Notification::make()->danger()->persistent()
            ->title(__('filament.system_settings.otp_test.failed', ['channel' => $channel->label()]))
            ->body(trim(($attempt->error_code ? '['.$attempt->error_code.'] ' : '').$attempt->error))
            ->send();
    }

    /** "SMS works again": ends the alarm, so codes follow the active channel. */
    private function closeSmsAlarm(): void
    {
        $alarm = OtpAlarm::currentFor(OtpChannel::SMS);

        if ($alarm !== null) {
            /** @var User $user */
            $user = Auth::user();

            app(OtpAlarmMonitor::class)->close($alarm, by: $user);
        }

        Notification::make()->success()->title(__('filament.system_settings.otp_override.closed'))->send();
    }

    private function normalise(mixed $value): mixed
    {
        return match (true) {
            $value === null, $value === '' => null,
            is_bool($value) => $value,
            default => (string) $value,
        };
    }

    private function settings(): SystemSettings
    {
        return app(SystemSettings::class);
    }
}
