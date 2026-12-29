<?php

namespace App\Http\Controllers;

use App\Models\FriendBlock;
use App\Models\Friendship;
use App\Models\SessionComment;
use App\Models\SessionReaction;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use App\Services\Friends\FriendCheers;
use App\Services\Friends\FriendFeed;
use App\Services\Friends\FriendLeaderboard;
use App\Services\Friends\Friends;
use App\Services\Friends\FriendVisibility;
use App\Services\Points\AvatarShowcase;
use App\Services\WebPushService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Freunde, Paket A (Jan, 09.12.2026): Timeline, Freundesliste, Bestenliste,
 * Sichtbarkeit, Anfeuern, Reaktionen und Kommentare.
 *
 * Wer was sehen darf, entscheidet {@see FriendVisibility}; diese Klasse fragt
 * nur. Alle Routen außer dem Einladungslink gibt es erst nach der
 * Freischaltung im Admin ({@see \App\Http\Middleware\EnsureFriendsEnabled}).
 */
class FriendsController extends Controller
{
    public function __construct(
        private Friends $friends,
        private FriendVisibility $visibility,
        private FriendFeed $feed,
    ) {}

    public function index(Request $request, FriendLeaderboard $board): Response
    {
        $user = $request->user();
        $tab  = in_array($request->query('tab'), ['freunde', 'crew', 'bestenliste'], true) ? $request->query('tab') : 'timeline';

        $props = [
            'tab'   => $tab,
            'count' => $this->friends->count($user),
            // Ungelesenes in den Crew-Chats: Zahl am Reiter „Crew“.
            'crewUnread' => app(\App\Services\Friends\CrewChat::class)->unreadAll($user),
            'link'  => $this->friends->link($user),
            'code'  => Friends::display($this->friends->code($user)),
        ];

        if ($tab === 'timeline') {
            $props['upcoming'] = $this->feed->upcoming($user);
            $props['meetups']  = app(\App\Services\Friends\Meetups::class)->upcoming($user);
            $props['feed']     = $this->feed->timeline($user);
            // „Neu für dich“: genau das, was die Zahl am Freunde-Knopf zählt.
            $props['news']     = $this->feed->news($user);
            $this->feed->markSeen($user);
        } elseif ($tab === 'freunde') {
            $props['friends'] = $this->friendRows($user);
        } elseif ($tab === 'crew') {
            $props['crews'] = app(\App\Services\Friends\Crews::class)->tab($user);
        } else {
            $props['board']     = $board->for($user);
            $props['distances'] = FriendLeaderboard::DISTANCES;
        }

        return Inertia::render('Friends/Index', $props);
    }

    public function show(Request $request, User $user, AvatarShowcase $showcase): Response
    {
        $me = $request->user();
        abort_unless($this->friends->areFriends($me, $user), 404);

        $today  = CarbonImmutable::today();
        $window = $this->visibility->planWindow($user, $me);
        $goal   = null;
        if ($window) {
            $plan = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->with('event')->latest()->first();
            $goal = $plan?->event ? [
                'name' => $plan->event->name,
                'date' => $plan->event->goal_type === 'open' ? null : $plan->event->event_date?->toDateString(),
            ] : null;
        }

        return Inertia::render('Friends/Show', [
            'friend'  => Friends::person($user),
            'goal'    => $goal,
            'week'    => $this->feed->week($user, $me),
            'planned' => $this->feed->planned($user, $me, $today, $today->addDays(FriendFeed::DAYS_AHEAD))->values()->all(),
            'feed'    => $this->feed->timeline($me, 10, collect([$user->id])),
            // Avatar, Raum und Platz, nie der Punktestand (Punkte P3, nur in der Vorschau).
            'avatar'  => app(\App\Services\Points\Points::class)->enabledFor($me) ? $showcase->person($user) : null,
            'shows'   => [
                // Was der Freund mir zeigt, und was ich ihm zeige.
                'theirs'  => $this->friends->planLevel($user, $me),
                'mine'    => $this->friends->planLevel($me, $user),
                'numbers' => $this->friends->settings($user)->show_numbers,
            ],
        ]);
    }

    /** Was ich diesem Freund vom Plan zeige. */
    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['plan_level' => ['required', Rule::in(Friendship::LEVELS)]]);
        abort_unless($this->friends->areFriends($request->user(), $user), 404);

        $this->friends->setPlanLevel($request->user(), $user, $data['plan_level']);

        return back();
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->friends->remove($request->user(), $user);
        app(\App\Services\Friends\Meetups::class)->forget($request->user(), $user);

        return redirect()->route('friends.index', ['tab' => 'freunde'])->with('success', 'Ihr seid nicht mehr verbunden.');
    }

    public function block(Request $request, User $user): RedirectResponse
    {
        abort_if($user->id === $request->user()->id, 404);
        $this->friends->block($request->user(), $user);
        app(\App\Services\Friends\Meetups::class)->forget($request->user(), $user);
        app(\App\Services\Friends\Crews::class)->forget($request->user(), $user);

        return redirect()->route('friends.settings')->with('success', Friends::first($user) . ' ist blockiert.');
    }

    public function unblock(Request $request, User $user): RedirectResponse
    {
        $this->friends->unblock($request->user(), $user);

        return back();
    }

    // ── Sichtbarkeit ──────────────────────────────────────────────────

    public function settings(Request $request): Response
    {
        $user = $request->user();
        $s    = $this->friends->settings($user);

        return Inertia::render('Friends/Settings', [
            'settings' => [
                'share_sessions' => $s->share_sessions,
                'show_numbers'   => $s->show_numbers,
                'in_leaderboard' => $s->in_leaderboard,
                'plan_default'   => $s->plan_default,
            ],
            'code'      => Friends::display($this->friends->code($user)),
            'link'    => $this->friends->link($user),
            'friends' => $this->friendRows($user),
            'blocked' => FriendBlock::with('blocked:id,name,avatar')->where('user_id', $user->id)->get()
                ->filter(fn (FriendBlock $b) => $b->blocked)
                ->map(fn (FriendBlock $b) => Friends::person($b->blocked))->values()->all(),
            'max'     => Friends::MAX,
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'share_sessions' => 'sometimes|boolean',
            'show_numbers'   => 'sometimes|boolean',
            'in_leaderboard' => 'sometimes|boolean',
            'plan_default'   => ['sometimes', Rule::in(Friendship::LEVELS)],
        ]);

        $this->friends->settings($request->user())->update($data);

        return back();
    }

    public function renewLink(Request $request): RedirectResponse
    {
        $this->friends->renewCode($request->user());

        return back()->with('success', 'Dein Code und dein Link sind neu. Die alten gelten nicht mehr.');
    }

    /**
     * Freundescode eintippen (Jan, 09.12.2026). Führt auf dieselbe Seite wie
     * der Link: verbunden wird erst mit dem Knopf dort.
     */
    public function enterCode(Request $request): RedirectResponse
    {
        $data  = $request->validate(['code' => ['required', 'string', 'max:40']]);
        $code  = Friends::normalize($data['code']);
        $owner = $this->friends->byCode($code);

        if (! $owner || $this->friends->isBlocked($request->user(), $owner)) {
            return back()->withErrors(['code' => 'Diesen Code gibt es nicht. Prüf ihn noch einmal.']);
        }
        if ($owner->id === $request->user()->id) {
            return back()->withErrors(['code' => 'Das ist dein eigener Code.']);
        }

        return redirect()->route('friends.join', ['code' => $code]);
    }

    // ── Verbinden ─────────────────────────────────────────────────────

    /** Der Einladungslink: zeigt, wer einlädt. Verbunden wird erst per Knopf. */
    public function join(Request $request, string $code): Response|RedirectResponse
    {
        $me    = $request->user();
        $owner = $this->friends->byCode($code);

        if ($owner && $me->hasFriends() && $this->friends->areFriends($me, $owner)) {
            return redirect()->route('friends.show', $owner->id);
        }

        return Inertia::render('Friends/Join', [
            'code'   => $code,
            'owner'  => $owner ? Friends::person($owner) : null,
            'state'  => match (true) {
                ! $owner                                 => 'invalid',
                $owner->id === $me->id                   => 'self',
                ! $me->hasFriends()                      => 'disabled',
                $this->friends->isBlocked($me, $owner)   => 'invalid',
                default                                  => 'ready',
            },
            'default' => $me->hasFriends() ? $this->friends->settings($me)->plan_default : 'none',
        ]);
    }

    public function accept(Request $request, string $code, AdminPushService $messages): RedirectResponse
    {
        $me    = $request->user();
        $owner = $this->friends->byCode($code);
        abort_unless($owner && $me->hasFriends(), 404);

        $result = $this->friends->connect($me, $owner);

        if ($result === Friends::CONNECTED) {
            $messages->notify($owner, 'Neuer Freund', Friends::first($me) . ' und du seid jetzt in Zone3 verbunden.', route('friends.show', $me->id, false));

            return redirect()->route('friends.show', $owner->id)->with('success', 'Ihr seid verbunden.');
        }

        return match ($result) {
            Friends::ALREADY => redirect()->route('friends.show', $owner->id),
            Friends::FULL    => back()->with('error', 'Mehr als ' . Friends::MAX . ' Freunde gehen nicht.'),
            default          => back()->with('error', 'Dieser Link funktioniert nicht.'),
        };
    }

    // ── Anfeuern ──────────────────────────────────────────────────────

    public function cheer(Request $request, User $user, FriendCheers $cheers): JsonResponse
    {
        $data = $request->validate([
            'date'    => 'required|date_format:Y-m-d',
            'message' => 'nullable|string|max:' . \App\Models\Cheer::MAX,
        ]);

        $cheer = $cheers->cheer($request->user(), $user, CarbonImmutable::parse($data['date']), $data['message'] ?? null);
        abort_unless($cheer, 422, 'An diesem Tag gibt es nichts anzufeuern.');

        return response()->json(['cheered' => true, 'message' => $cheer->message, 'today' => $cheer->for_date->isToday()]);
    }

    // ── Erledigte Einheit: ansehen, reagieren, kommentieren ───────────

    public function session(Request $request, TrainingSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);
        $session->load(['activity', 'user:id,name,avatar']);

        return response()->json([
            'card'     => $this->feed->card($session, $request->user()),
            'comments' => $this->feed->comments($session, $request->user()),
            'max'      => SessionComment::MAX,
        ]);
    }

    /** Die eigene Einheit: teilen oder nicht, und der eigene Satz dazu. */
    public function updateSession(Request $request, TrainingSession $session): JsonResponse
    {
        abort_unless($session->user_id === $request->user()->id && $this->visibility->shareable($session->load('activity')), 404);

        $data = $request->validate([
            'shared' => 'sometimes|boolean',
            'note'   => 'sometimes|nullable|string|max:280',
        ]);

        // Ohne Beobachter: an den Uhren und am Plan ändert das nichts.
        TrainingSession::withoutEvents(function () use ($session, $data) {
            $session->forceFill(array_filter([
                'friends_shared' => array_key_exists('shared', $data) ? (bool) $data['shared'] : null,
                'friends_note'   => array_key_exists('note', $data) ? (filled($data['note']) ? trim($data['note']) : '') : null,
            ], fn ($v) => $v !== null));
            if ($session->friends_note === '') {
                $session->friends_note = null;
            }
            $session->saveQuietly();
        });

        $session->load('user:id,name,avatar');

        return response()->json(['card' => $this->feed->card($session, $request->user())]);
    }

    public function react(Request $request, TrainingSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session, shared: true);
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(SessionReaction::KINDS))]]);
        $me   = $request->user();

        $existing = SessionReaction::where('training_session_id', $session->id)->where('user_id', $me->id)->first();
        if ($existing && $existing->kind === $data['kind']) {
            $existing->delete();
        } else {
            SessionReaction::updateOrCreate(
                ['training_session_id' => $session->id, 'user_id' => $me->id],
                ['kind' => $data['kind']],
            );
        }

        $session->load(['activity', 'user:id,name,avatar']);

        return response()->json(['card' => $this->feed->card($session, $me)]);
    }

    public function comment(Request $request, TrainingSession $session, AdminPushService $messages): JsonResponse
    {
        $this->authorizeSession($request, $session, shared: true);
        $data = $request->validate(['body' => 'required|string|max:' . SessionComment::MAX]);
        $me   = $request->user();

        $comment = SessionComment::create([
            'training_session_id' => $session->id,
            'user_id'             => $me->id,
            'body'                => trim($data['body']),
        ]);

        if ($session->user_id !== $me->id && ($owner = User::find($session->user_id))) {
            $messages->notify(
                $owner,
                Friends::first($me) . ' hat kommentiert',
                Str::limit($comment->body, 120),
                route('friends.index', ['einheit' => $session->id], false),
            );
        }

        return response()->json(['comments' => $this->feed->comments($session, $me)]);
    }

    /** Löschen darf, wer geschrieben hat, und wem die Einheit gehört. */
    public function destroyComment(Request $request, SessionComment $comment): JsonResponse
    {
        $me      = $request->user();
        $session = $comment->session;
        abort_unless($comment->user_id === $me->id || $session?->user_id === $me->id, 404);

        $comment->delete();

        return response()->json(['comments' => $session ? $this->feed->comments($session, $me) : []]);
    }

    /** Melden: der Meldende sieht den Kommentar nicht mehr, die Admins entscheiden. */
    public function reportComment(Request $request, SessionComment $comment, WebPushService $push): JsonResponse
    {
        $me      = $request->user();
        $session = $comment->session;
        abort_unless($session && $comment->user_id !== $me->id, 404);
        $this->authorizeSession($request, $session);

        if (! $comment->reported_at) {
            $comment->update(['reported_at' => now(), 'reported_by' => $me->id]);

            foreach (User::where('is_admin', true)->get() as $admin) {
                try {
                    $push->sendToUser($admin, 'Kommentar gemeldet', Str::limit($comment->body, 120), '/admin/postfach');
                } catch (Throwable $e) {
                    Log::warning('Kommentar-Meldung: Push ging nicht raus', ['admin_id' => $admin->id, 'error' => $e->getMessage()]);
                }
            }
        }

        return response()->json(['comments' => $this->feed->comments($session, $me)]);
    }

    // ── Hilfen ────────────────────────────────────────────────────────

    private function authorizeSession(Request $request, TrainingSession $session, bool $shared = false): void
    {
        $session->loadMissing('activity');
        abort_unless($this->visibility->canSee($request->user(), $session), 404);

        // Reagieren und kommentieren geht nur, solange die Einheit geteilt ist.
        if ($shared) {
            abort_unless($this->visibility->shares($session, $this->friends->settings($session->user_id)), 404);
        }
    }

    /** @return list<array<string, mixed>> */
    private function friendRows(User $user): array
    {
        $mine   = Friendship::where('user_id', $user->id)->pluck('plan_level', 'friend_id');
        $theirs = Friendship::where('friend_id', $user->id)->pluck('plan_level', 'user_id');

        return $this->friends->of($user)->map(fn (User $f) => Friends::person($f) + [
            'mine'   => $mine[$f->id] ?? 'none',
            'theirs' => $theirs[$f->id] ?? 'none',
        ])->values()->all();
    }
}
