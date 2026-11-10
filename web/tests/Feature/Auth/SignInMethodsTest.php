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
// for every one of the five things a person might take away (password, email, phone, google, microsoft), whether the
// rule lets them. Each answer is worked out by hand from the rule, never copied from what the class returns:
//  - take the thing away, then ask whether any way in is left (a password needs an e-mail or a verified phone to be
//    typed next to; a code needs a verified phone; a link needs itself);
//  - a thing the person does not have changes nothing, so the answer is "yes" when a way in works today and "no" when
//    none does;
//  - platform staff can never remove their password or e-mail.
dataset('sign-in cases', [
    'e-mail and password only' => [
        'states' => [],
        'identities' => [],
        'for' => ['password'],
        // Password gone: nothing left. E-mail gone: the password has nothing to be typed next to. The rest is absent.
        'remove' => ['password' => false, 'email' => false, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'e-mail, password and a verified phone' => [
        'states' => [['withVerifiedPhone']],
        'identities' => [],
        'for' => ['password', 'phone'],
        // The password still works through the phone once the e-mail is gone, and through the e-mail once the phone
        // is gone; the code still works without a password.
        'remove' => ['password' => true, 'email' => true, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'phone, password, no e-mail' => [
        'states' => [['phoneOnly']],
        'identities' => [],
        'for' => ['password', 'phone'],
        // Without the phone the password would have nothing to type (and the code is gone too); without the password
        // the code remains. There is no e-mail to remove, so that changes nothing.
        'remove' => ['password' => true, 'email' => true, 'phone' => false, 'google' => true, 'microsoft' => true],
    ],
    'phone only, no e-mail and no password' => [
        'states' => [['phoneOnly'], ['withoutPassword']],
        'identities' => [],
        'for' => ['phone'],
        'remove' => ['password' => true, 'email' => true, 'phone' => false, 'google' => true, 'microsoft' => true],
    ],
    'Google only, no e-mail and no password' => [
        'states' => [['socialOnly']],
        'identities' => [],
        'for' => ['google'],
        'remove' => ['password' => true, 'email' => true, 'phone' => true, 'google' => false, 'microsoft' => true],
    ],
    'Microsoft only, no e-mail and no password' => [
        'states' => [['socialOnly', 'microsoft']],
        'identities' => [],
        'for' => ['microsoft'],
        'remove' => ['password' => true, 'email' => true, 'phone' => true, 'google' => true, 'microsoft' => false],
    ],
    'Google and a verified phone, no e-mail and no password' => [
        'states' => [['socialOnly'], ['withVerifiedPhone']],
        'identities' => [],
        'for' => ['phone', 'google'],
        'remove' => ['password' => true, 'email' => true, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'Google and Microsoft' => [
        'states' => [['socialOnly', 'microsoft']],
        'identities' => ['google'],
        'for' => ['google', 'microsoft'],
        'remove' => ['password' => true, 'email' => true, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'every way, added in the opposite order' => [
        'states' => [['withVerifiedPhone']],
        'identities' => ['microsoft', 'google'],
        'for' => ['password', 'phone', 'google', 'microsoft'],
        'remove' => ['password' => true, 'email' => true, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'Google with an e-mail but no password' => [
        // An e-mail alone is not a way in, so it can go while Google remains; Google, the only way in, cannot.
        'states' => [['withoutPassword']],
        'identities' => ['google'],
        'for' => ['google'],
        'remove' => ['password' => true, 'email' => true, 'phone' => true, 'google' => false, 'microsoft' => true],
    ],
    'an unverified phone counts for nothing' => [
        'states' => [['state', ['phone' => '+966501234567', 'phone_e164' => '+966501234567']]],
        'identities' => [],
        'for' => ['password'],
        // The number is not a way in and not an identifier: the e-mail is still what the password needs, and the
        // number itself can go without costing anything.
        'remove' => ['password' => false, 'email' => false, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'an unverified phone does not make a password usable' => [
        'states' => [['emailless'], ['state', ['phone' => '+966501234567', 'phone_e164' => '+966501234567']]],
        'identities' => [],
        'for' => [],
        // No way in at all, so nothing may be taken away, not even what is not there.
        'remove' => ['password' => false, 'email' => false, 'phone' => false, 'google' => false, 'microsoft' => false],
    ],
    'a password with no e-mail and no phone' => [
        'states' => [['emailless']],
        'identities' => [],
        'for' => [],
        'remove' => ['password' => false, 'email' => false, 'phone' => false, 'google' => false, 'microsoft' => false],
    ],
    'platform admin with e-mail, password and a verified phone' => [
        'states' => [['withVerifiedPhone'], ['platformAdmin']],
        'identities' => [],
        'for' => ['password', 'phone'],
        // Staff keep an e-mail and a password whatever else they have; the phone is theirs to remove.
        'remove' => ['password' => false, 'email' => false, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
    'super admin with e-mail, password, a phone and Google' => [
        'states' => [['withVerifiedPhone'], ['platformAdmin', 'super_admin']],
        'identities' => ['google'],
        'for' => ['password', 'phone', 'google'],
        'remove' => ['password' => false, 'email' => false, 'phone' => true, 'google' => true, 'microsoft' => true],
    ],
]);

it('lists the working ways in and says what can be taken away', function (array $states, array $identities, array $for, array $remove) {
    $user = signInMethodsPerson($states, $identities);
    $methods = app(SignInMethods::class);

    // The matrix is complete: every row says what happens for every one of the five methods.
    expect(array_keys($remove))->toBe(['password', 'email', 'phone', 'google', 'microsoft']);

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

it('says removing a known thing the person does not have changes nothing', function () {
    $methods = app(SignInMethods::class);

    // Another way in remains, so taking away what is not there is harmless.
    $withPassword = signInMethodsPerson([]);
    foreach (['phone', 'google', 'microsoft'] as $absent) {
        expect($methods->canRemove($withPassword, $absent))->toBeTrue($absent);
    }

    // No way in at all: there is nothing to keep, so nothing may be "removed" either.
    $stranded = signInMethodsPerson([['emailless']]);
    expect($methods->for($stranded))->toBe([]);
    foreach (['email', 'phone', 'google', 'microsoft'] as $absent) {
        expect($methods->canRemove($stranded, $absent))->toBeFalse($absent);
    }
});

it('treats a method it does not know as a bug in the caller, never as a removal', function (string $method) {
    $methods = app(SignInMethods::class);
    // A verified phone number belongs to one account, so the two people who have one get different numbers.
    $staff = signInMethodsPerson([['withVerifiedPhone', '+966501234568'], ['platformAdmin']]);

    // For anyone, a name that is not one of the constants is refused loudly: a person with ways in, one with none,
    // and staff (whose e-mail and password rule must not be skirted with a different spelling).
    foreach ([signInMethodsPerson([['withVerifiedPhone']], ['google']), signInMethodsPerson([['emailless']]), $staff] as $person) {
        expect(fn () => $methods->canRemove($person, $method))
            ->toThrow(InvalidArgumentException::class, "Unknown sign-in method: {$method}");
        expect(fn () => $methods->assertCanRemove($person, $method))
            ->toThrow(InvalidArgumentException::class, "Unknown sign-in method: {$method}");
    }
})->with([
    'another provider' => 'apple',
    'a different casing' => 'Email',
    'all upper case' => 'PASSWORD',
    'a different spelling' => 'e-mail',
    'another word' => 'mobile',
    'a space around a provider' => ' google',
    'a plural' => 'identities',
    'blank' => '',
]);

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
