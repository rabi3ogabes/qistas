<?php

use App\Auth\StepUpMethod;
use App\Auth\TrustedDevice;
use App\Http\Controllers\Api\V1\TokenController;
use App\Models\AuditLog;
use App\Models\SignInEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

/*
| Release 3 Part A, Task 5. A person can have no password (they sign in with a phone code, Google or Microsoft). The
| things that ask "is this really you?" with a password have a second way in: a step-up method (App\Auth\StepUp), which
| these tests stand in for with a fake method called "fake" that accepts the proof "ok".
|
|  - the first password is set after a step-up, never on the word of the signed-in session alone;
|  - a business is deleted after a step-up, and a person who has no password has no other way to do it;
|  - a password sign-in for an account with no password fails exactly like a wrong password;
|  - a trusted-device cookie still works for such a person.
| The e-mail reset (verifies the e-mail, ends the phones) is tested in PasswordResetTest.
*/

const STEP_UP_NEW_PASSWORD = 'N3w!Passw0rd#1';
const STEP_UP_OTHER_PASSWORD = 'Other!Passw0rd#3';

/**
 * A step-up method with a fixed answer: accepts the proof "ok", and writes every proof it is asked about into $log.
 *
 * @param  ArrayObject<int, string>|null  $log
 */
function accountStepUpMethod(string $id, bool $offered, ?ArrayObject $log): StepUpMethod
{
    return new class($id, $offered, $log) implements StepUpMethod
    {
        public function __construct(private string $id, private bool $offered, private ?ArrayObject $log) {}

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
            $this->log?->append($proof);

            return $proof === 'ok';
        }
    };
}

/**
 * Adds the fake method to the container's tag for this test. A method that is not offered would accept "ok" if it were.
 *
 * @param  ArrayObject<int, string>|null  $log
 */
function addAccountStepUp(string $id = 'fake', bool $offered = true, ?ArrayObject $log = null): void
{
    $key = "step-up.account-test.{$id}";

    app()->bind($key, fn () => accountStepUpMethod($id, $offered, $log));
    app()->tag([$key], 'step-up.methods');
}

/**
 * What a request carries, with $overrides on top; a null value leaves that key out altogether.
 *
 * @param  array<string, mixed>  $base
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function accountStepUpInput(array $base, array $overrides = []): array
{
    return array_filter(array_merge($base, $overrides), fn ($value) => $value !== null);
}

/** @param  array<string, mixed>  $overrides */
function newPasswordInput(array $overrides = []): array
{
    return accountStepUpInput([
        'step_up_method' => 'fake', 'step_up_proof' => 'ok',
        'password' => STEP_UP_NEW_PASSWORD, 'password_confirmation' => STEP_UP_NEW_PASSWORD,
    ], $overrides);
}

/** @param  array<string, mixed>  $overrides */
function stepUpDeletionInput(array $overrides = []): array
{
    return accountStepUpInput(['step_up_method' => 'fake', 'step_up_proof' => 'ok', 'confirm_name' => 'Al-Fares Electronics'], $overrides);
}

/**
 * A person with no e-mail and no password (they signed in with Google), who owns one business.
 *
 * @return array{0: User, 1: Tenant}
 */
function passwordlessOwner(bool $api = true): array
{
    $user = User::factory()->socialOnly()->create();
    $tenant = Tenant::factory()->create(['name' => 'Al-Fares Electronics']);
    $tenant->users()->attach($user->id, ['role' => 'owner']);

    if ($api) {
        Sanctum::actingAs($user, ['app']);
    }

    return [$user, $tenant];
}

/** Nothing about the business or the person changed. */
function expectNothingDeleted(Tenant $tenant, ?User $user = null): void
{
    expect($tenant->fresh()->deletion_requested_at)->toBeNull()
        ->and(DB::table('account_deletions')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'like', 'account.%')->count())->toBe(0);

    if ($user !== null) {
        expect(User::query()->find($user->id))->not->toBeNull();
    }
}

describe('a first password', function () {
    it('is set after the person proves it is them another way', function () {
        addAccountStepUp();
        $user = User::factory()->socialOnly()->create();

        $this->actingAs($user)->put('/user/password', newPasswordInput())->assertSessionHasNoErrors();

        $user = $user->fresh();
        expect($user->hasPassword())->toBeTrue()
            ->and(Hash::check(STEP_UP_NEW_PASSWORD, (string) $user->password))->toBeTrue();

        // The activity log notes that it happened, and never what the password is.
        $audit = AuditLog::query()->where('action', 'account.password_set')->sole();
        expect($audit->user_id)->toBe($user->id)
            ->and($audit->changes)->toBeNull()
            ->and(json_encode(AuditLog::all()->toArray()))->not->toContain(STEP_UP_NEW_PASSWORD);
    });

    it('is refused without a proof that works', function (array $overrides) {
        addAccountStepUp();
        addAccountStepUp('closed', offered: false);
        $user = User::factory()->socialOnly()->create();

        $this->actingAs($user)->put('/user/password', newPasswordInput($overrides))
            ->assertSessionHasErrorsIn('updatePassword', ['step_up_proof' => __('We could not confirm it is you.')]);

        expect($user->fresh()->hasPassword())->toBeFalse()
            ->and($user->fresh()->password)->toBeNull()
            ->and(AuditLog::query()->where('action', 'account.password_set')->count())->toBe(0);
    })->with([
        'a wrong proof' => [['step_up_proof' => 'nope']],
        'no proof' => [['step_up_proof' => null]],
        'no method' => [['step_up_method' => null]],
        'no method and no proof' => [['step_up_method' => null, 'step_up_proof' => null]],
        'a method that does not exist' => [['step_up_method' => 'nope']],
        'a method that would accept it but is not this person’s' => [['step_up_method' => 'closed']],
        'the password as the way, when there is none' => [['step_up_method' => 'password', 'step_up_proof' => STEP_UP_NEW_PASSWORD]],
        'a list as the proof' => [['step_up_proof' => ['ok']]],
        'a list as the method' => [['step_up_method' => ['fake']]],
    ]);

    it('is not set by a "current password" of any kind, because there is none', function (string $current) {
        addAccountStepUp();
        User::factory()->phoneOnly()->create(['password' => STEP_UP_OTHER_PASSWORD]);
        $user = User::factory()->socialOnly()->create();

        foreach ([$current, STEP_UP_OTHER_PASSWORD, TEST_PASSWORD] as $attempt) {
            $this->actingAs($user)->put('/user/password', newPasswordInput(['step_up_method' => null, 'step_up_proof' => null, 'current_password' => $attempt]))
                ->assertSessionHasErrorsIn('updatePassword', 'step_up_proof');
        }

        expect($user->fresh()->hasPassword())->toBeFalse();
    })->with(['nothing' => [''], 'a guess' => ['anything']]);

    it('still has to be a strong one, and a refused one does not spend the proof', function () {
        $asked = new ArrayObject;
        addAccountStepUp(log: $asked);
        $user = User::factory()->socialOnly()->create();

        $this->actingAs($user)->put('/user/password', newPasswordInput(['password' => 'weak', 'password_confirmation' => 'weak']))
            ->assertSessionHasErrorsIn('updatePassword', 'password');
        $this->actingAs($user)->put('/user/password', newPasswordInput(['password_confirmation' => 'Different!Passw0rd#2']))
            ->assertSessionHasErrorsIn('updatePassword', 'password');
        $this->actingAs($user)->put('/user/password', newPasswordInput(['password' => [STEP_UP_NEW_PASSWORD]]))
            ->assertSessionHasErrorsIn('updatePassword', 'password');

        // A one-time code is not used up by a password that was going to be refused anyway.
        expect($user->fresh()->hasPassword())->toBeFalse()->and($asked->getArrayCopy())->toBe([]);

        $this->actingAs($user)->put('/user/password', newPasswordInput())->assertSessionHasNoErrors();
        expect($asked->getArrayCopy())->toBe(['ok']);
    });

    it('is checked once a person has one: a step-up does not replace the current password', function () {
        addAccountStepUp();
        $user = User::factory()->create(['password' => TEST_PASSWORD]);

        $this->actingAs($user)->put('/user/password', newPasswordInput())
            ->assertSessionHasErrorsIn('updatePassword', 'current_password');
        expect(Hash::check(TEST_PASSWORD, (string) $user->fresh()->password))->toBeTrue();

        $this->actingAs($user)->put('/user/password', newPasswordInput(['current_password' => TEST_PASSWORD]))
            ->assertSessionHasNoErrors();
        expect(Hash::check(STEP_UP_NEW_PASSWORD, (string) $user->fresh()->password))->toBeTrue()
            ->and(AuditLog::query()->where('action', 'account.password_set')->count())->toBe(0);
    });

    it('is set from the app too', function () {
        addAccountStepUp();
        [$user] = passwordlessOwner();

        $this->putJson('/api/v1/me/password', newPasswordInput(['step_up_proof' => 'nope']))
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields' => ['step_up_proof']]]);
        $this->putJson('/api/v1/me/password', newPasswordInput(['step_up_proof' => ['ok']]))->assertStatus(422);
        expect($user->fresh()->hasPassword())->toBeFalse();

        $this->putJson('/api/v1/me/password', newPasswordInput())->assertNoContent();

        expect($user->fresh()->hasPassword())->toBeTrue()
            ->and(AuditLog::query()->where('action', 'account.password_set')->count())->toBe(1);
    });

    it('is set from the website’s profile page too', function () {
        addAccountStepUp();
        [$user] = passwordlessOwner(api: false);

        $this->actingAs($user)->put('/app/profile/password', newPasswordInput(['step_up_proof' => 'nope']))
            ->assertSessionHasErrorsIn('updatePassword', 'step_up_proof');
        expect($user->fresh()->hasPassword())->toBeFalse();

        $this->actingAs($user)->put('/app/profile/password', newPasswordInput())
            ->assertRedirect(route('app.profile'))
            ->assertSessionHas('status', __('Your password is set.'));
        expect($user->fresh()->hasPassword())->toBeTrue();
    });

    it('still changes with the current password, as the app up to 1.30.0 sends it', function () {
        [$user] = apiOwner();

        $this->putJson('/api/v1/me/password', ['current_password' => TEST_PASSWORD, 'password' => STEP_UP_NEW_PASSWORD, 'password_confirmation' => STEP_UP_NEW_PASSWORD])
            ->assertNoContent();

        expect(Hash::check(STEP_UP_NEW_PASSWORD, (string) $user->fresh()->password))->toBeTrue();
    });
});

describe('deleting a business', function () {
    it('takes a step-up instead of a password', function () {
        addAccountStepUp();
        [$user, $tenant] = passwordlessOwner();

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput())
            ->assertStatus(202)->assertJsonPath('data.scope', 'workspace');

        expect($tenant->fresh()->deletion_requested_at)->not->toBeNull()
            ->and(DB::table('account_deletions')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'account.deletion_requested')->sole()->user_id)->toBe($user->id);
    });

    it('is refused without a proof that works, and nothing changes', function (array $overrides, string $field) {
        addAccountStepUp();
        addAccountStepUp('closed', offered: false);
        [$user, $tenant] = passwordlessOwner();

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput($overrides))
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['fields' => [$field]]]);

        expectNothingDeleted($tenant, $user);
    })->with([
        'a wrong proof' => [['step_up_proof' => 'nope'], 'step_up_proof'],
        'a method that does not exist' => [['step_up_method' => 'nope'], 'step_up_proof'],
        'a method that would accept it but is not this person’s' => [['step_up_method' => 'closed'], 'step_up_proof'],
        'the password as the way, when there is none' => [['step_up_method' => 'password', 'step_up_proof' => TEST_PASSWORD], 'step_up_proof'],
        'a proof with no method' => [['step_up_method' => null], 'step_up_method'],
        'nothing to prove it with' => [['step_up_method' => null, 'step_up_proof' => null], 'password'],
        'a method with no proof' => [['step_up_proof' => null], 'password'],
    ]);

    it('cannot be done with a password by a person who has none', function (array $body) {
        addAccountStepUp();
        // Someone else with no e-mail, whose password a lookup by e-mail would find first.
        User::factory()->phoneOnly()->create(['password' => STEP_UP_OTHER_PASSWORD]);
        [$user, $tenant] = passwordlessOwner();

        $this->postJson('/api/v1/account/deletion', ['confirm_name' => 'Al-Fares Electronics'] + $body)
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['password']]]);

        expectNothingDeleted($tenant, $user);
    })->with([
        'another person’s password' => [['password' => STEP_UP_OTHER_PASSWORD]],
        'the test password' => [['password' => TEST_PASSWORD]],
        'a guess' => [['password' => 'anything']],
        'a blank password' => [['password' => '']],
        'a null password' => [['password' => null]],
        'no password' => [[]],
    ]);

    it('never takes a list for a password or a proof, from anyone', function (array $body) {
        addAccountStepUp();
        [$user, $tenant] = passwordlessOwner();

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['step_up_method' => null, 'step_up_proof' => null]) + $body)->assertStatus(422);
        expectNothingDeleted($tenant, $user);

        // The same for a person who does have a password.
        [, $withPassword] = apiOwner(['name' => 'Al-Fares Electronics']);
        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['step_up_method' => null, 'step_up_proof' => null]) + $body)->assertStatus(422);
        expectNothingDeleted($withPassword);
    })->with([
        'a list as the password' => [['password' => [TEST_PASSWORD]]],
        'a list as the proof' => [['step_up_method' => 'fake', 'step_up_proof' => ['ok']]],
        'a list as the method' => [['step_up_method' => ['fake'], 'step_up_proof' => 'ok']],
        'an empty list as the password' => [['password' => []]],
    ]);

    it('still deletes with the password, as the app up to 1.30.0 sends it', function () {
        [, $tenant] = apiOwner(['name' => 'Al-Fares Electronics']);

        $this->postJson('/api/v1/account/deletion', ['password' => TEST_PASSWORD, 'confirm_name' => 'Al-Fares Electronics'])
            ->assertStatus(202)->assertJsonPath('data.scope', 'workspace');

        expect($tenant->fresh()->deletion_requested_at)->not->toBeNull();
    });

    it('lets a person who has a password use a step-up instead', function () {
        addAccountStepUp();
        [, $tenant] = apiOwner(['name' => 'Al-Fares Electronics']);

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput())->assertStatus(202);

        expect($tenant->fresh()->deletion_requested_at)->not->toBeNull();
    });

    it('lets a person who has a password prove it through the password way as well', function () {
        [, $tenant] = apiOwner(['name' => 'Al-Fares Electronics']);

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['step_up_method' => 'password', 'step_up_proof' => 'wrong']))
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['step_up_proof']]]);
        expect($tenant->fresh()->deletion_requested_at)->toBeNull();

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['step_up_method' => 'password', 'step_up_proof' => TEST_PASSWORD]))
            ->assertStatus(202);
        expect($tenant->fresh()->deletion_requested_at)->not->toBeNull();
    });

    it('does not let a right password rescue a wrong proof', function () {
        addAccountStepUp();
        [, $tenant] = apiOwner(['name' => 'Al-Fares Electronics']);

        // When a proof is sent it is the one that counts: the way the client chose is the way that is checked.
        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['step_up_proof' => 'nope', 'password' => TEST_PASSWORD]))
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['step_up_proof']]]);

        expect($tenant->fresh()->deletion_requested_at)->toBeNull();
    });

    it('reports a wrong password under the password and a wrong proof under the proof', function () {
        addAccountStepUp();
        apiOwner(['name' => 'Al-Fares Electronics']);

        $password = $this->postJson('/api/v1/account/deletion', ['password' => 'wrong-password', 'confirm_name' => 'Al-Fares Electronics'])->assertStatus(422);
        $proof = $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['step_up_proof' => 'nope']))->assertStatus(422);

        expect($password->json('error.fields'))->toBe(['password' => [__('That password is not right.')]])
            ->and($proof->json('error.fields'))->toBe(['step_up_proof' => [__('We could not confirm it is you.')]]);
    });

    it('still asks for the second step after a step-up', function () {
        addAccountStepUp();
        $user = User::factory()->socialOnly()->withTwoFactor()->create();
        $tenant = Tenant::factory()->create(['name' => 'Al-Fares Electronics']);
        $tenant->users()->attach($user->id, ['role' => 'owner']);
        Sanctum::actingAs($user, ['app']);

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput())
            ->assertStatus(422)->assertJsonPath('error.code', 'two_factor_required');
        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['code' => '000000']))
            ->assertStatus(401)->assertJsonPath('error.code', 'invalid_two_factor_code');
        expect($tenant->fresh()->deletion_requested_at)->toBeNull();

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['recovery_code' => 'recovery-code-1']))->assertStatus(202);
        expect($tenant->fresh()->deletion_requested_at)->not->toBeNull();
    });

    it('still asks for the business name after a step-up', function () {
        addAccountStepUp();
        [$user, $tenant] = passwordlessOwner();

        $this->postJson('/api/v1/account/deletion', stepUpDeletionInput(['confirm_name' => 'Al Fares']))
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['confirm_name']]]);

        expectNothingDeleted($tenant, $user);
    });

    it('lets a member who has no password delete their own login with a step-up', function () {
        addAccountStepUp();
        [, $tenant] = owner();
        $member = User::factory()->socialOnly()->create();
        $tenant->users()->attach($member->id, ['role' => 'collector']);
        Sanctum::actingAs($member, ['app']);

        $this->postJson('/api/v1/account/deletion', ['step_up_method' => 'fake', 'step_up_proof' => 'nope'])->assertStatus(422);
        expect(User::query()->find($member->id))->not->toBeNull();

        $this->postJson('/api/v1/account/deletion', ['step_up_method' => 'fake', 'step_up_proof' => 'ok'])
            ->assertOk()->assertJsonPath('data.scope', 'login');

        expect(User::query()->find($member->id))->toBeNull()
            ->and($tenant->fresh()->deletion_requested_at)->toBeNull();
    });

    it('works on the website with a step-up, and keeps a wrong proof out', function () {
        addAccountStepUp();
        [$user, $tenant] = passwordlessOwner(api: false);

        $this->actingAs($user)->post('/app/account/delete', stepUpDeletionInput(['step_up_proof' => 'nope']))
            ->assertSessionHasErrors(['step_up_proof' => __('We could not confirm it is you.')]);
        $this->actingAs($user)->post('/app/account/delete', stepUpDeletionInput(['password' => ['x']]))->assertSessionHasErrors('password');
        expectNothingDeleted($tenant, $user);

        $this->actingAs($user)->post('/app/account/delete', stepUpDeletionInput())->assertRedirect('/app');

        expect($tenant->fresh()->deletion_requested_at)->not->toBeNull();
    });

    it('still works on the website with the password', function () {
        [$user, $tenant] = owner(['name' => 'Al-Fares Electronics']);

        $this->actingAs($user)->post('/app/account/delete', ['password' => 'wrong-password', 'confirm_name' => 'Al-Fares Electronics'])
            ->assertSessionHasErrors(['password' => __('That password is not right.')]);
        expect($tenant->fresh()->deletion_requested_at)->toBeNull();

        $this->actingAs($user)->post('/app/account/delete', ['password' => TEST_PASSWORD, 'confirm_name' => 'Al-Fares Electronics'])->assertRedirect('/app');
        expect($tenant->fresh()->deletion_requested_at)->not->toBeNull();
    });
});

describe('what the pages say', function () {
    $notice = 'This account has no password. Confirm that it is you another way to continue.';

    it('asks a person with a password for the password, and says nothing about a missing one', function () use ($notice) {
        [$user] = owner();

        $this->actingAs($user)->get('/app/account/delete')->assertOk()
            ->assertSee('name="password"', false)->assertDontSee($notice);
        $this->actingAs($user)->get('/app/profile')->assertOk()
            ->assertSee('name="current_password"', false)->assertSee(__('Change password'))->assertDontSee($notice);
    });

    it('tells a person without a password to confirm another way, and asks for no password', function () use ($notice) {
        [$user] = passwordlessOwner(api: false);

        $this->actingAs($user)->get('/app/account/delete')->assertOk()
            ->assertSee($notice)->assertDontSee('name="password"', false)->assertSee('name="confirm_name"', false);

        $this->actingAs($user)->get('/app/profile')->assertOk()
            ->assertSee($notice)->assertDontSee('name="current_password"', false)
            ->assertSee('name="password"', false)->assertSee(__('Set password'));
    });
});

describe('signing in with a password', function () {
    it('answers an account with no password exactly like a wrong password', function () {
        $passwordless = User::factory()->socialOnly()->create(['email' => 'social@example.com']);
        [$ordinary] = makeAccount();

        $withoutPassword = $this->postJson('/api/v1/auth/login', ['email' => $passwordless->email, 'password' => TEST_PASSWORD])->assertUnauthorized();
        $wrongPassword = $this->postJson('/api/v1/auth/login', ['email' => $ordinary->email, 'password' => 'Wrong!Passw0rd1'])->assertUnauthorized();

        expect($withoutPassword->json())->toBe($wrongPassword->json())
            ->and($withoutPassword->json('error.code'))->toBe('invalid_credentials')
            ->and($withoutPassword->json('error.message'))->toBe(trans('auth.failed'))
            ->and($passwordless->tokens()->count())->toBe(0);

        // It is a failed sign-in like any other: it goes into the person's history.
        $rows = SignInEvent::query()->where('user_id', $passwordless->id)->get();
        expect($rows)->toHaveCount(1)
            ->and($rows->sole()->outcome)->toBe('failed')
            ->and($rows->sole()->channel)->toBe('app')
            ->and(AuditLog::query()->where('action', 'login.failed')->where('user_id', $passwordless->id)->count())->toBe(1);
    });

    it('never signs such an account in, whatever is typed', function (string $typed) {
        $passwordless = User::factory()->socialOnly()->create(['email' => 'social@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'social@example.com', 'password' => $typed])
            ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
        $this->post('/login', ['email' => 'social@example.com', 'password' => $typed])->assertSessionHasErrors('email');

        $this->assertGuest();
        expect($passwordless->tokens()->count())->toBe(0);
    })->with(['the test password' => [TEST_PASSWORD], 'a hash-looking text' => ['$2y$12$abcdefghijklmnopqrstuuabcdefghijklmnopqrstuvwxyz01234'], 'one character' => ['x']]);
});

describe('a trusted device', function () {
    it('keeps working for a person without a password', function () {
        $user = User::factory()->socialOnly()->withTwoFactor()->create();
        $devices = app(TrustedDevice::class);
        $cookie = $devices->cookieFor($user);

        // The browser sends the cookie back; the signature does not need a password hash to be made or read.
        $request = Request::create('/', 'GET', [], [$cookie->getName() => $cookie->getValue()]);
        expect($cookie->getName())->toBe(TrustedDevice::cookieName($user))
            ->and($devices->trusts($request, $user))->toBeTrue()
            ->and($devices->trustedUntil($request, $user))->not->toBeNull();

        // Not another person's, and not a changed value.
        $other = User::factory()->socialOnly()->withTwoFactor()->create();
        $stranger = Request::create('/', 'GET', [], [TrustedDevice::cookieName($other) => $cookie->getValue()]);
        $tampered = Request::create('/', 'GET', [], [$cookie->getName() => $cookie->getValue().'0']);
        expect($devices->trusts($stranger, $other))->toBeFalse()
            ->and($devices->trusts($tampered, $user))->toBeFalse();

        $devices->trust($user);
        expect(AuditLog::query()->where('action', 'two_factor.device_trusted')->where('user_id', $user->id)->count())->toBe(1);
    });

    it('ends when the person sets a first password, like any change of password', function () {
        addAccountStepUp();
        $user = User::factory()->socialOnly()->withTwoFactor()->create();
        $cookie = app(TrustedDevice::class)->cookieFor($user);
        $request = Request::create('/', 'GET', [], [$cookie->getName() => $cookie->getValue()]);
        expect(app(TrustedDevice::class)->trusts($request, $user))->toBeTrue();

        $this->actingAs($user)->put('/user/password', newPasswordInput())->assertSessionHasNoErrors();

        expect(app(TrustedDevice::class)->trusts($request, $user->fresh()))->toBeFalse();
    });
});

it('keeps an integration token when a phone is signed out with the shared rule', function () {
    $user = User::factory()->create();
    $user->createToken('Pixel', ['app']);
    $integration = $user->createToken('Accounting sync', [TokenController::ABILITY])->accessToken;

    expect($user->appTokens()->count())->toBe(1);

    $user->appTokens()->delete();

    expect($user->tokens()->pluck('id')->all())->toBe([$integration->id]);
});
