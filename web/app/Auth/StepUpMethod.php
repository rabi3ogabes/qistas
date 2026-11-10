<?php

namespace App\Auth;

use App\Models\User;

/**
 * One way a signed-in person proves it is still them before something serious (opening the security area, deleting
 * an account): their password, a code texted to their phone, signing in again with Google or Microsoft. Each way is
 * a class added to the container's `step-up.methods` tag; App\Auth\StepUp asks them all.
 */
interface StepUpMethod
{
    /** A short name the screens and the API send back, such as 'password'. Unique among the methods. */
    public function id(): string;

    /** Can this person use this way at all (a password needs one to be set)? */
    public function offeredTo(User $user): bool;

    /** Is the proof right? Called only for a person the method is offered to; false for anything wrong, never an exception. */
    public function verify(User $user, string $proof): bool;
}
