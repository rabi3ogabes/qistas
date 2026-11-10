<?php

use App\Http\Controllers\Api\V1\TokenController;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\ResetPasswordQueued;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

const RESET_NEUTRAL = 'If an account exists for that email, we have sent a password reset link.';

it('shows the forgot-password page', function () {
    $this->get('/forgot-password')->assertOk()->assertSee('name="email"', false);
});

it('answers a reset request for an unknown email exactly as for a known one', function () {
    Notification::fake();
    $known = User::factory()->create(['email' => 'known@example.com']);

    $a = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'known@example.com']);
    $b = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@example.com']);

    $a->assertRedirect('/forgot-password')->assertSessionHas('status', RESET_NEUTRAL)->assertSessionHasNoErrors();
    $b->assertRedirect('/forgot-password')->assertSessionHas('status', RESET_NEUTRAL)->assertSessionHasNoErrors();
    expect($b->getStatusCode())->toBe($a->getStatusCode());
    Notification::assertSentTimes(ResetPasswordQueued::class, 1);
    Notification::assertSentTo($known, ResetPasswordQueued::class);
});

it('gives API clients the same neutral answer for known and unknown emails', function () {
    Notification::fake();
    User::factory()->create(['email' => 'known@example.com']);

    $a = $this->postJson('/forgot-password', ['email' => 'known@example.com']);
    $b = $this->postJson('/forgot-password', ['email' => 'nobody@example.com']);

    expect($b->getStatusCode())->toBe($a->getStatusCode())->toBe(200)
        ->and($b->json())->toBe($a->json())
        ->and($a->json('message'))->toBe(RESET_NEUTRAL);
});

it('still validates the shape of the email', function () {
    $this->post('/forgot-password', ['email' => 'not-an-email'])->assertSessionHasErrors('email');
});

it('throttles reset requests from one address', function () {
    foreach (range(1, 5) as $i) {
        $this->post('/forgot-password', ['email' => "u{$i}@example.com"])->assertSessionHasNoErrors();
    }

    $this->post('/forgot-password', ['email' => 'u6@example.com'])->assertStatus(429);
});

it('sets a new password from a valid link and refuses weak ones', function () {
    $user = User::factory()->create();
    $token = Password::createToken($user);
    $payload = ['token' => $token, 'email' => $user->email];

    $this->post('/reset-password', $payload + ['password' => 'weak', 'password_confirmation' => 'weak'])
        ->assertSessionHasErrors('password');

    $this->post('/reset-password', $payload + ['password' => 'N3w!Passw0rd#1', 'password_confirmation' => 'N3w!Passw0rd#1'])
        ->assertRedirect(route('login'));

    expect(Hash::check('N3w!Passw0rd#1', $user->fresh()->password))->toBeTrue()
        ->and(AuditLog::where('action', 'password.reset')->where('user_id', $user->id)->count())->toBe(1);
});

it('refuses an invalid reset token', function () {
    $user = User::factory()->create();

    $this->post('/reset-password', [
        'token' => 'not-a-real-token', 'email' => $user->email,
        'password' => 'N3w!Passw0rd#1', 'password_confirmation' => 'N3w!Passw0rd#1',
    ])->assertSessionHasErrors('email');

    expect(Hash::check('N3w!Passw0rd#1', $user->fresh()->password))->toBeFalse();
});

/** The reset form as the browser posts it, for a link made for this person a moment ago. */
function resetWithLink(User $user, string $password = 'N3w!Passw0rd#1'): TestResponse
{
    return test()->post('/reset-password', [
        'token' => Password::createToken($user), 'email' => $user->email,
        'password' => $password, 'password_confirmation' => $password,
    ]);
}

it('marks the e-mail verified once its own reset link has been used', function () {
    $user = User::factory()->unverified()->create();
    expect($user->hasVerifiedEmail())->toBeFalse();

    resetWithLink($user)->assertRedirect(route('login'));

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('leaves the date of an e-mail that was already verified alone', function () {
    $user = User::factory()->create(['email_verified_at' => '2026-01-15 10:00:00']);

    resetWithLink($user)->assertRedirect(route('login'));

    expect($user->fresh()->email_verified_at->toDateTimeString())->toBe('2026-01-15 10:00:00');
});

it('verifies nothing and signs nobody out when the reset is refused', function () {
    $user = User::factory()->unverified()->create();
    $user->createToken('Pixel', ['app']);

    resetWithLink($user, 'weak')->assertSessionHasErrors('password');
    $this->post('/reset-password', [
        'token' => 'not-a-real-token', 'email' => $user->email,
        'password' => 'N3w!Passw0rd#1', 'password_confirmation' => 'N3w!Passw0rd#1',
    ])->assertSessionHasErrors('email');

    expect($user->fresh()->email_verified_at)->toBeNull()
        ->and($user->tokens()->count())->toBe(1)
        ->and(Hash::check('N3w!Passw0rd#1', $user->fresh()->password))->toBeFalse();
});

it('signs the person’s phones out after a reset, but not an access token made on purpose', function () {
    $user = User::factory()->create();
    $someoneElse = User::factory()->create();
    $user->createToken('Pixel', ['app']);
    $user->createToken('iPad', ['app']);
    $integration = $user->createToken('Accounting sync', [TokenController::ABILITY])->accessToken;
    $theirs = $someoneElse->createToken('Their phone', ['app'])->accessToken;

    resetWithLink($user)->assertRedirect(route('login'));

    expect($user->tokens()->pluck('id')->all())->toBe([$integration->id])
        ->and($someoneElse->tokens()->pluck('id')->all())->toBe([$theirs->id]);
});

it('gives a person who has no password a first one through the link sent to their e-mail', function () {
    $user = User::factory()->socialOnly()->unverified()->create(['email' => 'social@example.com']);
    expect($user->hasPassword())->toBeFalse();

    resetWithLink($user)->assertRedirect(route('login'));

    $user = $user->fresh();
    expect($user->hasPassword())->toBeTrue()
        ->and(Hash::check('N3w!Passw0rd#1', (string) $user->password))->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeTrue();
});
