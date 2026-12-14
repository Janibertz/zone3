<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Rules\PushEndpoint;
use App\Services\WebPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PushSubscriptionController extends Controller
{
    /**
     * Save a new push subscription from the browser.
     */
    public function store(Request $request)
    {
        $request->validate([
            'endpoint'   => ['required', 'string', new PushEndpoint],
            'public_key' => 'required|string|max:255',
            'auth_token' => 'required|string|max:255',
        ]);

        $user = Auth::user();

        PushSubscription::updateOrCreate(
            ['endpoint' => $request->endpoint],
            [
                'user_id'    => $user->id,
                'public_key' => $request->public_key,
                'auth_token' => $request->auth_token,
                'user_agent' => $request->userAgent(),
            ]
        );

        // Enable push notifications for this user
        $user->update(['push_notifications_enabled' => true]);

        return response()->json(['ok' => true]);
    }

    /**
     * Gerätetoken aus einer App: iOS (APNs, Hex) oder Android (Firebase,
     * `platform = android`). Ältere iOS-Builds schicken keine Plattform.
     * Dasselbe Token kann nach einem Kontowechsel auf dem Gerät einem anderen
     * Athleten gehören — es wandert dann mit, statt beiden Pushs zu schicken.
     */
    public function storeNative(Request $request)
    {
        $android = $request->input('platform') === 'android';

        $request->validate([
            'platform' => ['nullable', 'in:ios,android'],
            'token'    => $android
                // Firebase-Token: Buchstaben, Ziffern, ":", "-", "_"
                ? ['required', 'string', 'min:20', 'max:512', 'regex:/^[A-Za-z0-9_:\-]+$/']
                : ['required', 'string', 'max:200', 'regex:/^[0-9a-fA-F]+$/'],
        ]);

        $user  = Auth::user();
        // Ein APNs-Token ist Hex und wird klein gespeichert; ein
        // Firebase-Token unterscheidet Groß und Klein.
        $token = $android ? $request->token : strtolower($request->token);

        PushSubscription::updateOrCreate(
            ['endpoint' => $token],
            [
                'user_id'    => $user->id,
                'kind'       => $android ? PushSubscription::KIND_FCM : PushSubscription::KIND_APNS,
                'public_key' => null,
                'auth_token' => null,
                'user_agent' => $request->userAgent(),
            ]
        );

        $user->update(['push_notifications_enabled' => true]);

        return response()->json(['ok' => true]);
    }

    /**
     * Remove a push subscription (when user unsubscribes in browser).
     */
    public function destroy(Request $request)
    {
        $request->validate(['endpoint' => 'required|string']);

        PushSubscription::where('user_id', Auth::id())
            ->whereIn('endpoint', [$request->endpoint, strtolower($request->endpoint)])
            ->delete();

        // If no subscriptions left, mark push as disabled
        if (Auth::user()->pushSubscriptions()->count() === 0) {
            Auth::user()->update(['push_notifications_enabled' => false]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Update notification preferences.
     */
    public function updateSettings(Request $request)
    {
        $request->validate([
            'wellbeing_reminder_time' => 'nullable|date_format:H:i',
            'notify_threshold_pace'   => 'boolean',
            'notify_plan_updated'     => 'boolean',
            'notify_monthly_review'   => 'boolean',
            'notify_coach_checkins'   => 'boolean',
        ]);

        Auth::user()->update($request->only([
            'wellbeing_reminder_time',
            'notify_threshold_pace',
            'notify_plan_updated',
            'notify_monthly_review',
            'notify_coach_checkins',
        ]));

        return response()->json(['ok' => true]);
    }

    /**
     * Send a test push to the current user.
     */
    public function test(WebPushService $webPush)
    {
        $user = Auth::user();

        if ($user->pushSubscriptions()->count() === 0) {
            return response()->json(['error' => 'Keine aktive Push-Subscription gefunden.'], 422);
        }

        try {
            $webPush->sendTest($user);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Push test failed: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return response()->json(['error' => $e->getMessage()], 500);
        }

        return response()->json(['ok' => true]);
    }
}
