<?php

namespace App\Actions\Fortify;

use App\Auth\StepUp;
use App\Models\User;
use App\Support\Audit;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * A person who has a password changes it by typing the current one. A person who has none (they sign in with a
     * phone code, Google or Microsoft) sets their first one after proving it is them another way (App\Auth\StepUp):
     * `step_up_method` and `step_up_proof`. Being signed in is not proof enough to hand someone a way into the account.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        if (! $user->hasPassword()) {
            $this->setFirstPassword($user, $input);

            return;
        }

        // Checked against this person's own password, so it works the same from the website and from the app.
        Validator::make($input, [
            'current_password' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                if (! is_string($value) || ! Hash::check($value, (string) $user->password)) {
                    $fail(__('The provided password does not match your current password.'));
                }
            }],
            'password' => $this->passwordRules(),
        ])->validateWithBag('updatePassword');

        $user->forceFill(['password' => $input['password']])->save();
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private function setFirstPassword(User $user, array $input): void
    {
        // The new password's rules come first: a proof that can be used only once (a texted code) is not spent on a
        // password that was going to be refused anyway.
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validateWithBag('updatePassword');

        $method = $input['step_up_method'] ?? null;
        $proof = $input['step_up_proof'] ?? null;

        // Asked for at this moment, not kept: the methods Parts B and C add to the tag are seen without a restart, and
        // Fortify keeps one instance of this class for the whole process.
        if (! is_string($method) || ! is_string($proof) || ! app(StepUp::class)->verify($user, $method, $proof)) {
            throw ValidationException::withMessages(['step_up_proof' => __('We could not confirm it is you.')])->errorBag('updatePassword');
        }

        DB::transaction(function () use ($user, $input): void {
            $user->forceFill(['password' => $input['password']])->save();

            // That it happened, never what the password is.
            Audit::record('account.password_set', userId: $user->id);
        });
    }
}
