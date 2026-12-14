<?php

namespace App\Http\Controllers;

use App\Models\SessionShare;
use App\Models\TrainingSession;
use App\Models\Workout;
use App\Services\Friends\SessionShares;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Einheiten teilen (siehe {@see SessionShares}): das Teilen-Blatt, an
 * Freunde und Crews schicken, der Link, die Seite `/e/{token}`, „Ich komme“
 * und „Übernehmen“. Kein Modellaufruf, auch nicht hinter POST.
 */
class SessionShareController extends Controller
{
    public function __construct(private SessionShares $shares) {}

    /** Was das Teilen-Blatt einer eigenen Einheit braucht. */
    public function sheet(Request $request, TrainingSession $session): JsonResponse
    {
        abort_if($session->user_id !== $request->user()->id, 403);
        abort_unless($this->shares->shareable($session), 422);

        $data = $this->shares->sheet($request->user(), $session);
        // Soll/Ist (Paket 4): der Wert für die Story nach dem Lauf.
        if ($session->status === 'completed') {
            $data['session']['result'] = $this->shares->snapshot($session)['result'] ?? null;
        }

        return response()->json($data);
    }

    /** An Freunde und Crews (nur freigeschaltete Konten). */
    public function send(Request $request, TrainingSession $session): JsonResponse
    {
        abort_if($session->user_id !== $request->user()->id, 403);
        abort_unless($this->shares->shareable($session), 422);
        $data = $request->validate([
            'friends'    => ['array', 'max:150'],
            'friends.*'  => ['integer'],
            'crews'      => ['array', 'max:50'],
            'crews.*'    => ['integer'],
            'note'       => ['nullable', 'string', 'max:280'],
            'show_paces' => ['boolean'],
            'challenge'  => ['boolean'],
            'meet'       => ['nullable', 'array'],
            'meet.time'  => ['nullable', 'date_format:H:i'],
            'meet.place' => ['nullable', 'string', 'max:80'],
        ]);

        $count = $this->shares->send(
            $request->user(), $session,
            $data['friends'] ?? [], $data['crews'] ?? [],
            $data['note'] ?? null,
            (bool) ($data['show_paces'] ?? false),
            (bool) ($data['challenge'] ?? false),
            is_array($request->input('meet')) ? ($data['meet'] ?? []) : null,
        );
        abort_if($count === 0, 422, 'Niemand ausgewählt.');

        return response()->json(['sent' => $count]);
    }

    /** Den öffentlichen Link öffnen (oder schließen). */
    public function link(Request $request, TrainingSession $session): JsonResponse
    {
        abort_if($session->user_id !== $request->user()->id, 403);
        abort_unless($this->shares->shareable($session), 422);

        return response()->json(['url' => $this->shares->setPublic($request->user(), $session, $request->boolean('open', true))]);
    }

    /** Idee G: ein Builder-Workout über denselben Link. */
    public function workoutLink(Request $request, Workout $workout): JsonResponse
    {
        abort_if($workout->user_id !== $request->user()->id, 403);

        return response()->json(['url' => $this->shares->url($this->shares->forWorkout($request->user(), $workout))]);
    }

    /** Die Seite hinter dem Link. Ohne Konto: Vorname und Ablauf ohne Tempi. */
    public function show(Request $request, string $token): Response|JsonResponse
    {
        $share = $this->find($token);
        $user  = $request->user();
        abort_unless($this->shares->canView($share, $user), 404);
        if ($user && $share->user && $user->id !== $share->user_id && app(\App\Services\Friends\Friends::class)->isBlocked($user, $share->user)) {
            abort(404);
        }

        $data = [
            'share'   => $this->shares->page($share, $user),
            'suggest' => $user && $user->id !== $share->user_id && $share->kind !== SessionShare::DONE
                ? $this->shares->suggest($user, $share->snapshot) : null,
            'coach'   => $user?->coach?->name,
        ];
        // Das Blatt „Übernehmen“ im Crew-Chat liest dieselben Daten als JSON.
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json($data);
        }

        return Inertia::render('Share/Session', $data + [
            'og'      => $this->shares->preview($share),
        ]);
    }

    /** Erst anmelden, dann zurück: die Anmeldung merkt sich die Adresse. */
    public function login(string $token): RedirectResponse
    {
        return redirect('/e/' . $token);
    }

    /** Was am Tag steht, wo die Einheit landen soll. */
    public function day(Request $request, string $token): JsonResponse
    {
        $share = $this->find($token);
        abort_unless($this->shares->canView($share, $request->user()), 404);
        $date = $this->date($request);

        return response()->json($this->shares->day($request->user(), $share->snapshot, $date));
    }

    /** Übernehmen: in den eigenen Plan, in den eigenen Tempi. */
    public function take(Request $request, string $token): JsonResponse
    {
        $share = $this->find($token);
        $user  = $request->user();
        abort_unless($this->shares->canView($share, $user), 404);
        abort_if($share->user_id === $user->id || $share->kind === SessionShare::DONE, 422);
        $date = $this->date($request);

        $session = $this->shares->take($user, $share, $date, $request->integer('instead') ?: null);
        abort_unless($session, 422, 'An diesem Tag geht das nicht.');

        return response()->json([
            'session_id' => $session->id,
            'date'       => $session->planned_date->toDateString(),
            'label'      => $session->planned_date->locale('de')->isoFormat('dddd, D. MMMM'),
        ]);
    }

    /** „Ich komme“ (oder doch nicht). */
    public function join(Request $request, string $token): JsonResponse
    {
        $share = $this->find($token);
        abort_unless($this->shares->join($share, $request->user(), $request->boolean('joining', true)), 422);

        return response()->json(['joining' => $request->boolean('joining', true)]);
    }

    private function find(string $token): SessionShare
    {
        abort_unless(preg_match('/^[a-z0-9]{6,16}$/', $token), 404);

        return SessionShare::with('user')->where('token', $token)->firstOrFail();
    }

    private function date(Request $request): string
    {
        $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = CarbonImmutable::parse($request->input('date'));
        abort_if($date->lt(CarbonImmutable::today()) || $date->gt(CarbonImmutable::today()->addDays(SessionShares::DAYS_AHEAD)), 422, 'Nur heute bis in zwei Wochen.');

        return $date->toDateString();
    }
}
