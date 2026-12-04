<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_password_screen_can_be_rendered(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/confirm-password');

        $response->assertStatus(200);
    }

    public function test_password_can_be_confirmed(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/confirm-password', [
            'password' => 'password',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();
    }

    public function test_password_is_not_confirmed_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/confirm-password', [
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors();
    }

    public function test_password_confirmation_validates_against_current_user_when_email_is_null(): void
    {
        User::factory()->create([
            'username' => 'first.null.email',
            'email' => null,
            'password' => 'first-user-secret',
        ]);

        $secondUser = User::factory()->create([
            'username' => 'second.null.email',
            'email' => null,
            'password' => 'second-user-secret',
        ]);

        $this->actingAs($secondUser)
            ->post('/confirm-password', ['password' => 'first-user-secret'])
            ->assertSessionHasErrors(['password']);

        $this->actingAs($secondUser)
            ->post('/confirm-password', ['password' => 'second-user-secret'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }
}
