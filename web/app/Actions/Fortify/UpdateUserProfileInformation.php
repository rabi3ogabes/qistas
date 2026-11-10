<?php

namespace App\Actions\Fortify;

use App\Auth\SignInMethods;
use App\Models\User;
use App\Rules\PhoneNumber;
use App\Support\Audit;
use App\Support\Digits;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as Checks;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

/**
 * A person's own details: name, e-mail, phone and language, from the profile page, the app or Fortify's route. A field
 * that is not sent stays as it is. The activity log notes which fields changed, never their values.
 *
 * The e-mail is optional, because a person may sign in with a phone number, Google or Microsoft instead:
 *  - not sent: left as it is (an old app always sends the current one, a new app may leave it out);
 *  - sent blank (an empty string, spaces or null): removed, stored as NULL and no longer confirmed, unless it is the
 *    only way the person can sign in (App\Auth\SignInMethods decides). For a person who has none it changes nothing;
 *  - sent and different: checked, stored in lower case, unconfirmed until the link sent to it is followed;
 *  - sent and the same (in any case): left alone, with no new link.
 * A phone number a text-message code has proved cannot be retyped here; it is changed where the sign-in methods are.
 */
class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    public function __construct(private readonly SignInMethods $signInMethods) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        $input['name'] = trim((string) ($input['name'] ?? ''));

        // Only text can be a blank or an address. Anything else a client sends (a number, a list) is a mistake to report,
        // never a request to remove the e-mail, so it is kept as it came and fails the rules below.
        $emailSent = array_key_exists('email', $input);
        $email = $emailSent ? $input['email'] : null;
        $email = $email === null || is_string($email) ? mb_strtolower(trim((string) $email)) : $email;
        $current = $user->email === null ? null : mb_strtolower($user->email);
        $removingEmail = $emailSent && $email === '' && $current !== null;
        $changingEmail = $emailSent && $email !== '' && $email !== $current;
        if ($emailSent) {
            $input['email'] = $email;
        }

        $phoneSent = array_key_exists('phone', $input);
        if ($phoneSent) {
            $input['phone'] = self::phone($input['phone']);
        }
        $phoneLocked = $phoneSent && $user->hasVerifiedPhone() && $input['phone'] !== self::phone($user->phone);

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', new PhoneNumber],
            'locale' => ['nullable', 'string', Rule::in(config('qistas.locales'))],
        ];
        if ($changingEmail) {
            $rules['email'] = ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users')->ignore($user->id)];
        }
        if ($phoneLocked) {
            // The reason below says more than "enter a valid phone number" would.
            unset($rules['phone']);
        }

        $validator = Validator::make($input, $rules);
        $validator->after(function (Checks $validator) use ($user, $removingEmail, $phoneLocked): void {
            if ($removingEmail) {
                try {
                    $this->signInMethods->assertCanRemove($user, SignInMethods::EMAIL);
                } catch (ValidationException $refusal) {
                    // The refusal is filed under the method's id, which is also the form field's name.
                    foreach ($refusal->errors()[SignInMethods::EMAIL] ?? [] as $message) {
                        $validator->errors()->add('email', $message);
                    }
                }
            }

            if ($phoneLocked) {
                $validator->errors()->add('phone', __('Your phone number is verified. Change it under Sign-in methods.'));
            }
        });
        $validator->validateWithBag('updateProfileInformation');

        // Only what was sent is touched, so a field that was not sent can never show up as changed.
        $attributes = ['name' => $input['name']];
        if ($phoneSent) {
            $attributes['phone'] = $input['phone'];
        }
        if (is_string($input['locale'] ?? null) && $input['locale'] !== '') {
            $attributes['locale'] = $input['locale'];
        }
        if ($removingEmail || $changingEmail) {
            $attributes['email'] = $removingEmail ? null : $email;
            // A removed address proves nothing, and a new one has not been proven yet.
            $attributes['email_verified_at'] = null;
        }

        $user->forceFill($attributes);

        $changed = array_keys($user->getDirty());
        $user->save();

        $fields = array_values(array_intersect(['name', 'email', 'phone', 'locale'], $changed));
        if ($fields !== []) {
            Audit::record('profile.updated', $user, ['fields' => $fields], userId: $user->id);
        }

        if ($changingEmail) {
            $user->sendEmailVerificationNotification();
        }
    }

    /** A phone number as it is compared and stored: Arabic digits as ASCII, trimmed, null when blank. */
    private static function phone(mixed $value): ?string
    {
        $phone = trim(Digits::toAscii((string) $value));

        return $phone === '' ? null : $phone;
    }
}
