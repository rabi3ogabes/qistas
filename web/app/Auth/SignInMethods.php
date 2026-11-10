<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The one place that decides how a person can get into their account, and whether they may give one of those ways up.
 * Every screen and endpoint that removes an e-mail, a phone, a password or a linked Google/Microsoft account asks
 * here first, so an account can never be left that nobody can sign in to.
 *
 * A way in is one that works today, not one that is merely on file:
 *  - password: a password is set and there is something to type it next to, an e-mail or a verified phone. A password
 *    with no identifier cannot be used, so it is not a way in;
 *  - phone: the number has been proved by a code, which is then enough to sign in on its own. A number typed on a
 *    profile and never proved counts for nothing;
 *  - google, microsoft: a linked identity exists. A person has at most one per provider.
 * An e-mail address is never a way in by itself: it is what a password is typed next to.
 *
 * Whether a removal is allowed is answered by working out the ways in for a hypothetical "without it" state, from
 * plain booleans, so asking never changes the model or the database.
 *
 * What it says about a known thing the person does not have (a Google link that was never made, an unverified phone,
 * an e-mail never given): removing it changes nothing, so the answer is the same as for doing nothing, which is yes
 * when some way in works today and no when none does. Callers that only act when there is something to act on are
 * therefore never blocked by an empty slot, and a stranded account is never told that anything is safe to remove.
 *
 * A method it does not know at all is a different thing: a bug in the caller, never a removal. Callers pass the class
 * constants; a typo, a different casing ('Email'), another word ('mobile') or a provider taken unchecked from a request
 * makes canRemove() and assertCanRemove() throw an InvalidArgumentException instead of answering, because answering
 * "yes" to a name nobody checked is how an account gets stranded or a staff member loses their e-mail. The message
 * names the method id only and is not for readers, so it is not translated.
 */
final class SignInMethods
{
    public const PASSWORD = 'password';

    public const EMAIL = 'email';

    public const PHONE = 'phone';

    public const GOOGLE = 'google';

    public const MICROSOFT = 'microsoft';

    /** The linked-identity providers that count, in the order they are listed. */
    private const PROVIDERS = [self::GOOGLE, self::MICROSOFT];

    /**
     * The ways this person can sign in with now, in the fixed order password, phone, google, microsoft.
     * Reads the linked identities from the database on every call, so a link made or removed a moment ago is seen.
     *
     * @return list<string>
     */
    public function for(User $user): array
    {
        return $this->waysIn(
            $user->hasPassword(),
            $user->hasEmail(),
            $user->hasVerifiedPhone(),
            $this->providersOf($user),
        );
    }

    /**
     * With this thing gone, would the person still have at least one way in? Removing the e-mail can break the
     * password (nothing left to type it next to), removing the phone can break the password and the code, and
     * removing the password or a linked account takes away only itself.
     *
     * Platform staff are held to more: their e-mail and password are never removable, whatever else they have. That
     * is checked first, so it holds even for a staff account that somehow has no other way in.
     *
     * @param  string  $method  one of the class constants
     *
     * @throws InvalidArgumentException when $method is not one of the class constants (a bug in the caller)
     */
    public function canRemove(User $user, string $method): bool
    {
        if ($user->isPlatformAdmin() && in_array($method, [self::PASSWORD, self::EMAIL], true)) {
            return false;
        }

        $password = $user->hasPassword();
        $email = $user->hasEmail();
        $phone = $user->hasVerifiedPhone();
        $providers = $this->providersOf($user);

        // Exhaustive over the known methods, and strict about spelling: anything else is refused loudly, not guessed at.
        match ($method) {
            self::PASSWORD => $password = false,
            self::EMAIL => $email = false,
            self::PHONE => $phone = false,
            self::GOOGLE, self::MICROSOFT => $providers = array_values(array_diff($providers, [$method])),
            default => throw new InvalidArgumentException("Unknown sign-in method: {$method}"),
        };

        return $this->waysIn($password, $email, $phone, $providers) !== [];
    }

    /**
     * Refuses, as a validation error on the field being removed, a removal that would leave no way to sign in.
     *
     * @param  string  $method  one of the class constants
     *
     * @throws ValidationException when it would leave no way to sign in
     * @throws InvalidArgumentException when $method is not one of the class constants (a bug in the caller)
     */
    public function assertCanRemove(User $user, string $method): void
    {
        if (! $this->canRemove($user, $method)) {
            throw ValidationException::withMessages([
                $method => __('This is your only way to sign in. Add another first.'),
            ]);
        }
    }

    /**
     * The ways in for a state described by plain facts.
     *
     * @param  list<string>  $providers  the linked identity providers
     * @return list<string>
     */
    private function waysIn(bool $password, bool $email, bool $phone, array $providers): array
    {
        $ways = [];

        if ($password && ($email || $phone)) {
            $ways[] = self::PASSWORD;
        }

        if ($phone) {
            $ways[] = self::PHONE;
        }

        foreach (self::PROVIDERS as $provider) {
            if (in_array($provider, $providers, true)) {
                $ways[] = $provider;
            }
        }

        return $ways;
    }

    /**
     * The providers this person has linked, read fresh from the database: a security decision must not rest on a
     * relation that was loaded earlier in the request and has since changed.
     *
     * @return list<string>
     */
    private function providersOf(User $user): array
    {
        return $user->identities()->pluck('provider')->map(fn ($provider) => (string) $provider)->values()->all();
    }
}
