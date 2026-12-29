<?php

use App\Http\Controllers\Admin\AdminAiLogController;
use App\Http\Controllers\Admin\AdminActivityController;
use App\Http\Controllers\Admin\AdminAiCostController;
use App\Http\Controllers\Admin\AdminInboxController;
use App\Http\Controllers\Admin\AdminInstagramController;
use App\Http\Controllers\Admin\AdminMoreController;
use App\Http\Controllers\Admin\AdminPushController;
use App\Http\Controllers\Admin\AdminCoachController;
use App\Http\Controllers\Admin\AdminCorosProbeController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminImpersonationController;
use App\Http\Controllers\Admin\AdminContactMessageController;
use App\Http\Controllers\Admin\AdminInvitationController;
use App\Http\Controllers\Admin\AdminNewsletterController;
use App\Http\Controllers\Admin\AdminOnboardingTextController;
use App\Http\Controllers\Admin\AdminSettingsController;
use App\Http\Controllers\Admin\AdminStrengthExerciseController;
use App\Http\Controllers\Admin\AdminSupportController;
use App\Http\Controllers\Admin\AdminSystemController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminWorkoutController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin/dashboard');

Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

// Umbau 18.11.2026: Postfach, Mehr, Push senden, KI-Kosten.
Route::get('/postfach',                            [AdminInboxController::class, 'index'])      ->name('inbox.index');
Route::post('/postfach/workouts/{workout}/keep',   [AdminInboxController::class, 'keepWorkout'])->name('inbox.keep-workout');
Route::post('/postfach/kommentare/{comment}/keep', [AdminInboxController::class, 'keepComment'])->name('inbox.keep-comment');
Route::delete('/postfach/kommentare/{comment}',    [AdminInboxController::class, 'deleteComment'])->name('inbox.delete-comment');
Route::post('/postfach/laeufe/{meetup}/keep',      [AdminInboxController::class, 'keepMeetup'])->name('inbox.keep-meetup');
Route::post('/postfach/laeufe/{meetup}/close',     [AdminInboxController::class, 'closeMeetup'])->name('inbox.close-meetup');
Route::post('/postfach/crews/{crew}/keep',         [AdminInboxController::class, 'keepCrew'])->name('inbox.keep-crew');
Route::delete('/postfach/crews/{crew}',            [AdminInboxController::class, 'dissolveCrew'])->name('inbox.dissolve-crew');
Route::post('/postfach/crew-nachrichten/{message}/keep', [AdminInboxController::class, 'keepCrewMessage'])->name('inbox.keep-crew-message');
Route::delete('/postfach/crew-nachrichten/{message}', [AdminInboxController::class, 'deleteCrewMessage'])->name('inbox.delete-crew-message');
Route::get('/mehr',                                AdminMoreController::class)                  ->name('more');
Route::get('/push',                                [AdminPushController::class, 'index'])       ->name('push.index');
Route::post('/push',                               [AdminPushController::class, 'send'])        ->name('push.send');
Route::get('/instagram',                           [AdminInstagramController::class, 'index'])  ->name('instagram.index');
Route::get('/instagram/{slug}',                    [AdminInstagramController::class, 'show'])   ->name('instagram.show');
Route::post('/instagram/{slug}/retry',             [AdminInstagramController::class, 'retry'])  ->name('instagram.retry');
Route::post('/instagram/{slug}/posted',            [AdminInstagramController::class, 'posted']) ->name('instagram.posted');
Route::get('/ki-kosten',                           AdminAiCostController::class)                ->name('ai-costs');

Route::get('/users',                               [AdminUserController::class, 'index'])              ->name('users.index');
Route::get('/users/{user}',                        [AdminUserController::class, 'show'])               ->name('users.show');
Route::patch('/users/{user}/toggle-admin',         [AdminUserController::class, 'toggleAdmin'])        ->name('users.toggle-admin');
Route::patch('/users/{user}/toggle-active',        [AdminUserController::class, 'toggleActive'])       ->name('users.toggle-active');
Route::patch('/users/{user}/toggle-strava',        [AdminUserController::class, 'toggleStrava'])       ->name('users.toggle-strava');
Route::patch('/users/{user}/toggle-friends',       [AdminUserController::class, 'toggleFriends'])      ->name('users.toggle-friends');
    Route::patch('/users/{user}/toggle-triathlon', [AdminUserController::class, 'toggleTriathlon'])->name('users.toggle-triathlon');
    Route::patch('/users/{user}/toggle-ride', [AdminUserController::class, 'toggleRide'])->name('users.toggle-ride');
    Route::post('/users/{user}/points', [AdminUserController::class, 'grantPoints'])->name('users.points.grant');
    Route::delete('/users/{user}/points/{entry}', [AdminUserController::class, 'revokePoints'])->name('users.points.revoke');
    Route::patch('/users/{user}/toggle-preview', [AdminUserController::class, 'togglePreview'])->name('users.toggle-preview');
Route::post('/users/{user}/reset-recommendation',    [AdminUserController::class, 'resetRecommendation'])   ->name('users.reset-recommendation');
Route::post('/users/{user}/recheck-wellbeing',      [AdminUserController::class, 'recheckWellbeing'])     ->name('users.recheck-wellbeing');
Route::post('/users/{user}/trigger-weekly-review',  [AdminUserController::class, 'triggerWeeklyReview'])  ->name('users.trigger-weekly-review');
Route::post('/users/{user}/recalculate-threshold',  [AdminUserController::class, 'recalculateThreshold']) ->name('users.recalculate-threshold');
Route::post('/users/{user}/reset-password',         [AdminUserController::class, 'resetPassword'])        ->name('users.reset-password');
Route::patch('/users/{user}/ai-limit',              [AdminUserController::class, 'updateAiLimit'])         ->name('users.ai-limit');
Route::delete('/users/{user}',                     [AdminUserController::class, 'destroy'])             ->name('users.destroy');
// Als Athlet anmelden. Das BEENDEN liegt in web.php — waehrend der
// Uebernahme ist man kein Admin mehr und kaeme hier nicht mehr durch.
Route::post('/users/{user}/impersonate',           [AdminImpersonationController::class, 'start'])      ->name('users.impersonate');

// Einladungen — Registrieren geht nur mit einem gueltigen Link.
Route::get('/invitations',                         [AdminInvitationController::class, 'index'])  ->name('invitations.index');
Route::post('/invitations',                        [AdminInvitationController::class, 'store'])  ->name('invitations.store');
Route::post('/invitations/mode',                   [AdminInvitationController::class, 'mode'])   ->name('invitations.mode');
Route::post('/waitlist/{user}/approve',            [AdminInvitationController::class, 'approve'])->name('waitlist.approve');
Route::delete('/waitlist/{user}',                  [AdminInvitationController::class, 'reject']) ->name('waitlist.reject');
Route::post('/invitations/{invitation}/revoke',    [AdminInvitationController::class, 'revoke']) ->name('invitations.revoke');

// Aktivitaeten ueber alle Athleten — inklusive Loeschen, das es im
// Admin-Bereich bis hierher nicht gab.
// Geteilte Workouts — wer hat was freigegeben. Ein Admin kann eine
// Freigabe zuruecknehmen, aber kein fremdes Workout aendern.
Route::get('/workouts',                            [AdminWorkoutController::class, 'index'])     ->name('workouts.index');
Route::post('/workouts/{workout}/coach',           [AdminWorkoutController::class, 'coachApproval'])->name('workouts.coach');
Route::post('/workouts/{workout}/unpublish',       [AdminWorkoutController::class, 'unpublish']) ->name('workouts.unpublish');

Route::get('/onboarding-texts',   [AdminOnboardingTextController::class, 'index'])  ->name('onboarding-texts.index');
Route::put('/onboarding-texts',   [AdminOnboardingTextController::class, 'update']) ->name('onboarding-texts.update');

// Kraft-Katalog aus RepDB (708 Übungen). Nie löschen, nur abschalten.
Route::get('/strength-exercises',                         [AdminStrengthExerciseController::class, 'index'])        ->name('strength-exercises.index');
Route::patch('/strength-exercises/{exercise}',            [AdminStrengthExerciseController::class, 'update'])       ->name('strength-exercises.update');
Route::patch('/strength-exercises/{exercise}/toggle',     [AdminStrengthExerciseController::class, 'toggle'])       ->name('strength-exercises.toggle');

Route::get('/activities',                          [AdminActivityController::class, 'index'])           ->name('activities.index');
Route::delete('/activities/{activity}',            [AdminActivityController::class, 'destroy'])         ->name('activities.destroy');

// Systemstatus — Queue, fehlgeschlagene Aufgaben, Plan-Luecken, Anbindungen.
Route::get('/coros-probe',                    [AdminCorosProbeController::class, 'index'])     ->name('coros-probe.index');
Route::get('/coros-probe/{file}',             [AdminCorosProbeController::class, 'show'])      ->name('coros-probe.show');
Route::get('/system',                         [AdminSystemController::class, 'index'])         ->name('system.index');
Route::get('/system/logs',                    [AdminSystemController::class, 'logs'])          ->name('system.logs');
Route::post('/system/failed/group/retry',  [AdminSystemController::class, 'retryGroup'])    ->name('system.failed.group.retry');
Route::post('/system/failed/group/forget', [AdminSystemController::class, 'forgetGroup'])   ->name('system.failed.group.forget');
Route::post('/system/failed/retry-all',       [AdminSystemController::class, 'retryAllFailed'])->name('system.failed.retry-all');
Route::delete('/system/failed',               [AdminSystemController::class, 'flushFailed'])   ->name('system.failed.flush');
Route::post('/system/failed/{uuid}/retry',    [AdminSystemController::class, 'retryFailed'])   ->name('system.failed.retry');
Route::delete('/system/failed/{uuid}',        [AdminSystemController::class, 'forgetFailed'])  ->name('system.failed.forget');
Route::post('/system/plan-gaps/{user}',       [AdminSystemController::class, 'fillPlanGaps'])  ->name('system.plan-gaps.fill');

Route::get('/ai-logs',           [AdminAiLogController::class, 'index']) ->name('ai-logs.index');
Route::get('/ai-logs/{aiLog}',   [AdminAiLogController::class, 'show'])  ->name('ai-logs.show');

Route::get('/coaches',           [AdminCoachController::class, 'index'])  ->name('coaches.index');
Route::get('/coaches/{coach}',   [AdminCoachController::class, 'show'])   ->name('coaches.show');

Route::get('/settings',                    [AdminSettingsController::class, 'index'])          ->name('settings.index');
Route::post('/settings/test-push',         [AdminSettingsController::class, 'sendTestPush'])   ->name('settings.test-push');
Route::patch('/settings/budget',            [AdminSettingsController::class, 'updateBudget'])   ->name('settings.budget');
Route::patch('/settings/big-update',        [AdminSettingsController::class, 'updateBigUpdate'])->name('settings.big-update');
// Wartung (28.12.2026): ankündigen, jetzt starten, beenden.
Route::get('/wartung',            [\App\Http\Controllers\Admin\AdminMaintenanceController::class, 'show'])  ->name('maintenance');
Route::put('/wartung',            [\App\Http\Controllers\Admin\AdminMaintenanceController::class, 'update'])->name('maintenance.update');
Route::post('/wartung/start',     [\App\Http\Controllers\Admin\AdminMaintenanceController::class, 'start']) ->name('maintenance.start');
Route::post('/wartung/ende',      [\App\Http\Controllers\Admin\AdminMaintenanceController::class, 'end'])   ->name('maintenance.end');

// Kontaktformular aus dem Impressum
Route::get('/contact',                        [AdminContactMessageController::class, 'index'])  ->name('contact.index');
Route::patch('/contact/{contact}/handled',    [AdminContactMessageController::class, 'handle']) ->name('contact.handle');
Route::delete('/contact/{contact}',           [AdminContactMessageController::class, 'destroy'])->name('contact.destroy');

// Support Tickets
Route::get('/support',                     [AdminSupportController::class, 'index'])       ->name('support.index');
Route::get('/support/{ticket}',            [AdminSupportController::class, 'show'])        ->name('support.show');
Route::post('/support/{ticket}/reply',     [AdminSupportController::class, 'reply'])       ->name('support.reply');
Route::patch('/support/{ticket}/status',   [AdminSupportController::class, 'updateStatus'])->name('support.status');

// Newsletter
Route::get('/newsletter',                           [AdminNewsletterController::class, 'index'])  ->name('newsletter.index');
Route::post('/newsletter',                          [AdminNewsletterController::class, 'store'])  ->name('newsletter.store');
Route::put('/newsletter/{newsletter}',              [AdminNewsletterController::class, 'update']) ->name('newsletter.update');
Route::post('/newsletter/{newsletter}/send',        [AdminNewsletterController::class, 'send'])   ->name('newsletter.send');
Route::delete('/newsletter/{newsletter}',           [AdminNewsletterController::class, 'destroy'])->name('newsletter.destroy');
