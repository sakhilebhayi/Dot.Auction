<?php

namespace App\Livewire\Profile;

use App\Models\User;
use Dot\SsoClient\Support\Sso;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Laravel\Jetstream\Http\Livewire\DeleteUserForm as JetstreamDeleteUserForm;

/**
 * EA-3 (H-04): people who sign in through InfoDot were given a random password they never learn, and with central
 * sign-in on there is no local password reset, so Jetstream's "enter your password" made self-service deletion
 * impossible. For them the proof is a recent InfoDot sign-in (made in the last RECENT_MINUTES; the profile page
 * offers "Sign in again") plus typing their email address. Everyone else confirms with their password, as before.
 */
class DeleteUserForm extends JetstreamDeleteUserForm
{
    public const RECENT_MINUTES = 15;

    /** The session key App\Providers\AppServiceProvider stamps on every sign-in. */
    public const SIGNED_IN_AT = 'auth.signed_in_at';

    public string $confirmEmail = '';

    public function confirmUserDeletion()
    {
        $this->confirmEmail = '';

        return parent::confirmUserDeletion();
    }

    public function deleteUser(Request $request, DeletesUsers $deleter, StatefulGuard $auth)
    {
        /** @var User $user */
        $user = Auth::user();

        if (! self::confirmsThroughInfoDot($user)) {
            return parent::deleteUser($request, $deleter, $auth);
        }

        $this->resetErrorBag();

        if (! self::signedInRecently()) {
            throw ValidationException::withMessages([
                'password' => [__('For your security, sign in again through InfoDot, then delete within :minutes minutes.', ['minutes' => self::RECENT_MINUTES])],
            ]);
        }

        if (mb_strtolower(trim($this->confirmEmail)) !== mb_strtolower((string) $user->email)) {
            throw ValidationException::withMessages(['password' => [__('Type your email address exactly as shown to confirm.')]]);
        }

        $deleter->delete($user->fresh());

        $auth->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect(config('fortify.redirects.logout') ?? '/');
    }

    public static function confirmsThroughInfoDot(?User $user): bool
    {
        return $user !== null && Sso::enabled() && filled($user->infodot_user_uuid);
    }

    public static function signedInRecently(): bool
    {
        $at = (int) session()->get(self::SIGNED_IN_AT, 0);

        return $at > 0 && $at >= now()->subMinutes(self::RECENT_MINUTES)->getTimestamp();
    }

    public function render()
    {
        return view('profile.delete-user-form', [
            'throughInfoDot' => self::confirmsThroughInfoDot(Auth::user()),
            'signedInRecently' => self::signedInRecently(),
        ]);
    }
}
