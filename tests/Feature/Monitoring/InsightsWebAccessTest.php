<?php

namespace Tests\Feature\Monitoring;

use App\Auth\InsightsWebUsers;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

class InsightsWebAccessTest extends MonitoringTestCase
{
    public function test_both_panel_logins_require_an_allowed_account_and_its_password(): void
    {
        $allowed = $this->user();
        $other = $this->user('visitor@example.com');
        foreach (['admin', 'monitor'] as $id) {
            $panel = Filament::getPanel($id);
            Filament::setCurrentPanel($panel);
            $class = $panel->getLoginRouteAction();
            Livewire::test($class)->fillForm(['email' => $other->email, 'password' => 'secret'])
                ->call('authenticate')->assertHasErrors(['data.email']);
            $this->assertGuest('web');
            Livewire::test($class)->fillForm(['email' => $allowed->email, 'password' => 'incorrect'])
                ->call('authenticate')->assertHasErrors(['data.email']);
            $this->assertGuest('web');
            Livewire::test($class)->fillForm(['email' => $allowed->email, 'password' => 'secret'])
                ->call('authenticate')->assertHasNoErrors();
            $this->assertAuthenticatedAs($allowed, 'web');
            Auth::guard('web')->logout();
        }
    }

    public function test_removal_blocks_saved_sessions_and_remember_tokens_on_both_panels(): void
    {
        $user = $this->user();
        $user->setRememberToken('original-remember-token');
        $user->save();
        $guard = Auth::guard('web');
        $provider = $guard->getProvider();
        $this->assertTrue($provider->retrieveByToken($user->id, 'original-remember-token')->is($user));
        $this->assertTrue($provider->retrieveById($user->id)->is($user));
        $this->assertNull($provider->retrieveByToken($user->id, 'other-token'));
        config(['auth.insights_allowed_emails' => []]);
        $this->assertNull($provider->retrieveByToken($user->id, 'original-remember-token'));
        $this->assertNull($provider->retrieveById($user->id));
        foreach (['/admin/area-daily-sales' => '/admin/login', '/monitor/nodes' => '/monitor/login'] as $path => $login) {
            Auth::forgetGuards();
            $this->withSession([$guard->getName() => $user->getAuthIdentifier()])->get($path)->assertRedirect($login);
        }
        $this->assertSame('original-remember-token', $user->fresh()->getRememberToken());
    }

    public function test_the_email_rule_uses_exact_addresses_and_ignores_case_and_outer_whitespace(): void
    {
        config(['auth.insights_allowed_emails' => ['a@example.com','ops@example.com','*','*@example.com','invalid']]);
        $this->assertTrue(InsightsWebUsers::allows('  OpS@Example.com  '));
        foreach ([null, '', '*', '*@example.com', 'invalid', 'ops+test@example.com', 'ops@example.com.other', 'visitor@example.com'] as $email) {
            $this->assertFalse(InsightsWebUsers::allows($email));
        }
    }
}
