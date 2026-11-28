<?php

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Volt\Volt;

test('auth and profile endpoints reject quoted CRLF email injection payloads', function () {
    $payload = "\"evil\r\nBcc: victim@example.test\"@example.test";

    Volt::test('pages.auth.register')
        ->set('name', 'Attacker')
        ->set('email', $payload)
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('register')
        ->assertHasErrors(['email']);

    Volt::test('pages.auth.forgot-password')
        ->set('email', $payload)
        ->call('sendPasswordResetLink')
        ->assertHasErrors(['email']);

    Volt::test('pages.auth.reset-password', ['token' => 'fake-token'])
        ->set('email', $payload)
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('resetPassword')
        ->assertHasErrors(['email']);

    Volt::test('pages.auth.login')
        ->set('form.email', $payload)
        ->set('form.password', 'password')
        ->call('login')
        ->assertHasErrors(['form.email']);

    $user = User::factory()->create();
    $this->actingAs($user);

    Volt::test('profile.update-profile-information-form')
        ->set('name', 'Updated Name')
        ->set('email', $payload)
        ->call('updateProfileInformation')
        ->assertHasErrors(['email']);

    $this->postJson(route('api.v1.auth.register'), [
        'name' => 'Attacker',
        'email' => $payload,
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email']);

    $this->postJson(route('api.v1.auth.forgot-password'), [
        'email' => $payload,
    ])->assertUnprocessable()->assertJsonValidationErrors(['email']);

    $this->postJson(route('api.v1.auth.login'), [
        'email' => $payload,
        'password' => 'password',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email']);
});

test('livewire forgot password returns generic response without email enumeration and rate limits repeated requests', function () {
    Notification::fake();
    RateLimiter::clear('forgot-password|unknown@example.test|127.0.0.1');

    Volt::test('pages.auth.forgot-password')
        ->set('email', 'unknown@example.test')
        ->call('sendPasswordResetLink')
        ->assertHasNoErrors('email');

    Notification::assertNothingSent();

    for ($i = 0; $i < 4; $i++) {
        Volt::test('pages.auth.forgot-password')
            ->set('email', 'unknown@example.test')
            ->call('sendPasswordResetLink')
            ->assertHasNoErrors('email');
    }

    Volt::test('pages.auth.forgot-password')
        ->set('email', 'unknown@example.test')
        ->call('sendPasswordResetLink')
        ->assertHasErrors(['email']);
});

test('livewire register enforces rate limiting and honeypot protection', function () {
    Notification::fake();
    config()->set('security.rate_limit.attempt_limit', 1);
    config()->set('security.rate_limit.attempt_decay', 60);

    Volt::test('pages.auth.register')
        ->set('name', 'First User')
        ->set('email', 'first@example.test')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('register')
        ->assertHasNoErrors()
        ->assertRedirect(route('login', absolute: false));

    Volt::test('pages.auth.register')
        ->set('name', 'Second User')
        ->set('email', 'second@example.test')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('register')
        ->assertHasErrors(['email']);

    expect(User::query()->where('email', 'second@example.test')->exists())->toBeFalse();
});

test('livewire register rejects filled honeypot field and reset/confirm password enforce throttling', function () {
    Volt::test('pages.auth.register')
        ->set('name', 'Bot User')
        ->set('email', 'bot@example.test')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->set('middle_name', 'bot-filled')
        ->call('register')
        ->assertHasErrors(['email']);

    expect(User::query()->where('email', 'bot@example.test')->exists())->toBeFalse();

    $user = User::factory()->create();

    for ($i = 0; $i < 5; $i++) {
        Volt::test('pages.auth.reset-password', ['token' => 'invalid-token'])
            ->set('email', $user->email)
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('resetPassword')
            ->assertHasErrors(['email']);
    }

    $throttledReset = Volt::test('pages.auth.reset-password', ['token' => 'invalid-token'])
        ->set('email', $user->email)
        ->set('password', 'new-password')
        ->set('password_confirmation', 'new-password')
        ->call('resetPassword')
        ->assertHasErrors(['email']);

    expect($throttledReset->errors()->first('email'))->toContain('Too many');

    $this->actingAs($user);

    for ($i = 0; $i < 5; $i++) {
        Volt::test('pages.auth.confirm-password')
            ->set('password', 'wrong-password')
            ->call('confirmPassword')
            ->assertHasErrors(['password']);
    }

    Volt::test('pages.auth.confirm-password')
        ->set('password', 'wrong-password')
        ->call('confirmPassword')
        ->assertHasErrors(['password']);
});
