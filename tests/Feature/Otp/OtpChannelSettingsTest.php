<?php

namespace Tests\Feature\Otp;

use App\Enums\OtpChannel;
use App\Enums\UserRole;
use App\Filament\Admin\Pages\SystemSettingsPage;
use App\Models\Clinic;
use App\Models\OtpAlarm;
use App\Models\OtpSendAttempt;
use App\Models\SystemSettingChange;
use App\Models\User;
use App\Services\Messaging\MessageSender;
use App\Services\Messaging\Otp\OtpChannelResolver;
use App\Services\Messaging\Otp\OtpSendReport;
use App\Services\Messaging\OtpSender;
use App\Services\Settings\SystemSettings;
use App\Services\V1\Patients\PhoneVerificationService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use Tests\Support\RecordingMessageSender;
use Tests\Support\RecordingOtpSender;
use Tests\TestCase;

/**
 * The super admin's "OTP / Activation code" section on the system settings
 * page.
 */
class OtpChannelSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const SMS = OtpChannelResolver::SMS_ENABLED;

    private const WHATSAPP = OtpChannelResolver::WHATSAPP_ENABLED;

    private const ACTIVE = OtpChannelResolver::ACTIVE;

    private const FALLBACK = OtpChannelResolver::FALLBACK;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00'));

        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->superAdmin()->create();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_starts_as_sms_only(): void
    {
        Livewire::test(SystemSettingsPage::class)
            ->assertOk()
            ->assertSchemaStateSet([
                self::SMS => true,
                self::WHATSAPP => false,
                self::ACTIVE => 'sms',
                self::FALLBACK => false,
            ]);
    }

    public function test_the_admin_switches_to_whatsapp_and_the_next_code_goes_there(): void
    {
        $sms = new RecordingOtpSender;
        $this->app->instance(OtpSender::class, $sms);
        $clinic = Clinic::factory()->create();

        // Read once, so the settings are cached before the switch.
        $this->assertSame(OtpChannel::SMS, app(OtpChannelResolver::class)->channel());

        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => true, self::ACTIVE => 'whatsapp', self::FALLBACK => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(OtpChannel::WHATSAPP, app(OtpChannelResolver::class)->channel());
        $this->assertTrue(app(OtpChannelResolver::class)->fallbackEnabled());

        $verification = app(PhoneVerificationService::class)->request($clinic, '01012225521');

        $this->assertSame(OtpChannel::WHATSAPP, $verification->fresh()->channel);
        $this->assertSame([], $sms->sent);
    }

    public function test_every_change_is_logged_with_who_and_the_old_and_new_value(): void
    {
        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => true, self::ACTIVE => 'whatsapp'])
            ->call('save')
            ->assertHasNoFormErrors();

        // Read through the model: MySQL compares a JSON column with a
        // string as a JSON string, so `old_value = 'false'` never matches
        // the boolean false stored there.
        $whatsapp = SystemSettingChange::where('key', self::WHATSAPP)->sole();
        $this->assertFalse($whatsapp->old_value);
        $this->assertTrue($whatsapp->new_value);
        $this->assertSame($this->admin->id, $whatsapp->user_id);

        $active = SystemSettingChange::where('key', self::ACTIVE)->sole();
        $this->assertSame('sms', $active->old_value);
        $this->assertSame('whatsapp', $active->new_value);
        $this->assertSame($this->admin->id, $active->user_id);

        // Untouched settings are not logged.
        $this->assertDatabaseMissing('system_setting_changes', ['key' => self::SMS]);
    }

    public function test_saving_a_value_unchanged_is_not_logged(): void
    {
        app(SystemSettings::class)->set(self::SMS, true, $this->admin);
        app(SystemSettings::class)->set(self::ACTIVE, 'sms', $this->admin);

        $this->assertDatabaseCount('system_setting_changes', 0);

        app(SystemSettings::class)->set(self::ACTIVE, 'whatsapp', $this->admin);

        $this->assertDatabaseCount('system_setting_changes', 1);
    }

    public function test_both_channels_cannot_be_switched_off(): void
    {
        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::SMS => false, self::WHATSAPP => false])
            ->call('save')
            ->assertHasErrors(['data.'.self::SMS]);

        $this->assertTrue(app(OtpChannelResolver::class)->enabled(OtpChannel::SMS));
        $this->assertDatabaseCount('system_setting_changes', 0);
    }

    public function test_switching_off_the_active_channel_needs_the_other_one_picked(): void
    {
        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => true, self::SMS => false, self::ACTIVE => 'sms'])
            ->call('save')
            ->assertHasErrors(['data.'.self::ACTIVE]);

        $this->assertTrue(app(OtpChannelResolver::class)->enabled(OtpChannel::SMS));

        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => true, self::SMS => false, self::ACTIVE => 'whatsapp'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(app(OtpChannelResolver::class)->enabled(OtpChannel::SMS));
        $this->assertSame(OtpChannel::WHATSAPP, app(OtpChannelResolver::class)->channel());
    }

    public function test_the_fallback_goes_off_with_either_channel(): void
    {
        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => true, self::FALLBACK => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue(app(OtpChannelResolver::class)->fallbackEnabled());

        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(app(OtpChannelResolver::class)->fallbackEnabled());
        $this->assertFalse((bool) config('clinic.'.self::FALLBACK));
    }

    public function test_the_fallback_toggle_is_shown_off_as_soon_as_it_cannot_apply(): void
    {
        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => true, self::FALLBACK => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $page = Livewire::test(SystemSettingsPage::class)->assertFormSet([self::FALLBACK => true]);

        // Turning a channel off turns the greyed-out toggle off with it,
        // before any save.
        $page->fillForm([self::WHATSAPP => false])->assertFormSet([self::FALLBACK => false]);

        // Stored on with one channel off (by .env, say): drawn off.
        app(SystemSettings::class)->set(self::WHATSAPP, false);
        app(SystemSettings::class)->set(self::FALLBACK, true);

        Livewire::test(SystemSettingsPage::class)->assertFormSet([self::FALLBACK => false]);
    }

    public function test_the_change_list_shows_names_not_stored_values(): void
    {
        Livewire::test(SystemSettingsPage::class)
            ->fillForm([self::WHATSAPP => true, self::ACTIVE => 'whatsapp'])
            ->call('save')
            ->assertHasNoFormErrors();

        $html = view('filament.admin.otp-channel-status', [
            'stats' => app(OtpSendReport::class)->lastDays(7),
            'changes' => app(OtpSendReport::class)->recentChanges(),
        ])->render();

        $this->assertStringContainsString(e(OtpChannel::SMS->label()).'</b>', $html);
        $this->assertStringContainsString(e(OtpChannel::WHATSAPP->label()).'</b>', $html);
        $this->assertStringContainsString(e(__('filament.system_settings.otp_stats.off')).'</b>', $html);
        $this->assertStringContainsString(e(__('filament.system_settings.otp_stats.on')).'</b>', $html);
        $this->assertStringNotContainsString('<b>sms</b>', $html);
        $this->assertStringNotContainsString('✓', $html);
    }

    public function test_only_a_super_admin_can_edit(): void
    {
        foreach ([UserRole::CLINIC] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));

            $this->assertFalse(SystemSettingsPage::canAccess());
        }

        // A clinic account opening the page, or posting a save to it.
        Livewire::test(SystemSettingsPage::class)->assertForbidden();

        $this->assertFalse(app(OtpChannelResolver::class)->enabled(OtpChannel::WHATSAPP));
    }

    public function test_a_test_code_is_sent_on_the_chosen_channel_and_the_result_shown(): void
    {
        config([
            'clinic.messaging.driver' => 'cloud_api',
            'services.whatsapp.token' => 't',
            'services.whatsapp.phone_number_id' => 'PHONE_ID',
            'services.whatsapp.api_version' => 'v25.0',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST']]])]);

        Livewire::test(SystemSettingsPage::class)
            ->callAction(TestAction::make('sendTestOtp')->schemaComponent('otp_channels'), [
                'phone' => '01012225521',
                'channel' => 'whatsapp',
            ])
            ->assertHasNoFormErrors()
            ->assertNotified(__('filament.system_settings.otp_test.sent', ['channel' => OtpChannel::WHATSAPP->label()]));

        Http::assertSent(fn ($request): bool => $request['to'] === '201012225521'
            && $request['template']['name'] === 'activation_verification');

        $this->assertDatabaseHas('otp_send_attempts', [
            'channel' => 'whatsapp', 'status' => 'sent', 'is_test' => true, 'provider_message_id' => 'wamid.TEST',
        ]);
        // Test sends stay out of the patient numbers and store no code.
        $this->assertDatabaseCount('phone_verifications', 0);
    }

    public function test_a_test_code_by_sms_goes_through_the_sms_driver(): void
    {
        $sms = new RecordingOtpSender;
        $this->app->instance(OtpSender::class, $sms);

        Livewire::test(SystemSettingsPage::class)
            ->callAction(TestAction::make('sendTestOtp')->schemaComponent('otp_channels'), [
                'phone' => '01012225521',
                'channel' => 'sms',
            ])
            ->assertNotified(__('filament.system_settings.otp_test.sent', ['channel' => OtpChannel::SMS->label()]));

        $this->assertSame('+201012225521', $sms->sent[0]['phone']);
        $this->assertDatabaseHas('otp_send_attempts', ['channel' => 'sms', 'status' => 'sent', 'is_test' => true]);
    }

    public function test_a_failed_test_code_shows_metas_error(): void
    {
        config([
            'clinic.messaging.driver' => 'cloud_api',
            'services.whatsapp.token' => 't',
            'services.whatsapp.phone_number_id' => 'PHONE_ID',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Template name does not exist', 'code' => 132001]], 400)]);

        Livewire::test(SystemSettingsPage::class)
            ->callAction(TestAction::make('sendTestOtp')->schemaComponent('otp_channels'), [
                'phone' => '01012225521',
                'channel' => 'whatsapp',
            ])
            ->assertNotified(__('filament.system_settings.otp_test.failed', ['channel' => OtpChannel::WHATSAPP->label()]));

        $this->assertDatabaseHas('otp_send_attempts', ['status' => 'failed', 'error_code' => '132001', 'is_test' => true]);
    }

    public function test_the_page_shows_the_sms_alarm_override_and_closes_it(): void
    {
        Mail::fake();
        $this->app->instance(MessageSender::class, new RecordingMessageSender);
        config(['clinic.'.self::WHATSAPP => true]);

        $alarm = OtpAlarm::create([
            'channel' => OtpChannel::SMS, 'started_at' => Carbon::now()->subHour(),
            'codes' => 5, 'phones' => 3, 'refused' => 0,
        ]);

        Livewire::test(SystemSettingsPage::class)
            ->assertSee(__('filament.system_settings.otp_override.heading'))
            ->callAction(TestAction::make('smsWorksAgain')->schemaComponent('otp_channels.otp_override'))
            ->assertNotified(__('filament.system_settings.otp_override.closed'));

        $this->assertNotNull($alarm->fresh()->ended_at);
        $this->assertSame($this->admin->id, $alarm->fresh()->closed_by);
        $this->assertSame(OtpChannel::SMS, app(OtpChannelResolver::class)->channel());
    }

    public function test_the_page_methods_behind_the_actions_cannot_be_called_directly(): void
    {
        foreach (['sendTestOtp', 'closeSmsAlarm'] as $method) {
            try {
                Livewire::test(SystemSettingsPage::class)->call($method, ['channel' => 'email', 'phone' => 'x']);
                $this->fail("[{$method}] is callable from the browser.");
            } catch (MethodNotFoundException) {
            }
        }

        $this->assertDatabaseCount('otp_send_attempts', 0);
    }

    public function test_the_last_seven_days_are_counted_per_channel(): void
    {
        $row = ['phone' => '+201012225521'];
        OtpSendAttempt::create($row + ['channel' => 'whatsapp', 'status' => 'delivered']);
        OtpSendAttempt::create($row + ['channel' => 'whatsapp', 'status' => 'failed']);
        OtpSendAttempt::create($row + ['channel' => 'sms', 'status' => 'sent', 'fallback_used' => true]);
        // A fallback that failed too: counted as failed, not as a fallback.
        OtpSendAttempt::create($row + ['channel' => 'whatsapp', 'status' => 'failed', 'fallback_used' => true]);
        OtpSendAttempt::create($row + ['channel' => 'sms', 'status' => 'sent', 'is_test' => true]);
        $old = OtpSendAttempt::create($row + ['channel' => 'sms', 'status' => 'sent']);
        $old->forceFill(['created_at' => Carbon::now()->subDays(8)])->save();

        $html = Livewire::test(SystemSettingsPage::class)->html();

        $this->assertMatchesRegularExpression('/data-otp-stats="whatsapp">.*?<td[^>]*>1<\/td>\s*<td[^>]*>2<\/td>\s*<td[^>]*>0<\/td>/s', $html);
        $this->assertMatchesRegularExpression('/data-otp-stats="sms">.*?<td[^>]*>1<\/td>\s*<td[^>]*>0<\/td>\s*<td[^>]*>1<\/td>/s', $html);
    }
}
