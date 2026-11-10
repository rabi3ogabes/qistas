<?php

namespace App\Auth;

use App\Models\User;

/**
 * The one place that decides whether a signed-in person has proved it is them again: asks every registered
 * StepUpMethod (the container tag `step-up.methods`) which ways this person has, and checks a proof against one of
 * them. A method that does not exist, or that is not offered to the person, never verifies.
 */
final class StepUp
{
    /** @param iterable<StepUpMethod> $methods looked through on every call, so a method added to the tag later is seen */
    public function __construct(private readonly iterable $methods) {}

    /**
     * The ids of the ways this person can prove it is them, in the order the methods are registered.
     *
     * @return list<string>
     */
    public function methodsFor(User $user): array
    {
        $offered = [];

        foreach ($this->methods as $method) {
            if ($method->offeredTo($user) && ! in_array($method->id(), $offered, true)) {
                $offered[] = $method->id();
            }
        }

        return $offered;
    }

    /** Is this proof right for this way? False, never an exception, when there is no such way or it is not this person's. */
    public function verify(User $user, string $method, string $proof): bool
    {
        foreach ($this->methods as $candidate) {
            if ($candidate->id() === $method && $candidate->offeredTo($user) && $candidate->verify($user, $proof)) {
                return true;
            }
        }

        return false;
    }

    /** The password way, for the screens that only know a password field (a missing field is a wrong password). */
    public function verifyPassword(User $user, ?string $password): bool
    {
        return $password !== null && $this->verify($user, 'password', $password);
    }
}
