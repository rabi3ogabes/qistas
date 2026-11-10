<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            // The model's `hashed` cast hashes this once; a plain string keeps factories fast and explicit.
            'password' => 'S3cure!Passw0rd',
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(['email_verified_at' => null]);
    }

    public function suspended(): static
    {
        return $this->state(['status' => 'suspended']);
    }

    /** A person who signs in without an e-mail address (a phone number, Google or Microsoft). */
    public function emailless(): static
    {
        return $this->state(['email' => null, 'email_verified_at' => null]);
    }

    /** A person who has no password. */
    public function withoutPassword(): static
    {
        return $this->state(['password' => null]);
    }

    /** A person whose phone number a text-message code has proved. phone is the same number, as it is shown. */
    public function withVerifiedPhone(string $e164 = '+966501234567'): static
    {
        return $this->state([
            'phone' => $e164,
            'phone_e164' => $e164,
            'phone_verified_at' => now(),
        ]);
    }

    /** A person who signs in with their phone number: no e-mail, a verified phone, the password kept. */
    public function phoneOnly(string $e164 = '+966501234567'): static
    {
        return $this->emailless()->withVerifiedPhone($e164);
    }

    /** A person who signs in only through another service: no e-mail, no password, one identity at the provider. */
    public function socialOnly(string $provider = 'google'): static
    {
        return $this->emailless()->withoutPassword()->afterCreating(function (User $user) use ($provider): void {
            $user->identities()->create([
                'provider' => $provider,
                'subject' => 'subject-'.Str::lower(Str::random(21)),
            ]);
        });
    }

    public function platformAdmin(string $role = 'admin'): static
    {
        return $this->state(['platform_role' => $role]);
    }

    /** A user whose second factor is set up and confirmed. Recovery codes are recovery-code-1 and -2. */
    public function withTwoFactor(): static
    {
        return $this->state(fn () => [
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1', 'recovery-code-2'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
