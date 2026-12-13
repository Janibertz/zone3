<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SessionComment;
use App\Models\Workout;
use App\Services\Admin\AdminInsights;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Das Postfach (18.11.2026): Warteliste, Hilfe & Feedback, Kontaktformular
 * und gemeldete Workouts in einer Liste. Jeder Eintrag behält seinen Weg —
 * die Aktionen gehen auf die bestehenden Routen.
 */
class AdminInboxController extends Controller
{
    public function index(Request $request, AdminInsights $insights): Response
    {
        $done = $request->query('tab') === 'done';

        $open = $insights->inbox(open: true);

        return Inertia::render('Admin/Inbox/Index', [
            'items'  => $done ? $insights->inbox(open: false) : $open,
            'tab'    => $done ? 'done' : 'open',
            'counts' => [
                'open'     => count($open),
                'waitlist' => collect($open)->where('kind', 'waitlist')->count(),
                'ticket'   => collect($open)->where('kind', 'ticket')->count(),
                'contact'  => collect($open)->where('kind', 'contact')->count(),
                'report'   => collect($open)->whereIn('kind', ['report', 'comment', 'meetup', 'crew', 'crew_message'])->count(),
            ],
        ]);
    }

    /** Die Meldungen lassen: das Workout bleibt freigegeben. */
    public function keepWorkout(Request $request, Workout $workout): RedirectResponse
    {
        $workout->reports()->whereNull('dismissed_at')->update(['dismissed_at' => now()]);

        Log::info('Workout-Meldung gelassen', ['admin_id' => $request->user()->id, 'workout_id' => $workout->id]);

        return back()->with('success', 'Die Freigabe bleibt.');
    }

    /** Gemeldeter Kommentar unter einer Einheit (Freunde): er bleibt stehen. */
    public function keepComment(Request $request, SessionComment $comment): RedirectResponse
    {
        $comment->update(['reported_at' => null, 'reported_by' => null]);

        Log::info('Kommentar-Meldung gelassen', ['admin_id' => $request->user()->id, 'comment_id' => $comment->id]);

        return back()->with('success', 'Der Kommentar bleibt.');
    }

    public function deleteComment(Request $request, SessionComment $comment): RedirectResponse
    {
        Log::info('Gemeldeter Kommentar gelöscht', ['admin_id' => $request->user()->id, 'comment_id' => $comment->id, 'author_id' => $comment->user_id]);
        $comment->delete();

        return back()->with('success', 'Kommentar gelöscht.');
    }

    /** Gemeldete Nachricht im Crew-Chat: sie bleibt stehen. */
    public function keepCrewMessage(Request $request, \App\Models\CrewMessage $message): RedirectResponse
    {
        $message->update(['reported_at' => null, 'reported_by' => null]);

        Log::info('Crew-Nachricht: Meldung gelassen', ['admin_id' => $request->user()->id, 'message_id' => $message->id]);

        return back()->with('success', 'Die Nachricht bleibt.');
    }

    public function deleteCrewMessage(Request $request, \App\Models\CrewMessage $message): RedirectResponse
    {
        Log::info('Gemeldete Crew-Nachricht gelöscht', ['admin_id' => $request->user()->id, 'message_id' => $message->id, 'author_id' => $message->user_id]);
        $message->delete();

        return back()->with('success', 'Nachricht gelöscht.');
    }

    /** Gemeldeter offener Lauf: die Meldung verwerfen, der Lauf bleibt. */
    public function keepMeetup(Request $request, \App\Models\Meetup $meetup): RedirectResponse
    {
        $meetup->update(['reported_at' => null, 'reported_by' => null]);
        Log::info('Meldung zu offenem Lauf gelassen', ['admin_id' => $request->user()->id, 'meetup_id' => $meetup->id]);

        return back()->with('success', 'Der Lauf bleibt.');
    }

    /** Gemeldeter offener Lauf: den Link schließen. Der Treffpunkt bleibt für die Eingeladenen. */
    public function closeMeetup(Request $request, \App\Models\Meetup $meetup, \App\Services\Friends\Meetups $meetups): RedirectResponse
    {
        $meetups->setOpen($meetup, false);
        $meetup->update(['reported_at' => null, 'reported_by' => null]);
        Log::info('Offener Lauf geschlossen', ['admin_id' => $request->user()->id, 'meetup_id' => $meetup->id, 'host_id' => $meetup->host_id]);

        return back()->with('success', 'Der Link ist geschlossen.');
    }

    /** Gemeldete Crew: die Meldung verwerfen, die Crew bleibt. */
    public function keepCrew(Request $request, \App\Models\Crew $crew): RedirectResponse
    {
        $crew->update(['reported_at' => null, 'reported_by' => null]);
        Log::info('Meldung zu einer Crew gelassen', ['admin_id' => $request->user()->id, 'crew_id' => $crew->id]);

        return back()->with('success', 'Die Crew bleibt.');
    }

    /** Gemeldete Crew auflösen. */
    public function dissolveCrew(Request $request, \App\Models\Crew $crew): RedirectResponse
    {
        Log::info('Gemeldete Crew aufgelöst', ['admin_id' => $request->user()->id, 'crew_id' => $crew->id, 'founder_id' => $crew->founder_id]);
        $crew->delete();

        return back()->with('success', 'Die Crew ist aufgelöst.');
    }
}
