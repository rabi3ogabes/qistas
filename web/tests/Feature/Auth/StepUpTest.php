<?php

use App\Auth\StepUp;
use App\Auth\StepUpMethod;
use App\Models\User;

/** A step-up method with a fixed answer, added to the container's tag by the tests that need one. */
function stepUpFake(string $id = 'fake', bool $offered = true, bool $accepts = true): StepUpMethod
{
    return new class($id, $offered, $accepts) implements StepUpMethod
    {
        public function __construct(private string $id, private bool $offered, private bool $accepts) {}

        public function id(): string
        {
            return $this->id;
        }

        public function offeredTo(User $user): bool
        {
            return $this->offered;
        }

        public function verify(User $user, string $proof): bool
        {
            return $this->accepts;
        }
    };
}

it('checks the password against the signed-in person even when two accounts have no e-mail', function () {
    // Two people with no e-mail: looking a person up by e-mail would find the first one for both.
    User::factory()->phoneOnly('+966501234567')->create(['password' => 'First!Passw0rd#1']);
    $second = User::factory()->phoneOnly('+966501234568')->create(['password' => 'Second!Passw0rd#2']);

    $this->actingAs($second)->post(route('password.confirm.store'), ['password' => 'First!Passw0rd#1'])
        ->assertSessionMissing('auth.password_confirmed_at');

    $this->actingAs($second)->post(route('password.confirm.store'), ['password' => 'Second!Passw0rd#2'])
        ->assertSessionHas('auth.password_confirmed_at');
});

it('does not let a person without a password through the confirmation', function () {
    // Another person with no e-mail but a password, there first: their password must not open the door for this one.
    User::factory()->phoneOnly('+966501234567')->create(['password' => 'Other!Passw0rd#3']);
    $user = User::factory()->socialOnly()->create();

    foreach (['Other!Passw0rd#3', TEST_PASSWORD, 'anything', ''] as $attempt) {
        $this->actingAs($user)->post(route('password.confirm.store'), ['password' => $attempt])
            ->assertSessionMissing('auth.password_confirmed_at');
    }

    $this->actingAs($user)->post(route('password.confirm.store'))
        ->assertSessionMissing('auth.password_confirmed_at');
});

it('offers only the methods a person has', function () {
    $withPassword = User::factory()->create();
    $socialOnly = User::factory()->socialOnly()->create();

    expect(app(StepUp::class)->methodsFor($withPassword))->toBe(['password'])
        ->and(app(StepUp::class)->methodsFor($socialOnly))->toBe([]);

    // Parts B and C add their methods to the tag; a method added later is seen by the next resolution.
    app()->bind('step-up.fake', fn () => stepUpFake('fake'));
    app()->tag(['step-up.fake'], 'step-up.methods');

    expect(app(StepUp::class)->methodsFor($withPassword))->toBe(['password', 'fake'])
        ->and(app(StepUp::class)->methodsFor($socialOnly))->toBe(['fake']);
});

it('never verifies an unknown or unoffered method', function () {
    $user = User::factory()->create();
    $socialOnly = User::factory()->socialOnly()->create();

    // A method that would accept any proof, but is not offered to this person, still says no.
    app()->bind('step-up.closed', fn () => stepUpFake('closed', offered: false, accepts: true));
    app()->tag(['step-up.closed'], 'step-up.methods');

    $stepUp = app(StepUp::class);

    expect($stepUp->verify($user, 'nope', 'x'))->toBeFalse()
        ->and($stepUp->verify($user, 'closed', 'x'))->toBeFalse()
        ->and($stepUp->verify($socialOnly, 'password', 'x'))->toBeFalse()
        ->and($stepUp->verify($socialOnly, 'password', ''))->toBeFalse()
        ->and($stepUp->verifyPassword($socialOnly, 'x'))->toBeFalse()
        ->and($stepUp->verifyPassword($user, null))->toBeFalse()
        ->and($stepUp->verify($user, 'password', TEST_PASSWORD))->toBeTrue()
        ->and($stepUp->verifyPassword($user, TEST_PASSWORD))->toBeTrue()
        ->and($stepUp->verifyPassword($user, 'wrong'))->toBeFalse();
});

it('explains on the confirmation page when the account has no password', function () {
    $notice = __('This account has no password to confirm. Sign in again to continue.');

    $this->actingAs(User::factory()->socialOnly()->create())->get(route('password.confirm'))
        ->assertOk()
        ->assertSee($notice)
        ->assertDontSee('name="password"', false);

    $this->actingAs(User::factory()->create())->get(route('password.confirm'))
        ->assertOk()
        ->assertSee('name="password"', false)
        ->assertDontSee($notice);
});

it('still confirms a normal person by password', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'not-the-password'])
        ->assertSessionMissing('auth.password_confirmed_at');

    $this->actingAs($user)->post(route('password.confirm.store'), ['password' => TEST_PASSWORD])
        ->assertSessionHas('auth.password_confirmed_at');
});
