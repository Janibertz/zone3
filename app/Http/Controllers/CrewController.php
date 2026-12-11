<?php

namespace App\Http\Controllers;

use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\User;
use App\Services\Friends\Crews;
use App\Services\Friends\FriendFeed;
use App\Services\WebPushService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Freunde, Paket C (Jan, 11.12.2026): die Crew. Regeln und Rechnung stehen
 * in {@see Crews}; diese Klasse prüft nur, wer fragt.
 *
 * Mitglieder sehen die Crew, der Gründer verwaltet sie. Alle Routen liegen
 * hinter der Freischaltung für Freunde.
 */
class CrewController extends Controller
{
    public function __construct(private Crews $crews) {}

    public function create(Request $request): Response
    {
        return Inertia::render('Friends/CrewCreate', $this->crews->createOptions($request->user()));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name'      => ['required', 'string', 'min:2', 'max:' . Crews::NAME_MAX],
            'friends'   => ['required', 'array', 'min:' . (Crews::MIN - 1), 'max:' . (Crews::MAX - 1)],
            'friends.*' => ['integer'],
            'target'    => ['required', 'integer', 'min:' . Crews::TARGET_MIN, 'max:' . Crews::TARGET_MAX],
        ], [], ['name' => 'Name', 'friends' => 'Freunde', 'target' => 'Wochenziel']);

        $crew = $this->crews->create($request->user(), $data['name'], $data['friends'], (int) $data['target']);
        if (! $crew) {
            return back()->withErrors(['friends' => 'Wähle mindestens zwei Freunde aus, mit dir höchstens zwölf Leute.']);
        }

        return redirect()->route('friends.crews.show', $crew)->with('success', 'Crew gegründet. Die Einladungen sind raus.');
    }

    public function show(Request $request, Crew $crew, FriendFeed $feed): Response
    {
        abort_unless($this->crews->isMember($crew, $request->user()), 404);

        return Inertia::render('Friends/Crew', $this->crews->page($crew, $request->user(), $feed));
    }

    public function manage(Request $request, Crew $crew): Response
    {
        abort_unless($crew->isFounder($request->user()), 404);

        return Inertia::render('Friends/CrewManage', $this->crews->manage($crew, $request->user()));
    }

    /** Eine abgeschlossene Woche als Vollbild: dorthin führt die Nachricht vom Sonntag. */
    public function week(Request $request, Crew $crew, string $monday): Response|RedirectResponse
    {
        abort_unless($this->crews->isMember($crew, $request->user()), 404);
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $monday) === 1, 404);

        $page = $this->crews->weekPage($crew, CarbonImmutable::parse($monday)->startOfWeek());
        if (! $page) {
            return redirect()->route('friends.crews.show', $crew);
        }

        return Inertia::render('Friends/CrewWeek', $page);
    }

    // ── Einladung und Anfrage ───────────────────────────────────────────

    public function accept(Request $request, Crew $crew): RedirectResponse
    {
        if (! $this->crews->accept($crew, $request->user())) {
            return back()->with('success', 'Die Einladung gilt nicht mehr.');
        }

        return redirect()->route('friends.crews.show', $crew)->with('success', "Du bist jetzt in der Crew „{$crew->name}“.");
    }

    public function decline(Request $request, Crew $crew): RedirectResponse
    {
        $this->crews->decline($crew, $request->user());

        return back();
    }

    public function request(Request $request, Crew $crew): RedirectResponse
    {
        abort_unless($this->crews->request($crew, $request->user()), 404);

        return back()->with('success', 'Angefragt. Du bekommst Bescheid, sobald du dabei bist.');
    }

    public function withdraw(Request $request, Crew $crew): RedirectResponse
    {
        $this->crews->withdraw($crew, $request->user());

        return back()->with('success', 'Anfrage zurückgezogen.');
    }

    public function leave(Request $request, Crew $crew): RedirectResponse
    {
        abort_unless($this->crews->leave($crew, $request->user()), 404);

        return redirect()->route('friends.index', ['tab' => 'crew'])->with('success', "Du hast „{$crew->name}“ verlassen.");
    }

    /** Den Namen einer Crew melden: an die Admins, wie ein gemeldeter Kommentar. */
    public function report(Request $request, Crew $crew, WebPushService $push): RedirectResponse
    {
        $user = $request->user();
        $sees = CrewMember::where('crew_id', $crew->id)->where('user_id', $user->id)->exists() || $this->crews->mayRequest($crew, $user);
        abort_unless($sees, 404);

        if ($crew->reported_at === null) {
            $crew->update(['reported_at' => now(), 'reported_by' => $user->id]);
            try {
                foreach (User::where('is_admin', true)->get() as $admin) {
                    $push->sendToUser($admin, 'Crew gemeldet', "„{$crew->name}“", '/admin/postfach');
                }
            } catch (Throwable $e) {
                Log::warning('Crew-Meldung: Push an die Admins fehlgeschlagen', ['error' => $e->getMessage()]);
            }
        }

        return back()->with('success', 'Danke, wir sehen uns das an.');
    }

    // ── Verwalten (Gründer) ─────────────────────────────────────────────

    public function update(Request $request, Crew $crew): RedirectResponse
    {
        abort_unless($crew->isFounder($request->user()), 404);
        $data = $request->validate([
            'target' => ['required', 'integer', 'min:' . Crews::TARGET_MIN, 'max:' . Crews::TARGET_MAX],
        ], [], ['target' => 'Wochenziel']);

        if (! $this->crews->setTarget($crew, $request->user(), (int) $data['target'])) {
            return back()->withErrors(['target' => 'Das Ziel steht für diese Woche fest. Am Montag kannst du es wieder ändern.']);
        }

        return back()->with('success', 'Wochenziel geändert.');
    }

    public function invite(Request $request, Crew $crew): RedirectResponse
    {
        abort_unless($crew->isFounder($request->user()), 404);
        $data = $request->validate(['friends' => ['required', 'array', 'min:1', 'max:' . Crews::MAX], 'friends.*' => ['integer']]);

        $sent = 0;
        foreach (User::whereIn('id', $data['friends'])->get() as $friend) {
            $sent += (int) $this->crews->invite($crew, $request->user(), $friend);
        }

        return back()->with('success', $sent === 0 ? 'Niemand eingeladen: die Crew ist voll oder die Einladung steht schon.' : ($sent === 1 ? 'Einladung ist raus.' : "{$sent} Einladungen sind raus."));
    }

    /** Eine offene Einladung zurückziehen. */
    public function uninvite(Request $request, Crew $crew, User $user): RedirectResponse
    {
        abort_unless($crew->isFounder($request->user()), 404);
        $this->crews->decline($crew, $user);

        return back();
    }

    public function approve(Request $request, Crew $crew, User $user): RedirectResponse
    {
        abort_unless($crew->isFounder($request->user()), 404);
        $ok = $this->crews->approve($crew, $request->user(), $user);

        return back()->with('success', $ok ? \App\Services\Friends\Friends::first($user) . ' ist jetzt dabei.' : 'Das ging nicht: die Crew ist voll oder die Anfrage gibt es nicht mehr.');
    }

    public function reject(Request $request, Crew $crew, User $user): RedirectResponse
    {
        abort_unless($crew->isFounder($request->user()), 404);
        $this->crews->reject($crew, $request->user(), $user);

        return back();
    }

    public function remove(Request $request, Crew $crew, User $user): RedirectResponse
    {
        abort_unless($this->crews->remove($crew, $request->user(), $user), 404);

        return back()->with('success', \App\Services\Friends\Friends::first($user) . ' ist nicht mehr in der Crew.');
    }

    public function destroy(Request $request, Crew $crew): RedirectResponse
    {
        abort_unless($this->crews->dissolve($crew, $request->user()), 404);

        return redirect()->route('friends.index', ['tab' => 'crew'])->with('success', "„{$crew->name}“ ist aufgelöst.");
    }
}
