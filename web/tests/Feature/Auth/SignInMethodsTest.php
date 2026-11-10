<?php

use App\Auth\SignInMethods;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

const SIGN_IN_ONLY_WAY = 'This is your only way to sign in. Add another first.';

/**
 * Builds the person a case describes: the factory states in order (a name, then its arguments), then any extra
 * identities. Plain data, so the dataset below is built before the application boots and no user exists until the
 * test runs.
 *
 * @param  list<list<mixed>>  $states
 * @param  list<string>  $identities  providers added after the states, in this order
 */
function signInMethodsPerson(array $states, array $identities = []): User
{
    $factory = User::factory();

    foreach ($states as $call) {
        $name = array_shift($call);
        $factory = $factory->{$name}(...$call);
    }

    $user = $factory->create();

    foreach ($identities as $provider) {
        $user->identities()->create(['provider' => $provider, 'subject' => 'subject-'.$provider.'-'.$user->id]);
    }

    return $user;
}

// One row per person. `for` is the working ways in, in the order password, phone, google, microsoft; `remove` says,
// for each thing the person might take away, whether the rule lets them.
dataset('sign-in cases', [
    'e-mail and password only' => [
        'states' => [],
        'identities' => [],
        'for' => ['password'],
        'remove' => ['email' => false, 'password' => false],
    ],
    'e-mail, password and a verified phone' => [
        'states' => [['withVerifiedPhone']],
        'identities' => [],
        'for' => ['password', 'phone'],
        // The password still works through the phone once the e-mail is gone; the code still works without a password.
        'remove' => ['email' => true, 'password' => true, 'phone' => true],
    ],
    'phone, password, no e-mail' => [
        'states' => [['phoneOnly']],
        'identities' => [],
        'for' => ['password', 'phone'],
        // Without the phone the password would have nothing to type; without the password the code remains.
        'remove' => ['phone' => false, 'password' => true],
    ],
    'phone only, no e-mail and no password' => [
        'states' => [['phoneOnly'], ['withoutPassword']],
        'identities' => [],
        'for' => ['phone'],
        'remove' => ['phone' => false],
    ],
    'Google only, no e-mail and no password' => [
        'states' => [['socialOnly']],
        'identities' => [],
        'for' => ['google'],
        'remove' => ['google' => false],
    ],
    'Microsoft only, no e-mail and no password' => [
        'states' => [['socialOnly', 'microsoft']],
        'identities' => [],
        'for' => ['microsoft'],
        'remove' => ['microsoft' => false],
    ],
    'Google and a verified phone, no e-mail and no password' => [
        'states' => [['socialOnly'], ['withVerifiedPhone']],
        'identities' => [],
        'for' => ['phone', 'google'],
        'remove' => ['google' => true, 'phone' => true],
    ],
    'Google and Microsoft' => [
        'states' => [['socialOnly', 'microsoft']],
        'identities' => ['google'],
        'for' => ['google', 'microsoft'],
        'remove' => ['google' => true, 'microsoft' => true],
    ],
    'every way, added in the opposite order' => [
        'states' => [['withVerifiedPhone']],
        'identities' => ['microsoft', 'google'],
        'for' => ['password', 'phone', 'google', 'microsoft'],
        'remove' => ['email' => true, 'password' => true, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'Google with an e-mail but no password' => [
        // An e-mail alone is not a way in.
        'states' => [['withoutPassword']],
        'identities' => ['google'],
        'for' => ['google'],
        'remove' => ['email' => true, 'google' => false],
    ],
    'an unverified phone counts for nothing' => [
        'states' => [['state', ['phone' => '+966501234567', 'phone_e164' => '+966501234567']]],
        'identities' => [],
        'for' => ['password'],
        // The number is not a way in and not an identifier: the e-mail is still what the password needs, and the
        // number itself can go without costing anything.
        'remove' => ['email' => false, 'password' => false, 'phone' => true],
    ],
    'an unverified phone does not make a password usable' => [
        'states' => [['emailless'], ['state', ['phone' => '+966501234567', 'phone_e164' => '+966501234567']]],
        'identities' => [],
        'for' => [],
        'remove' => ['password' => false, 'phone' => false, 'email' => false],
    ],
    'a password with no e-mail and no phone' => [
        'states' => [['emailless']],
        'identities' => [],
        'for' => [],
        'remove' => ['password' => false],
    ],
    'platform admin with e-mail, password and a verified phone' => [
        'states' => [['withVerifiedPhone'], ['platformAdmin']],
        'identities' => [],
        'for' => ['password', 'phone'],
        // Staff keep an e-mail and a password whatever else they have; the phone is theirs to remove.
        'remove' => ['password' => false, 'email' => false, 'phone' => true],
    ],
    'super admin with e-mail, password, a phone and Google' => [
        'states' => [['withVerifiedPhone'], ['platformAdmin', 'super_admin']],
        'identities' => ['google'],
        'for' => ['password', 'phone', 'google'],
        'remove' => ['password' => false, 'email' => false, 'phone' => true, 'google' => true],
    ],
]);

it('lists the working ways in and says what can be taken away', function (array $states, array $identities, array $for, array $remove) {
    $user = signInMethodsPerson($states, $identities);
    $methods = app(SignInMethods::class);

    expect($methods->for($user))->toBe($for);

    foreach ($remove as $method => $allowed) {
        expect($methods->canRemove($user, $method))->toBe($allowed, "canRemove({$method})");
    }
})->with('sign-in cases');

it('lets assertCanRemove agree with canRemove for every case', function (array $states, array $identities, array $for, array $remove) {
    $user = signInMethodsPerson($states, $identities);
    $methods = app(SignInMethods::class);

    $refused = [];

    foreach ($remove as $method => $allowed) {
        try {
            $methods->assertCanRemove($user, $method);
            $refused[$method] = false;
        } catch (ValidationException) {
            $refused[$method] = true;
        }
    }

    expect($refused)->toBe(array_map(fn (bool $allowed) => ! $allowed, $remove));
})->with('sign-in cases');

it('says removing something the person does not have changes nothing', function () {
    $methods = app(SignInMethods::class);

    // Another way in remains, so taking away what is not there is harmless.
    $withPassword = signInMethodsPerson([]);
    foreach (['phone', 'google', 'microsoft', 'apple'] as $absent) {
        expect($methods->canRemove($withPassword, $absent))->toBeTrue($absent);
    }

    // No way in at all: there is nothing to keep, so nothing may be "removed" either.
    $stranded = signInMethodsPerson([['emailless']]);
    expect($methods->for($stranded))->toBe([]);
    foreach (['email', 'phone', 'google', 'microsoft', 'apple'] as $absent) {
        expect($methods->canRemove($stranded, $absent))->toBeFalse($absent);
    }
});

it('never changes the person it is asked about', function () {
    $user = signInMethodsPerson([['withVerifiedPhone']], ['google']);
    $before = $user->getAttributes();
    $identities = $user->identities()->count();
    $methods = app(SignInMethods::class);

    foreach (['password', 'email', 'phone', 'google', 'microsoft'] as $method) {
        $methods->canRemove($user, $method);
    }
    $methods->for($user);

    expect($user->getAttributes())->toBe($before)
        ->and($user->isDirty())->toBeFalse()
        ->and($user->identities()->count())->toBe($identities);
});

it('reads the identities fresh, once per question', function () {
    $user = signInMethodsPerson([['socialOnly']]);
    $methods = app(SignInMethods::class);

    // Loaded already, and then changed behind its back: the answer must follow the database, not the loaded copy.
    $user->load('identities');
    $user->identities()->delete();

    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        $queries += str_contains($query->sql, 'user_identities') ? 1 : 0;
    });

    expect($methods->for($user))->toBe([])
        ->and($queries)->toBe(1)
        ->and($methods->canRemove($user, 'google'))->toBeFalse()
        ->and($queries)->toBe(2);
});

it('refuses with a validation error on the field that was being removed', function () {
    $user = signInMethodsPerson([]);

    try {
        app(SignInMethods::class)->assertCanRemove($user, 'password');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['password' => [SIGN_IN_ONLY_WAY]]);

        return;
    }

    $this->fail('assertCanRemove let the only way in go.');
});

it('does nothing when the removal is allowed', function () {
    $user = signInMethodsPerson([['withVerifiedPhone']]);

    app(SignInMethods::class)->assertCanRemove($user, 'password');

    expect(true)->toBeTrue();
});

it('says it in the reader’s language', function () {
    app()->setLocale('ar');

    try {
        app(SignInMethods::class)->assertCanRemove(signInMethodsPerson([]), 'email');
    } catch (ValidationException $e) {
        expect($e->errors()['email'][0])->not->toBe(SIGN_IN_ONLY_WAY)->not->toBe('');

        return;
    }

    $this->fail('assertCanRemove let the only way in go.');
});

it('names the ways it knows', function () {
    expect([SignInMethods::PASSWORD, SignInMethods::EMAIL, SignInMethods::PHONE, SignInMethods::GOOGLE, SignInMethods::MICROSOFT])
        ->toBe(['password', 'email', 'phone', 'google', 'microsoft']);
});
