<?php

namespace Tests\Feature\Otp;

use App\Enums\OtpChannel;
use App\Mail\OtpAlarmMail;
use App\Models\Clinic;
use App\Models\OtpAlarm;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Services\Messaging\MessageSender;
use App\Services\Messaging\Otp\OtpChannelResolver;
use App\Services\Messaging\OtpAlarmMonitor;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Support\RecordingMessageSender;
use Tests\TestCase;

/**
 * Which channel the next code goes on: the admin's pick, the switches, the
 * fallback, and WhatsApp while the alarm says SMS is down.
 */
class OtpChannelResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->app->instance(MessageSender::class, new RecordingMessageSender);

        $this->channels(active: 'sms', sms: true, whatsapp: false, fallback: false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_out_of_the_box_it_is_sms_only(): void
    {
        // The file's own defaults, as a fresh install reads them.
        $defaults = (require base_path('config/clinic.php'))['self_booking']['otp'];

        $this->assertSame([
            'active' => 'sms',
            'sms_enabled' => true,
            'whatsapp_enabled' => false,
            'fallback' => false,
        ], $defaults['channels']);
        $this->assertSame('activation_verification', $defaults['whatsapp_template']);
        $this->assertSame(10, $defaults['ttl_minutes']);

        $resolver = $this->resolver();
        $this->assertSame(OtpChannel::SMS, $resolver->channel());
        $this->assertFalse($resolver->enabled(OtpChannel::WHATSAPP));
        $this->assertNull($resolver->fallbackFor(OtpChannel::SMS));
    }

    public function test_the_active_channel_is_used(): void
    {
        $this->channels(active: 'whatsapp', sms: true, whatsapp: true, fallback: false);

        $this->assertSame(OtpChannel::WHATSAPP, $this->resolver()->channel());
    }

    public function test_an_active_channel_that_is_off_gives_way_to_the_other(): void
    {
        $this->channels(active: 'whatsapp', sms: true, whatsapp: false, fallback: false);

        $this->assertSame(OtpChannel::SMS, $this->resolver()->channel());
    }

    public function test_with_both_channels_off_it_is_sms(): void
    {
        $this->channels(active: 'whatsapp', sms: false, whatsapp: false, fallback: false);

        $this->assertSame(OtpChannel::SMS, $this->resolver()->channel());
    }

    public function test_a_whatsapp_alarm_mail_names_whatsapp_and_what_to_check(): void
    {
        $alarm = $this->openAlarm(OtpChannel::WHATSAPP);

        $mail = new OtpAlarmMail($alarm, recovered: false);
        $html = $mail->render();

        $this->assertStringContainsString(__('otp_alarm.mail.channel', ['channel' => 'واتساب'], 'ar'), $html);
        $this->assertStringContainsString('WhatsApp Manager', $html);
        $this->assertStringContainsString('واتساب', $mail->envelope()->subject);
    }

    public function test_a_whatsapp_alarm_names_its_channel_on_whatsapp(): void
    {
        $sender = new RecordingMessageSender;
        $this->app->instance(MessageSender::class, $sender);
        $this->seed(MessageTemplateSeeder::class);
        $this->alarmThresholds();
        config(['clinic.otp_alarm.whatsapp_numbers' => '01000000001']);

        $this->untypedCodes(Clinic::factory()->create(), OtpChannel::WHATSAPP, [10, 15, 20, 25, 30]);
        app(OtpAlarmMonitor::class)->check();

        $this->assertStringEndsWith('(على واتساب)', $sender->templates[0]['variables'][0]);
    }

    public function test_closing_by_hand_says_so_instead_of_claiming_a_code_was_typed(): void
    {
        $sender = new RecordingMessageSender;
        $this->app->instance(MessageSender::class, $sender);
        $this->seed(MessageTemplateSeeder::class);
        $this->alarmThresholds();
        config(['clinic.otp_alarm.whatsapp_numbers' => '01000000001']);
        $admin = User::factory()->superAdmin()->create(['name' => 'Mona']);

        $this->untypedCodes(Clinic::factory()->create(), OtpChannel::SMS, [10, 15, 20, 25, 30]);
        $alarm = app(OtpAlarmMonitor::class)->check();

        app(OtpAlarmMonitor::class)->close($alarm, by: $admin);

        Mail::assertSent(OtpAlarmMail::class, function (OtpAlarmMail $mail): bool {
            if (! $mail->recovered) {
                return false;
            }

            $html = $mail->render();

            return str_contains($html, 'أغلق Mona التنبيه')
                && ! str_contains($html, 'كتب عميل كود التأكيد')
                && str_contains($mail->envelope()->subject, 'يدويًا');
        });

        $last = end($sender->templates);
        $this->assertSame('otp_alarm_recovered', $last['template']);
        $this->assertStringEndsWith('(أغلقه المسؤول يدويًا)', $last['variables'][0]);
    }

    public function test_the_fallback_needs_the_switch_and_both_channels(): void
    {
        $this->channels(active: 'sms', sms: true, whatsapp: true, fallback: false);
        $this->assertNull($this->resolver()->fallbackFor(OtpChannel::SMS));

        $this->channels(active: 'sms', sms: true, whatsapp: true, fallback: true);
        $this->assertSame(OtpChannel::WHATSAPP, $this->resolver()->fallbackFor(OtpChannel::SMS));
        $this->assertSame(OtpChannel::SMS, $this->resolver()->fallbackFor(OtpChannel::WHATSAPP));

        $this->channels(active: 'sms', sms: true, whatsapp: false, fallback: true);
        $this->assertNull($this->resolver()->fallbackFor(OtpChannel::SMS));
    }

    public function test_an_open_sms_alarm_sends_codes_by_whatsapp_when_it_is_on(): void
    {
        $this->channels(active: 'sms', sms: true, whatsapp: true, fallback: false);
        $this->openAlarm(OtpChannel::SMS);

        $this->assertTrue($this->resolver()->smsAlarmOverride());
        $this->assertSame(OtpChannel::WHATSAPP, $this->resolver()->channel());
    }

    public function test_the_alarm_changes_nothing_with_whatsapp_off(): void
    {
        $this->openAlarm(OtpChannel::SMS);

        $this->assertFalse($this->resolver()->smsAlarmOverride());
        $this->assertSame(OtpChannel::SMS, $this->resolver()->channel());
    }

    public function test_a_whatsapp_alarm_is_not_an_sms_override(): void
    {
        $this->channels(active: 'whatsapp', sms: true, whatsapp: true, fallback: false);
        $this->openAlarm(OtpChannel::WHATSAPP);

        $this->assertFalse($this->resolver()->smsAlarmOverride());
    }

    public function test_whatsapp_codes_being_typed_do_not_close_an_sms_alarm(): void
    {
        $clinic = Clinic::factory()->create();
        $alarm = $this->openAlarm(OtpChannel::SMS);

        PhoneVerification::factory()->forPhone($clinic, '+201000000099')->create([
            'channel' => OtpChannel::WHATSAPP,
            'verified_at' => Carbon::now(),
        ]);

        $this->assertNotNull(app(OtpAlarmMonitor::class)->check());
        $this->assertNull($alarm->fresh()->ended_at);

        // "SMS works again" on the settings page.
        app(OtpAlarmMonitor::class)->close($alarm);
        $this->assertNotNull($alarm->fresh()->ended_at);
    }

    public function test_the_alarm_counts_each_channel_on_its_own(): void
    {
        config([
            'clinic.otp_alarm.enabled' => true,
            'clinic.otp_alarm.min_codes' => 5,
            'clinic.otp_alarm.min_phones' => 3,
            'clinic.otp_alarm.window_minutes' => 60,
            'clinic.otp_alarm.grace_minutes' => 5,
        ]);
        $clinic = Clinic::factory()->create();

        // WhatsApp codes are typed; SMS ones are not.
        PhoneVerification::factory()->forPhone($clinic, '+201000000090')->create([
            'channel' => OtpChannel::WHATSAPP, 'verified_at' => Carbon::now()->subMinutes(10),
        ]);

        foreach ([10, 15, 20, 25, 30] as $i => $ago) {
            $at = Carbon::now()->subMinutes($ago);
            PhoneVerification::factory()->forPhone($clinic, '+20100000000'.$i)->create([
                'channel' => OtpChannel::SMS, 'created_at' => $at, 'sent_at' => $at,
            ]);
        }

        $alarm = app(OtpAlarmMonitor::class)->check();

        $this->assertNotNull($alarm);
        $this->assertSame(OtpChannel::SMS, $alarm->channel);
    }

    public function test_closing_the_sms_alarm_by_hand_does_not_reopen_it_on_the_same_codes(): void
    {
        $this->alarmThresholds();
        $clinic = Clinic::factory()->create();
        $this->untypedCodes($clinic, OtpChannel::SMS, [10, 15, 20, 25, 30]);

        $alarm = app(OtpAlarmMonitor::class)->check();
        $this->assertNotNull($alarm);
        Mail::assertSentCount(1);

        Carbon::setTestNow(Carbon::now()->addMinute());
        app(OtpAlarmMonitor::class)->close($alarm);

        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->assertNull(app(OtpAlarmMonitor::class)->check());
        $this->assertSame(1, OtpAlarm::count());

        // New SMS codes nobody types still raise a new one.
        $this->untypedCodes($clinic, OtpChannel::SMS, [-30, -35, -40, -45, -50], '+20110000000');
        Carbon::setTestNow(Carbon::now()->addMinutes(56));

        $this->assertNotNull(app(OtpAlarmMonitor::class)->check());
        $this->assertSame(2, OtpAlarm::count());
    }

    public function test_whatsapp_is_watched_while_an_sms_alarm_is_open(): void
    {
        $this->alarmThresholds();
        $clinic = Clinic::factory()->create();
        $sms = $this->openAlarm(OtpChannel::SMS);

        $this->untypedCodes($clinic, OtpChannel::WHATSAPP, [10, 15, 20, 25, 30]);

        $this->assertTrue($sms->is(app(OtpAlarmMonitor::class)->check()));

        $whatsapp = OtpAlarm::currentFor(OtpChannel::WHATSAPP);
        $this->assertNotNull($whatsapp);
        $this->assertNull($sms->fresh()->ended_at);
    }

    public function test_sms_is_not_a_fallback_while_its_alarm_is_open(): void
    {
        $this->channels(active: 'sms', sms: true, whatsapp: true, fallback: true);
        $this->openAlarm(OtpChannel::SMS);

        $this->assertSame(OtpChannel::WHATSAPP, $this->resolver()->channel());
        $this->assertNull($this->resolver()->fallbackFor(OtpChannel::WHATSAPP));
        // WhatsApp is still a fallback from SMS: its own alarm is not open.
        $this->assertSame(OtpChannel::WHATSAPP, $this->resolver()->fallbackFor(OtpChannel::SMS));
    }

    private function alarmThresholds(): void
    {
        config([
            'clinic.otp_alarm.enabled' => true,
            'clinic.otp_alarm.min_codes' => 5,
            'clinic.otp_alarm.min_phones' => 3,
            'clinic.otp_alarm.window_minutes' => 60,
            'clinic.otp_alarm.grace_minutes' => 5,
            'clinic.otp_alarm.emails' => 'ops@elayadah.test',
        ]);
    }

    /** @param  list<int>  $minutesAgo  negative for minutes from now */
    private function untypedCodes(Clinic $clinic, OtpChannel $channel, array $minutesAgo, string $prefix = '+20100000000'): void
    {
        foreach ($minutesAgo as $i => $ago) {
            $at = Carbon::now()->subMinutes($ago);
            PhoneVerification::factory()->forPhone($clinic, $prefix.$i)->create([
                'channel' => $channel, 'created_at' => $at, 'updated_at' => $at, 'sent_at' => $at,
            ]);
        }
    }

    private function openAlarm(OtpChannel $channel): OtpAlarm
    {
        return OtpAlarm::create([
            'channel' => $channel,
            'started_at' => Carbon::now()->subHour(),
            'codes' => 5,
            'phones' => 3,
            'refused' => 0,
        ]);
    }

    private function channels(string $active, bool $sms, bool $whatsapp, bool $fallback): void
    {
        config([
            'clinic.self_booking.otp.channels.active' => $active,
            'clinic.self_booking.otp.channels.sms_enabled' => $sms,
            'clinic.self_booking.otp.channels.whatsapp_enabled' => $whatsapp,
            'clinic.self_booking.otp.channels.fallback' => $fallback,
        ]);
    }

    private function resolver(): OtpChannelResolver
    {
        return app(OtpChannelResolver::class);
    }
}
