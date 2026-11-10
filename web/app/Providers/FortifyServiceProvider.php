<?php

namespace App\Providers;

use App\Actions\Auth\AuthenticateUser;
use App\Actions\Auth\SkipTwoFactorOnTrustedDevice;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Auth\StepUp;
use App\Http\Responses\NeutralPasswordResetLinkResponse;
use App\Http\Responses\RecordsRegistration;
use App\Http\Responses\RecordsSignIn;
use App\Http\Responses\RemembersTrustedDevice;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One answer for "known email" and "unknown email" alike: the form must not reveal who has an account.
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);
        // A correct code can also remember the browser ("Don't ask again on this device"), and completes a sign-in.
        $this->app->bind(TwoFactorLoginResponse::class, RemembersTrustedDevice::class);
        $this->app->bind(TwoFactorConfirmedResponse::class, RemembersTrustedDevice::class);
        // One sign-in record per real sign-in and sign-up (App\Auth\SignInLog): written from these answers, not from
        // Laravel's login event, which also fires when a remember-me cookie restores a session.
        $this->app->bind(LoginResponse::class, RecordsSignIn::class);
        $this->app->bind(RegisterResponse::class, RecordsRegistration::class);
    }

    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(SkipTwoFactorOnTrustedDevice::class);
        Fortify::authenticateUsing(app(AuthenticateUser::class));

        Fortify::loginView(fn () => view('auth.login'));
        Fortify::registerView(fn () => view('auth.register'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', ['request' => $request]));
        Fortify::verifyEmailView(fn () => view('auth.verify-email'));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        // Which ways this person has to prove it is them: the page shows the password form only for a person who has one.
        Fortify::confirmPasswordView(fn (Request $request) => view('auth.confirm-password', [
            'methods' => ($user = $request->user()) instanceof User ? app(StepUp::class)->methodsFor($user) : [],
        ]));
        // Fortify's own check looks the person up again by e-mail, and with no e-mail on file that finds the first person
        // who has none and checks THEIR password. Ours checks the signed-in person's own (see App\Auth\StepUp).
        Fortify::confirmPasswordsUsing(fn ($user, ?string $password): bool => $user instanceof User
            && app(StepUp::class)->verifyPassword($user, $password));

        $this->rateLimiters();
    }

    private function rateLimiters(): void
    {
        // Per account+address stops guessing one account; per address stops trying many accounts.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(config('qistas.security.login_attempts_per_minute'))
                ->by(Str::transliterate(Str::lower((string) $request->input(Fortify::username())).'|'.$request->ip())),
            Limit::perMinute(20)->by('login-address|'.$request->ip()),
        ]);

        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)
            ->by((string) ($request->session()->get('login.id') ?? $request->ip())));

        // The public instalment calculator is cheap but unauthenticated: one address gets a minute's budget.
        RateLimiter::for('schedule-preview', fn (Request $request) => Limit::perMinute(60)->by('schedule-preview|'.$request->ip()));

        // The REST API (see routes/api.php). Signed-in calls are counted per person, the rest per address.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by('api|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('api-money', fn (Request $request) => Limit::perMinute(60)->by('api-money|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // Deleting an account asks for the password again: a few tries a minute per person, so it cannot be guessed at.
        RateLimiter::for('account-deletion', fn (Request $request) => Limit::perMinute(5)->by('account-deletion|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('api-public', fn (Request $request) => Limit::perMinute(60)->by('api-public|'.$request->ip()));
        // A PDF takes a few seconds to draw: enough for a busy counter, not enough to keep the server drawing.
        RateLimiter::for('documents', fn (Request $request) => Limit::perMinute(30)->by('documents|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        // The page a document's QR code opens: a person checks one or two; nobody needs to try codes one after another.
        RateLimiter::for('verify', fn (Request $request) => Limit::perMinute(20)->by('verify|'.$request->ip()));
        RateLimiter::for('api-register', fn (Request $request) => Limit::perMinute(5)->by('api-register|'.$request->ip()));
        RateLimiter::for('api-login', fn (Request $request) => [
            Limit::perMinute(config('qistas.security.login_attempts_per_minute'))
                ->by('api-login|'.Str::transliterate(Str::lower((string) $request->input('email'))).'|'.$request->ip()),
            Limit::perMinute(20)->by('api-login-address|'.$request->ip()),
        ]);

        // The signed-in contract form asks for a fresh preview as the person types, so it gets a wider budget.
        RateLimiter::for('contract-preview', fn (Request $request) => Limit::perMinute(180)->by('contract-preview|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Applied to every Fortify route (config/fortify.php). Sign-up and reset requests are the expensive
        // or abusable ones, so they get a tight budget.
        RateLimiter::for('auth-forms', fn (Request $request) => match (true) {
            $request->isMethod('POST') && $request->routeIs('register.store') => Limit::perMinute(5)->by('register|'.$request->ip()),
            $request->isMethod('POST') && $request->routeIs('password.email') => Limit::perMinute(5)->by('password-email|'.$request->ip()),
            default => Limit::perMinute(120)->by('auth-forms|'.$request->ip()),
        });
    }
}
