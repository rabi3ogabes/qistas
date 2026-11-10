<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Sets the new password. Getting here took the link we sent to the person's e-mail, so two things follow:
     *  - the mailbox is theirs, and the e-mail counts as confirmed from now on;
     *  - whoever knew the old password (or kept a phone signed in with it) must not stay in: every phone the person is
     *    signed in on is signed out, and they sign in again with the new password. An access token made on purpose for
     *    an integration is left alone.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        DB::transaction(function () use ($user, $input): void {
            $user->forceFill(['password' => $input['password']]);

            if ($user->hasEmail() && $user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()]);
            }

            $user->save();
            $user->appTokens()->delete();
        });
    }
}
