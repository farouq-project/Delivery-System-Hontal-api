<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** A signed-in user (Hontal admins included) changes their own password */
class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'merchant_id' => null, 'password' => Hash::make('Old-Pass-2026')]);
    }

    public function test_the_password_changes_and_other_sessions_are_signed_out(): void
    {
        $admin = $this->admin();
        $other = $admin->createToken('laptop')->plainTextToken;
        $mine = $admin->createToken('this-browser')->plainTextToken;

        $this->withToken($mine)->postJson('/api/v1/auth/change-password', [
            'current_password' => 'Old-Pass-2026', 'new_password' => 'New-Secret-2027', 'new_password_confirmation' => 'New-Secret-2027',
        ])->assertOk()->assertJsonPath('other_sessions_signed_out', 1);

        $this->assertTrue(Hash::check('New-Secret-2027', $admin->fresh()->password));
        $this->assertSame(['this-browser'], $admin->fresh()->tokens()->pluck('name')->all());
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($mine)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_wrong_current_weak_unconfirmed_or_unchanged_passwords_are_refused(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('b')->plainTextToken;
        $try = fn (array $body) => $this->withToken($token)->postJson('/api/v1/auth/change-password', $body);

        $try(['current_password' => 'wrong', 'new_password' => 'New-Secret-2027', 'new_password_confirmation' => 'New-Secret-2027'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $try(['current_password' => 'Old-Pass-2026', 'new_password' => 'short1', 'new_password_confirmation' => 'short1'])
            ->assertStatus(422)->assertJsonValidationErrors('new_password');
        $try(['current_password' => 'Old-Pass-2026', 'new_password' => 'onlyletterslong', 'new_password_confirmation' => 'onlyletterslong'])
            ->assertStatus(422)->assertJsonValidationErrors('new_password');
        $try(['current_password' => 'Old-Pass-2026', 'new_password' => 'New-Secret-2027', 'new_password_confirmation' => 'Different-2027'])
            ->assertStatus(422)->assertJsonValidationErrors('new_password');
        $try(['current_password' => 'Old-Pass-2026', 'new_password' => 'Old-Pass-2026', 'new_password_confirmation' => 'Old-Pass-2026'])
            ->assertStatus(422)->assertJsonValidationErrors('new_password');
        $this->assertTrue(Hash::check('Old-Pass-2026', $admin->fresh()->password));
        $this->assertSame(1, $admin->fresh()->tokens()->count());
    }

    public function test_signed_out_users_cannot_change_a_password(): void
    {
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'x', 'new_password' => 'New-Secret-2027', 'new_password_confirmation' => 'New-Secret-2027'])
            ->assertUnauthorized();
    }
}
