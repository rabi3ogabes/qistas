<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** The password: offered to a person who has one, checked against their own hash and nobody else's. */
final class PasswordStepUp implements StepUpMethod
{
    public function id(): string
    {
        return 'password';
    }

    public function offeredTo(User $user): bool
    {
        return $user->hasPassword();
    }

    public function verify(User $user, string $proof): bool
    {
        // A person with no password has no hash to check: hashing against null is an error, and the answer is no.
        return $user->hasPassword() && Hash::check($proof, (string) $user->password);
    }
}
