<?php

namespace App\Http\Controllers;

use App\Models\Meetup;
use App\Models\MeetupParticipant;
use App\Models\TrainingSession;
use App\Services\Friends\FriendFeed;
use App\Services\Friends\Friends;
use App\Services\Friends\Meetups;
use App\Services\Friends\PlaceSearch;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Freunde, Paket B (Jan, 09.12.2026): zusammen laufen, Treffpunkt und der
 * offene Lauf per Link. Die Regeln stehen in {@see Meetups}; diese Klasse
 * prüft nur Eingaben und wer fragt.
 */
class MeetupController extends Controller
{
    public function __construct(private Meetups $meetups, private Friends $friends) {}

    /**
     * Was das Blatt „Zusammen laufen“ braucht: die Einheit, die Freunde und
     * „Meine Orte“. Liest nur.
     */
    public function options(Request $request): JsonResponse
    {
        $user    = $request->user();
        $session = $request->filled('session')
            ? TrainingSession::currentFor($user)->where('status', 'planned')->where('type', '!=', 'rest')->find((int) $request->query('session'))
            : null;

        return response()->json([
            'session' => $session ? [
                'id'       => $session->id,
                'title'    => $session->title,
                'type'     => $session->type,
                'label'    => FriendFeed::label($session),
                'date'     => $session->planned_date->toDateString(),
                'duration' => $session->duration_min,
            ] : null,
            'friends' => $this->friends->of($user)->map(fn ($u) => Friends::person($u))->values()->all(),
            'places'  => $this->meetups->places($user),
            // Wo die Karte aufgeht: am Start des letzten eigenen Laufs mit Strecke.
            'center'  => $this->meetups->mapCenter($user),
            'types'   => Meetups::types(),
        ]);
    }

    /**
     * Ortssuche im Feld „Wo“: ein paar Treffer mit Koordinaten, damit die
     * Karte dorthin springt. Liest nur; gefragt wird Nominatim vom Server aus.
     */
    public function places(Request $request, PlaceSearch $search): JsonResponse
    {
        $data = $request->validate([
            'q'   => ['required', 'string', 'max:' . PlaceSearch::MAX_LENGTH],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $near = isset($data['lat'], $data['lng'])
            ? ['lat' => (float) $data['lat'], 'lng' => (float) $data['lng']]
            : $this->meetups->mapCenter($request->user());

        return response()->json(['places' => $search->search($data['q'], $near)]);
    }

    /** „Ihr passt zusammen“: nur für Freunde, die ihre Zahlen bzw. ihren Plan zeigen. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type'      => ['required', 'string', 'max:32'],
            'date'      => ['required', 'date_format:Y-m-d'],
            'friends'   => ['array', 'max:' . Meetup::MAX_INVITED],
            'friends.*' => ['integer'],
        ]);

        return response()->json($this->meetups->preview($request->user(), $data['type'], CarbonImmutable::parse($data['date']), $data['friends'] ?? []));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'session_id'   => ['nullable', 'integer'],
            'title'        => ['nullable', 'string', 'max:' . Meetup::TITLE_MAX],
            'type'         => ['nullable', Rule::in(Meetups::types())],
            'duration_min' => ['nullable', 'integer', 'min:10', 'max:360'],
            'starts_at'    => ['required', 'date', 'after:now', 'before:' . now()->addDays(90)->toDateString()],
            'place_name'   => ['required', 'string', 'max:' . Meetup::PLACE_MAX],
            'lat'          => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng'          => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'friends'      => ['array', 'max:' . Meetup::MAX_INVITED],
            'friends.*'    => ['integer'],
            'is_open'      => ['boolean'],
        ], [
            'starts_at.after'     => 'Der Lauf muss in der Zukunft liegen.',
            'place_name.required' => 'Wo trefft ihr euch?',
        ]);

        if (empty($data['friends']) && empty($data['is_open'])) {
            return back()->withErrors(['friends' => 'Lade mindestens einen Freund ein oder teile den Lauf als offenen Lauf.']);
        }

        $meetup = $this->meetups->create($request->user(), $data);

        return redirect()->route('friends.meetups.show', $meetup->id)->with('success', 'Einladung ist raus.');
    }

    public function show(Request $request, Meetup $meetup): Response
    {
        abort_unless($this->meetups->canSee($meetup, $request->user()), 404);

        return Inertia::render('Friends/Meetup', ['meetup' => $this->meetups->present($meetup, $request->user())]);
    }

    public function answer(Request $request, Meetup $meetup): RedirectResponse
    {
        $data = $request->validate([
            'answer' => ['required', Rule::in(MeetupParticipant::ANSWERS)],
            'how'    => ['nullable', Rule::in(['instead', 'extra'])],
        ]);
        abort_unless($this->meetups->canSee($meetup, $request->user()), 404);

        $row = $this->meetups->answer($meetup, $request->user(), $data['answer'], $data['how'] ?? null);

        return back()->with($row ? 'success' : 'error', $row
            ? ['yes' => 'Du bist dabei.', 'maybe' => 'Vielleicht ist notiert.', 'no' => 'Abgesagt.'][$data['answer']]
            : 'Dieser Lauf lässt sich nicht mehr beantworten.');
    }

    public function invite(Request $request, Meetup $meetup): RedirectResponse
    {
        $data = $request->validate(['friends' => ['required', 'array', 'max:' . Meetup::MAX_INVITED], 'friends.*' => ['integer']]);
        abort_unless($meetup->host_id === $request->user()->id && ! $meetup->isCancelled() && ! $meetup->isOver(), 404);

        $count = $this->meetups->invite($meetup, $request->user(), $data['friends']);

        return back()->with('success', $count === 1 ? 'Eingeladen.' : "{$count} eingeladen.");
    }

    public function arrive(Request $request, Meetup $meetup): RedirectResponse
    {
        abort_unless($this->meetups->canSee($meetup, $request->user()), 404);

        return $this->meetups->arrive($meetup, $request->user())
            ? back()->with('success', 'Die anderen wissen Bescheid.')
            : back();
    }

    public function open(Request $request, Meetup $meetup): RedirectResponse
    {
        $data = $request->validate(['is_open' => ['required', 'boolean']]);
        abort_unless($meetup->host_id === $request->user()->id && ! $meetup->isCancelled(), 404);

        $this->meetups->setOpen($meetup, (bool) $data['is_open']);

        return back();
    }

    public function destroy(Request $request, Meetup $meetup): RedirectResponse
    {
        abort_unless($meetup->host_id === $request->user()->id, 404);
        $this->meetups->cancel($meetup);

        return redirect()->route('friends.index')->with('success', 'Der Lauf ist abgesagt. Alle wissen Bescheid.');
    }

    // ── Offener Lauf: die Seite hinter dem Link ─────────────────────────

    /** Öffentlich, auch ohne Konto. Zeigt Titel, Zeit, Punkt, Vorname des Gastgebers und wie viele kommen. */
    public function openRun(Request $request, string $token): Response
    {
        $meetup = $this->meetups->byToken($token);
        abort_unless($meetup, 404);

        $user = $request->user();
        // Wer ohnehin auf der Liste steht, bekommt die ganze Seite.
        $data = $this->meetups->present($meetup, $user, public: true);
        if ($user && $this->friends->isBlocked($user, $meetup->host)) {
            abort(404);
        }

        $guest = $user ? null : $this->meetups->guestByKey($meetup, $request->cookie(self::guestCookie($meetup)));

        return Inertia::render('Friends/OpenRun', [
            'meetup'   => $data,
            'token'    => $token,
            'member'   => $user !== null,
            // Ohne Konto zugesagt: der Vorname, den dieser Browser eingetragen hat.
            'guest'    => $guest ? ['name' => $guest->name] : null,
            'full_url' => $user && $user->hasFriends() && $this->meetups->canSee($meetup, $user) ? route('friends.meetups.show', $meetup->id) : null,
        ]);
    }

    /** Erst anmelden, dann zurück zum Lauf: die Anmeldung merkt sich diese Adresse. */
    public function openRunJoin(string $token): RedirectResponse
    {
        return redirect()->route('open-run.show', $token);
    }

    public function openRunAnswer(Request $request, string $token): RedirectResponse
    {
        $data   = $request->validate(['answer' => ['required', Rule::in(MeetupParticipant::ANSWERS)]]);
        $meetup = $this->meetups->byToken($token);
        abort_unless($meetup, 404);

        $row = $this->meetups->answer($meetup, $request->user(), $data['answer'], null, viaLink: true);

        return back()->with($row ? 'success' : 'error', $row
            ? ['yes' => 'Du bist dabei.', 'maybe' => 'Vielleicht ist notiert.', 'no' => 'Abgesagt.'][$data['answer']]
            : 'Dieser Lauf lässt sich nicht mehr beantworten.');
    }

    /** Ohne Konto mitlaufen: ein Vorname genügt. Das Feld `website` ist ein Honigtopf. */
    public function openRunGuest(Request $request, string $token): RedirectResponse
    {
        $data   = $request->validate(['name' => ['required', 'string', 'min:2', 'max:' . Meetup::GUEST_NAME_MAX], 'website' => ['nullable', 'string']], [
            'name.required' => 'Wie heißt du?', 'name.min' => 'Wie heißt du?',
        ]);
        $meetup = $this->meetups->byToken($token);
        abort_unless($meetup, 404);

        if (filled($data['website'] ?? null)) {
            return back();
        }
        if ($this->meetups->guestByKey($meetup, $request->cookie(self::guestCookie($meetup)))) {
            return back();
        }

        $guest = $this->meetups->addGuest($meetup, $data['name']);
        if (! $guest) {
            return back()->withErrors(['name' => 'Für diesen Lauf kann man sich nicht mehr eintragen.']);
        }

        return back()->with('success', 'Du bist dabei.')
            ->withCookie(cookie(self::guestCookie($meetup), $guest->key, 60 * 24 * 14, '/lauf', null, null, true, false, 'lax'));
    }

    public function openRunGuestLeave(Request $request, string $token): RedirectResponse
    {
        $meetup = $this->meetups->byToken($token);
        abort_unless($meetup, 404);

        if ($guest = $this->meetups->guestByKey($meetup, $request->cookie(self::guestCookie($meetup)))) {
            $this->meetups->removeGuest($meetup, $guest->id);
        }

        return back()->with('success', 'Abgesagt.')->withoutCookie(self::guestCookie($meetup), '/lauf');
    }

    /** Der Gastgeber nimmt einen Gast ohne Konto von der Liste. */
    public function removeGuest(Request $request, Meetup $meetup, int $guest): RedirectResponse
    {
        abort_unless($meetup->host_id === $request->user()->id, 404);
        $this->meetups->removeGuest($meetup, $guest);

        return back();
    }

    private static function guestCookie(Meetup $meetup): string
    {
        return 'zone3_lauf_' . $meetup->id;
    }

    public function openRunReport(Request $request, string $token): RedirectResponse
    {
        $meetup = $this->meetups->byToken($token);
        abort_unless($meetup, 404);
        $this->meetups->report($meetup, $request->user());

        return back()->with('success', 'Danke, wir sehen uns das an.');
    }
}
