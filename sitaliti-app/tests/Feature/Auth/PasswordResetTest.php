<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    public function test_self_service_password_reset_routes_are_disabled(): void
    {
        $this->get('/forgot-password')->assertStatus(404);
        $this->post('/forgot-password', ['email' => 'test@example.com'])->assertStatus(404);
        $this->get('/reset-password/fake-token')->assertStatus(404);
        $this->post('/reset-password', ['token' => 'fake-token'])->assertStatus(404);
    }
}
