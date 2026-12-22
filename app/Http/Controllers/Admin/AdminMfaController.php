<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Auth\AdminMfa;
use App\Services\Auth\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Einrichten und Abfragen des zweiten Faktors für den Admin-Bereich.
 * Die Routen stehen hinter `auth` + `admin`, aber nicht hinter `admin.mfa`.
 */
class AdminMfaController extends Controller
{
    /** QR-Code und Schlüssel. Das Geheimnis liegt bis zur Bestätigung nur in der Session. */
    public function setup(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if (AdminMfa::isSetUp($user)) {
            return redirect()->route('admin.mfa.challenge');
        }

        $secret = $request->session()->get(AdminMfa::PENDING_KEY);
        if (! is_string($secret) || $secret === '') {
            $secret = Totp::secret();
            $request->session()->put(AdminMfa::PENDING_KEY, $secret);
        }

        return Inertia::render('Admin/Mfa/Setup', [
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'uri'    => Totp::uri($secret, $user->email),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();

        if (AdminMfa::isSetUp($user)) {
            return redirect()->route('admin.mfa.challenge');
        }

        $secret = $request->session()->get(AdminMfa::PENDING_KEY);
        $step = is_string($secret) ? Totp::verify($secret, $request->string('code')) : null;

        if ($step === null) {
            AdminMfa::log('Admin-MFA: Einrichtung mit falschem Code', $request, $user, level: 'warning');

            return back()->withErrors(['code' => 'Der Code passt nicht. Prüfe die Uhrzeit am Handy und nimm den aktuellen Code.']);
        }

        $codes = AdminMfa::confirm($user, $secret, $step);
        $request->session()->forget(AdminMfa::PENDING_KEY);
        $request->session()->put(AdminMfa::NEW_CODES_KEY, $codes);
        AdminMfa::trust($user);
        AdminMfa::log('Admin-MFA eingerichtet', $request, $user, level: 'warning');

        return redirect()->route('admin.mfa.codes');
    }

    /** Die Notfall-Codes, genau einmal nach der Einrichtung. */
    public function codes(Request $request): Response|RedirectResponse
    {
        $codes = $request->session()->pull(AdminMfa::NEW_CODES_KEY);
        if (! is_array($codes)) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/Mfa/Codes', [
            'codes'    => $codes,
            'continue' => $request->session()->pull(AdminMfa::INTENDED_KEY) ?? route('admin.dashboard'),
        ]);
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if (! AdminMfa::isSetUp($user)) {
            return redirect()->route('admin.mfa.setup');
        }
        if (AdminMfa::trusted($request, $user)) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/Mfa/Challenge', [
            'recoveryLeft' => AdminMfa::remainingRecoveryCodes($user),
            'hours'        => AdminMfa::TRUST_HOURS,
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();

        $how = AdminMfa::check($user, $request->string('code'));
        if ($how === null) {
            AdminMfa::log('Admin-MFA: falscher Code', $request, $user, level: 'warning');

            return back()->withErrors(['code' => 'Der Code passt nicht.']);
        }

        AdminMfa::trust($user);
        $request->session()->regenerate();
        AdminMfa::log(
            $how === 'recovery' ? 'Admin-MFA: Notfall-Code benutzt' : 'Admin-MFA bestätigt',
            $request, $user,
            ['recovery_left' => AdminMfa::remainingRecoveryCodes($user)],
            $how === 'recovery' ? 'warning' : 'info',
        );

        $to = $request->session()->pull(AdminMfa::INTENDED_KEY) ?? route('admin.dashboard');

        return redirect()->to($to)->with(
            'success',
            $how === 'recovery' ? 'Notfall-Code benutzt. Noch '.AdminMfa::remainingRecoveryCodes($user).' übrig.' : null,
        );
    }
}
