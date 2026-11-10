<?php

use App\Actions\RegisterTenantOwner;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserIdentity;
use App\Tenancy\TenantRole;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

it('stores a blank e-mail as NULL so any number of accounts may have none', function () {
    User::factory()->emailless()->create();
    User::factory()->emailless()->create();
    User::factory()->create(['email' => '   ']);

    expect(User::count())->toBe(3)
        ->and(User::whereNull('email')->count())->toBe(3)
        ->and(User::where('email', '')->count())->toBe(0);
});

it('keeps an e-mail unique, case-insensitively, when there is one', function () {
    User::factory()->create(['email' => 'a@example.com']);

    expect(fn () => DB::transaction(fn () => User::factory()->create(['email' => 'A@Example.com'])))
        ->toThrow(QueryException::class);

    expect(User::where('email', 'a@example.com')->count())->toBe(1);
});

it('refuses a second account with the same verified phone number', function () {
    User::factory()->withVerifiedPhone('+966501234567')->create();

    expect(fn () => DB::transaction(fn () => User::factory()->withVerifiedPhone('+966501234567')->create()))
        ->toThrow(QueryException::class);

    // Accounts that have no verified phone share the NULL without colliding.
    User::factory()->create();
    User::factory()->create();

    expect(User::whereNull('phone_e164')->count())->toBe(2);
});

it('never counts an account with no e-mail as verified', function () {
    $emailless = User::factory()->emailless()->create(['email_verified_at' => now()]);

    expect($emailless->hasVerifiedEmail())->toBeFalse()
        ->and(User::factory()->create()->hasVerifiedEmail())->toBeTrue();
});

it('sends no verification or reset notice to an account with no e-mail', function () {
    Notification::fake();
    Queue::fake();

    $user = User::factory()->emailless()->create();

    $user->sendEmailVerificationNotification();
    $user->sendPasswordResetNotification('t');
    event(new Registered($user));

    Notification::assertNothingSent();
    Queue::assertNothingPushed();
});

it('tells a person with no password from one with a password', function () {
    expect(User::factory()->withoutPassword()->create()->hasPassword())->toBeFalse()
        ->and(User::factory()->create()->hasPassword())->toBeTrue();
});

it('gives the e-mail, else the phone, else nothing as the contact line', function () {
    $withEmail = User::factory()->create(['email' => 'layla@example.com', 'phone' => '0501234567']);
    $phoneOnly = User::factory()->phoneOnly('+966501234567')->create();
    $nothing = User::factory()->emailless()->create();

    expect($withEmail->contactLine())->toBe('layla@example.com')
        ->and($phoneOnly->contactLine())->toBe('+966501234567')
        ->and($nothing->contactLine())->toBe('')
        ->and($nothing->hasEmail())->toBeFalse()
        ->and($withEmail->hasEmail())->toBeTrue();
});

it('tells a verified phone from an unverified one', function () {
    $verified = User::factory()->withVerifiedPhone()->create();
    $typedOnly = User::factory()->create(['phone' => '+966501234567']);
    $codeUnconfirmed = User::factory()->create(['phone_e164' => '+966507654321']);

    expect($verified->phone)->toBe('+966501234567')
        ->and($verified->phone_e164)->toBe('+966501234567')
        ->and($verified->phone_verified_at)->not->toBeNull()
        ->and($verified->hasVerifiedPhone())->toBeTrue()
        ->and($typedOnly->hasVerifiedPhone())->toBeFalse()
        ->and($codeUnconfirmed->hasVerifiedPhone())->toBeFalse();
});

it('builds the phone-only and social-only accounts the later parts sign in with', function () {
    $phoneOnly = User::factory()->phoneOnly()->create();
    $social = User::factory()->socialOnly('microsoft')->create();

    expect($phoneOnly->hasEmail())->toBeFalse()
        ->and($phoneOnly->hasPassword())->toBeTrue()
        ->and($phoneOnly->hasVerifiedPhone())->toBeTrue()
        ->and($social->hasEmail())->toBeFalse()
        ->and($social->hasPassword())->toBeFalse()
        ->and($social->identities()->sole()->provider)->toBe('microsoft');
});

it('removes a person\'s identities with the person', function () {
    $user = User::factory()->socialOnly()->create();

    expect(UserIdentity::count())->toBe(1);

    $user->delete();

    expect(UserIdentity::count())->toBe(0);
});

it('allows one identity per provider per person and one person per identity', function () {
    $user = User::factory()->socialOnly('google')->create();
    $subject = $user->identities()->sole()->subject;

    // The same person cannot link a second Google account.
    expect(fn () => DB::transaction(fn () => $user->identities()->create(['provider' => 'google', 'subject' => 'another-google-subject'])))
        ->toThrow(QueryException::class);

    // Another person cannot claim the same Google account.
    $other = User::factory()->emailless()->create();

    expect(fn () => DB::transaction(fn () => $other->identities()->create(['provider' => 'google', 'subject' => $subject])))
        ->toThrow(QueryException::class);

    // A different provider for the same person is fine.
    $user->identities()->create(['provider' => 'microsoft', 'subject' => 'a-microsoft-subject']);

    expect(UserIdentity::count())->toBe(2);
});

it('opens a workspace for an owner with no e-mail and no password', function () {
    $user = app(RegisterTenantOwner::class)->handle(['name' => 'Layla', 'locale' => 'en']);

    $tenant = Tenant::where('owner_user_id', $user->id)->sole();

    expect($user)->toBeInstanceOf(User::class)
        ->and($user->email)->toBeNull()
        ->and($user->password)->toBeNull()
        ->and($user->locale)->toBe('en')
        ->and($tenant->name)->toBe('Business of Layla')
        ->and($user->roleIn($tenant->id))->toBe(TenantRole::Owner);
});
