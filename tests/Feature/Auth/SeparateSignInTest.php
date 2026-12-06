<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The admin panel, the doctor panel and the clinic app each sign in on their
 * own guard. One browser can be in all three, being signed in to one area
 * never reads as "forbidden" on another, and signing out ends that area only.
 */
class SeparateSignInTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClinic();
        $this->admin = User::factory()->superAdmin()->create();
    }

    private function adminPath(): string
    {
        return '/'.config('clinic.panel.path');
    }

    private function doctorPath(): string
    {
        return '/'.config('clinic.doctor_panel.path');
    }

    /** The session key a guard keeps its user under. */
    private function sessionKey(string $guard): string
    {
        /** @var SessionGuard $sessionGuard */
        $sessionGuard = Auth::guard($guard);

        return $sessionGuard->getName();
    }

    public function test_an_admin_session_asks_for_the_doctor_login_instead_of_forbidding(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get($this->doctorPath())
            ->assertRedirect($this->doctorPath().'/login');
    }

    public function test_a_doctor_session_asks_for_the_admin_login(): void
    {
        $this->actingAs($this->owner, 'doctor')
            ->get($this->adminPath())
            ->assertRedirect($this->adminPath().'/login');
    }

    public function test_a_clinic_app_session_opens_neither_panel(): void
    {
        $this->actingAs($this->owner, 'web');

        $this->get($this->doctorPath())->assertRedirect($this->doctorPath().'/login');
        $this->get($this->adminPath())->assertRedirect($this->adminPath().'/login');
    }

    public function test_one_browser_holds_both_panels_at_once(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->actingAs($this->owner, 'doctor');

        $this->get($this->doctorPath())->assertOk();
        $this->get($this->adminPath())->assertOk();
    }

    public function test_signing_out_of_the_doctor_panel_keeps_the_admin_signed_in(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->actingAs($this->owner, 'doctor')
            ->withSession([$this->sessionKey('admin') => $this->admin->id])
            ->post($this->doctorPath().'/logout')
            ->assertRedirect()
            ->assertSessionHas($this->sessionKey('admin'), $this->admin->id);

        $this->assertGuest('doctor');
        $this->assertAuthenticatedAs($this->admin, 'admin');
    }

    public function test_signing_out_of_the_admin_panel_keeps_the_doctor_signed_in(): void
    {
        $this->actingAs($this->owner, 'doctor')
            ->actingAs($this->admin, 'admin')
            ->withSession([$this->sessionKey('doctor') => $this->owner->id])
            ->post($this->adminPath().'/logout')
            ->assertRedirect()
            ->assertSessionHas($this->sessionKey('doctor'), $this->owner->id);

        $this->assertGuest('admin');
        $this->assertAuthenticatedAs($this->owner, 'doctor');
    }

    public function test_signing_out_of_the_clinic_app_keeps_the_panels_signed_in(): void
    {
        $this->actingAs($this->owner, 'doctor')
            ->actingAs($this->owner, 'web')
            ->withSession([
                $this->sessionKey('doctor') => $this->owner->id,
                'app.branch_id' => $this->clinic->firstBranch()->id,
            ])
            ->post(route('app.logout'))
            ->assertRedirect(route('app.login'))
            ->assertSessionHas($this->sessionKey('doctor'), $this->owner->id)
            ->assertSessionMissing('app.branch_id');

        $this->assertGuest('web');
        $this->assertAuthenticatedAs($this->owner, 'doctor');
    }
}
