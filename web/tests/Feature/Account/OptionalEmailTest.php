<?php

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\VerifyEmailQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/*
| The e-mail on a profile is optional. A person who signs in with a phone number (or Google, or Microsoft) may have none:
|  - not sent at all  -> left as it is (an old app always sends the current one; a new app may leave it out);
|  - sent blank       -> removed, stored as NULL (never ''), unless that is the person's only way in;
|  - sent, different  -> checked, stored lower-cased, unconfirmed, and a link is sent;
|  - sent, the same   -> nothing happens.
| A phone number a code has proved cannot be retyped here.
*/

const ONLY_WAY_IN = 'This is your only way to sign in. Add another first.';
const PHONE_IS_VERIFIED = 'Your phone number is verified. Change it under Sign-in methods.';

/** The names of the profile fields the activity log noted for the person's profile saves, in the order written. */
function profileFieldsLogged(): array
{
    return AuditLog::query()->where('action', 'profile.updated')->orderBy('created_at')->get()
        ->map(fn (AuditLog $row) => $row->changes['fields'] ?? [])->all();
}

describe('on the profile form and Fortify’s route', function () {
    it('saves a profile for a person who has no e-mail', function () {
        $user = User::factory()->phoneOnly()->create();

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'Huda Saleh', 'email' => ''])
            ->assertSessionHasNoErrors();

        expect($user->fresh())->name->toBe('Huda Saleh')->email->toBeNull()->phone->toBe('+966501234567');
        // NULL, not an empty string: only NULL is "no e-mail" to the unique index.
        expect(DB::table('users')->where('id', $user->id)->value('email'))->toBeNull();
    });

    it('does not collide when two people save a blank e-mail', function () {
        $first = User::factory()->phoneOnly('+966501234567')->create();
        $second = User::factory()->phoneOnly('+966507654321')->create();

        $this->actingAs($first)->put('/user/profile-information', ['name' => 'First', 'email' => ''])->assertSessionHasNoErrors();
        $this->actingAs($second)->put('/user/profile-information', ['name' => 'Second', 'email' => ''])->assertSessionHasNoErrors();

        expect($first->fresh())->name->toBe('First')->email->toBeNull()
            ->and($second->fresh())->name->toBe('Second')->email->toBeNull()
            ->and(User::query()->whereNull('email')->count())->toBe(2);
    });

    it('leaves the e-mail alone when none is sent', function () {
        Notification::fake();
        $user = User::factory()->create(['email' => 'keep@example.com', 'locale' => 'en']);
        $verifiedAt = $user->email_verified_at;

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'Huda Saleh', 'locale' => 'ar'])
            ->assertSessionHasNoErrors();

        expect($user->fresh())->name->toBe('Huda Saleh')->locale->toBe('ar')->email->toBe('keep@example.com')
            ->and($user->fresh()->email_verified_at->equalTo($verifiedAt))->toBeTrue();
        Notification::assertNothingSent();
    });

    it('leaves a missing e-mail missing when none is sent', function () {
        $user = User::factory()->phoneOnly()->create();

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'Huda Saleh'])->assertSessionHasNoErrors();

        expect($user->fresh())->name->toBe('Huda Saleh')->email->toBeNull();
    });

    it('refuses to blank the only way in', function () {
        Notification::fake();
        $user = User::factory()->create(['email' => 'keep@example.com', 'name' => 'Old Name']);

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'New Name', 'email' => ''])
            ->assertSessionHasErrorsIn('updateProfileInformation', ['email' => ONLY_WAY_IN]);

        // Nothing of the form was saved, and the address is still confirmed.
        expect($user->fresh())->email->toBe('keep@example.com')->name->toBe('Old Name')->email_verified_at->not->toBeNull();
        expect(profileFieldsLogged())->toBe([]);
    });

    it('lets a person with a verified phone remove the e-mail', function () {
        Notification::fake();
        $user = User::factory()->withVerifiedPhone()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->put('/user/profile-information', ['name' => $user->name, 'email' => ''])
            ->assertSessionHasNoErrors();

        // Unverified as well, so a later e-mail is not taken as already proved.
        expect($user->fresh())->email->toBeNull()->email_verified_at->toBeNull()->phone->toBe('+966501234567');
        expect(DB::table('users')->where('id', $user->id)->value('email'))->toBeNull();
        Notification::assertNothingSent();
    });

    it('notes the removal in the activity log without the address', function () {
        $user = User::factory()->withVerifiedPhone()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->put('/user/profile-information', ['name' => $user->name, 'email' => '']);

        $row = AuditLog::query()->where('action', 'profile.updated')->sole();
        expect($row->changes['fields'])->toBe(['email'])
            ->and(json_encode($row->changes))->not->toContain('old@example.com');
    });

    it('asks an account that had no e-mail to confirm the one it adds', function () {
        Notification::fake();
        $user = User::factory()->phoneOnly()->create();

        $this->actingAs($user)->put('/user/profile-information', ['name' => $user->name, 'email' => 'New@Example.com'])
            ->assertSessionHasNoErrors();

        expect($user->fresh())->email->toBe('new@example.com')->email_verified_at->toBeNull();
        Notification::assertSentTo($user->fresh(), VerifyEmailQueued::class);
        Notification::assertCount(1);
    });

    it('refuses an e-mail that belongs to someone else, even to a person who had none', function () {
        Notification::fake();
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->phoneOnly()->create();

        $this->actingAs($user)->put('/user/profile-information', ['name' => $user->name, 'email' => 'TAKEN@example.com'])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        expect($user->fresh()->email)->toBeNull();
        Notification::assertNothingSent();
    });

    it('checks a new e-mail is an address', function () {
        $user = User::factory()->phoneOnly()->create();

        $this->actingAs($user)->put('/user/profile-information', ['name' => $user->name, 'email' => 'not-an-email'])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        expect($user->fresh()->email)->toBeNull();
    });

    it('treats the same e-mail, in any case, as no change at all', function () {
        Notification::fake();
        $user = User::factory()->create(['email' => 'keep@example.com']);
        $verifiedAt = $user->email_verified_at;

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'Huda Saleh', 'email' => '  KEEP@Example.com '])
            ->assertSessionHasNoErrors();

        // No uniqueness error against themself, no new confirmation.
        expect($user->fresh())->name->toBe('Huda Saleh')->email->toBe('keep@example.com')
            ->and($user->fresh()->email_verified_at->equalTo($verifiedAt))->toBeTrue();
        Notification::assertNothingSent();
        expect(profileFieldsLogged())->toBe([['name']]);
    });

    it('never lets platform staff lose their e-mail', function () {
        $staff = User::factory()->platformAdmin()->withVerifiedPhone()->create(['email' => 'staff@example.com']);

        $this->actingAs($staff)->put('/user/profile-information', ['name' => $staff->name, 'email' => ''])
            ->assertSessionHasErrorsIn('updateProfileInformation', ['email' => ONLY_WAY_IN]);

        expect($staff->fresh()->email)->toBe('staff@example.com');
    });

    it('keeps a verified phone number from being retyped on the profile', function () {
        $user = User::factory()->withVerifiedPhone('+966501234567')->create(['name' => 'Old Name']);

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'New Name', 'email' => $user->email, 'phone' => '+966509999999'])
            ->assertSessionHasErrorsIn('updateProfileInformation', ['phone' => PHONE_IS_VERIFIED]);

        // Clearing it is a change as well.
        $this->actingAs($user)->put('/user/profile-information', ['name' => 'New Name', 'email' => $user->email, 'phone' => ''])
            ->assertSessionHasErrorsIn('updateProfileInformation', ['phone' => PHONE_IS_VERIFIED]);

        expect($user->fresh())->phone->toBe('+966501234567')->phone_e164->toBe('+966501234567')->name->toBe('Old Name')
            ->and($user->fresh()->hasVerifiedPhone())->toBeTrue();
    });

    it('accepts the verified phone number sent back as it is, however it is typed', function (string $sent) {
        $user = User::factory()->withVerifiedPhone('+966501234567')->create();

        $this->actingAs($user)->put('/user/profile-information', ['name' => 'New Name', 'email' => $user->email, 'phone' => $sent])
            ->assertSessionHasNoErrors();

        expect($user->fresh())->name->toBe('New Name')->phone->toBe('+966501234567');
    })->with([
        'as shown' => ['+966501234567'],
        'with spaces around it' => ['  +966501234567 '],
        'in Arabic-Indic digits' => ['+٩٦٦٥٠١٢٣٤٥٦٧'],
    ]);

    it('lets a phone that no code has proved be retyped', function () {
        $user = User::factory()->emailless()->create(['phone' => '0551112201']);

        $this->actingAs($user)->put('/user/profile-information', ['name' => $user->name, 'phone' => '0551112299'])
            ->assertSessionHasNoErrors();

        expect($user->fresh()->phone)->toBe('0551112299');
    });
});

describe('the action itself', function () {
    it('reads every kind of blank e-mail as "remove it"', function (mixed $blank) {
        $user = User::factory()->withVerifiedPhone()->create(['email' => 'old@example.com']);

        app(UpdateUserProfileInformation::class)->update($user, ['name' => $user->name, 'email' => $blank]);

        expect(DB::table('users')->where('id', $user->id)->value('email'))->toBeNull();
    })->with([
        'an empty string' => [''],
        'spaces' => ['   '],
        'null' => [null],
    ]);

    it('does not read a missing e-mail key as a blank', function () {
        $user = User::factory()->create(['email' => 'keep@example.com']);

        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Huda Saleh']);

        expect($user->fresh()->email)->toBe('keep@example.com');
    });

    it('never reads something that is not text as a blank', function (mixed $notText) {
        $user = User::factory()->withVerifiedPhone()->create(['email' => 'keep@example.com']);

        expect(fn () => app(UpdateUserProfileInformation::class)->update($user, ['name' => $user->name, 'email' => $notText]))
            ->toThrow(ValidationException::class);

        expect($user->fresh()->email)->toBe('keep@example.com');
    })->with([
        'false' => [false],
        'zero' => [0],
        'an empty list' => [[]],
        'a list of addresses' => [['other@example.com']],
    ]);

    it('files the refusal under the e-mail field of the profile’s own error bag', function () {
        $user = User::factory()->create(['email' => 'keep@example.com']);

        try {
            app(UpdateUserProfileInformation::class)->update($user, ['name' => $user->name, 'email' => null]);
            $this->fail('A blank e-mail was accepted for a person who can only sign in with it.');
        } catch (ValidationException $e) {
            expect($e->errorBag)->toBe('updateProfileInformation')
                ->and($e->errors())->toBe(['email' => [ONLY_WAY_IN]]);
        }
    });

    it('reports every mistake at once', function () {
        $user = User::factory()->withVerifiedPhone()->create(['email' => 'old@example.com']);

        try {
            app(UpdateUserProfileInformation::class)->update($user, ['name' => '', 'email' => 'not-an-email', 'phone' => '+966509999999']);
            $this->fail('A profile with three mistakes was accepted.');
        } catch (ValidationException $e) {
            expect(array_keys($e->errors()))->toEqualCanonicalizing(['name', 'email', 'phone']);
        }
    });

    it('says nothing about a blank e-mail for a person who has none, whatever else they have', function () {
        // Nothing to remove, so nothing to refuse: a blank is the same as leaving it out.
        $user = User::factory()->emailless()->create(['phone' => '0551112201']);

        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Huda Saleh', 'email' => '']);

        expect($user->fresh())->name->toBe('Huda Saleh')->email->toBeNull();
    });
});

describe('the profile page', function () {
    it('saves, says so plainly, and does not talk about a link when the e-mail was removed', function () {
        [$owner] = makeAccount(['email' => 'old@example.com', 'phone' => '+966501234567', 'phone_e164' => '+966501234567', 'phone_verified_at' => now()]);

        $this->actingAs($owner)->put('/app/profile', ['name' => $owner->name, 'email' => ''])
            ->assertRedirect('/app/profile')->assertSessionHas('status', 'Your details are saved.');

        expect($owner->fresh()->email)->toBeNull();
    });

    it('says a link was sent when a new e-mail is added or changed', function () {
        Notification::fake();
        [$owner] = makeAccount(['email' => null, 'email_verified_at' => null, 'phone' => '+966501234567', 'phone_e164' => '+966501234567', 'phone_verified_at' => now()]);

        $this->actingAs($owner)->put('/app/profile', ['name' => $owner->name, 'email' => 'New@Example.com'])
            ->assertSessionHas('status', 'Your details are saved. We sent a link to your new e-mail to confirm it.');

        $this->actingAs($owner)->put('/app/profile', ['name' => $owner->name, 'email' => 'newer@example.com'])
            ->assertSessionHas('status', 'Your details are saved. We sent a link to your new e-mail to confirm it.');
        Notification::assertSentToTimes($owner->fresh(), VerifyEmailQueued::class, 2);
    });

    it('does not say a link was sent when the e-mail was not touched', function () {
        Notification::fake();
        [$owner] = owner();

        $this->actingAs($owner)->put('/app/profile', ['name' => 'Huda Saleh', 'email' => $owner->email])
            ->assertSessionHas('status', 'Your details are saved.');
        $this->actingAs($owner)->put('/app/profile', ['name' => 'Huda Saleh'])
            ->assertSessionHas('status', 'Your details are saved.');
        Notification::assertNothingSent();
    });

    it('keeps the form’s mistakes together when the e-mail is the only way in', function () {
        [$owner] = owner();

        $this->actingAs($owner)->from('/app/profile')->put('/app/profile', ['name' => $owner->name, 'email' => ''])
            ->assertRedirect('/app/profile')
            ->assertSessionHasErrorsIn('updateProfileInformation', ['email' => ONLY_WAY_IN]);
        $this->actingAs($owner)->get('/app/profile')->assertSee($owner->email);
    });

    it('offers the e-mail as optional and shows no confirmed badge to a person who has none', function () {
        [$owner] = makeAccount(['email' => null, 'email_verified_at' => null, 'phone' => '+966501234567', 'phone_e164' => '+966501234567', 'phone_verified_at' => now()]);

        $page = $this->actingAs($owner)->get('/app/profile')->assertOk()
            ->assertSee('Email (optional)')
            ->assertDontSee('E-mail confirmed')->assertDontSee('E-mail not confirmed yet')
            ->getContent();

        preg_match('/<input[^>]*id="f-email"[^>]*>/', $page, $field);
        expect($field)->not->toBe([])
            ->and($field[0])->not->toContain('required');
    });

    it('still shows whether an e-mail is confirmed to a person who has one', function () {
        [$confirmed] = owner();
        [$unconfirmed] = makeAccount(['email_verified_at' => null]);

        $this->actingAs($confirmed)->get('/app/profile')->assertSee('E-mail confirmed')->assertDontSee('E-mail not confirmed yet');
        $this->actingAs($unconfirmed)->get('/app/profile')->assertSee('E-mail not confirmed yet')->assertDontSee('E-mail confirmed');
    });
});

describe('in the app', function () {
    it('keeps an old app working: it sends its current e-mail with every save', function () {
        Notification::fake();
        [$owner] = apiOwner();

        $this->putJson('/api/v1/me', ['name' => 'Huda Saleh', 'email' => $owner->email, 'phone' => '0551112201', 'locale' => 'fr'])->assertOk()
            ->assertJsonPath('data.user.name', 'Huda Saleh')
            ->assertJsonPath('data.user.email', $owner->email)
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonPath('data.user.locale', 'fr');

        Notification::assertNothingSent();
    });

    it('leaves the e-mail alone when the app does not send one', function () {
        [$owner] = apiOwner();

        $this->putJson('/api/v1/me', ['name' => 'Huda Saleh'])->assertOk()
            ->assertJsonPath('data.user.name', 'Huda Saleh')
            ->assertJsonPath('data.user.email', $owner->email)
            ->assertJsonPath('data.user.email_verified', true);
    });

    it('answers 422, not 500, when a blank would remove the only way in', function (mixed $blank) {
        [$owner] = apiOwner();

        $this->putJson('/api/v1/me', ['name' => $owner->name, 'email' => $blank])->assertStatus(422)
            ->assertJsonValidationErrors(['email' => ONLY_WAY_IN], 'error.fields');

        expect($owner->fresh()->email)->toBe($owner->email);
    })->with([
        'null' => [null],
        'an empty string' => [''],
    ]);

    it('lets the app remove the e-mail of a person who can still sign in with a verified phone', function () {
        [$owner] = apiOwner();
        $owner->forceFill(['phone' => '+966501234567', 'phone_e164' => '+966501234567', 'phone_verified_at' => now()])->save();

        $this->putJson('/api/v1/me', ['name' => $owner->name, 'email' => null])->assertOk()
            ->assertJsonPath('data.user.email', null)
            ->assertJsonPath('data.user.email_verified', false)
            ->assertJsonPath('data.user.phone', '+966501234567');

        expect(DB::table('users')->where('id', $owner->id)->value('email'))->toBeNull();
    });

    it('answers 422 when the app retypes a verified phone number', function () {
        [$owner] = apiOwner();
        $owner->forceFill(['phone' => '+966501234567', 'phone_e164' => '+966501234567', 'phone_verified_at' => now()])->save();

        $this->putJson('/api/v1/me', ['name' => $owner->name, 'email' => $owner->email, 'phone' => '0551112201'])->assertStatus(422)
            ->assertJsonValidationErrors(['phone' => PHONE_IS_VERIFIED], 'error.fields');

        expect($owner->fresh()->phone)->toBe('+966501234567');
    });
});
