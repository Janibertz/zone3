<?php

namespace App\Services\Friends;

use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\CrewMessage;
use App\Models\CrewMessageReaction;
use App\Models\FriendBlock;
use App\Models\SessionReaction;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Admin\AdminPushService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Der Chat einer Crew (Jan, 13.12.2026). Jans Regeln:
 *
 * - fortlaufend, neueste unten; nur Text bis 280 Zeichen und die fünf
 *   Reaktionen der Timeline;
 * - Mitteilung über Telegram, sonst Push, höchstens eine je Crew und Stunde,
 *   je Crew stummschaltbar;
 * - Autor und Gründer löschen, jedes Mitglied kann melden (Admin-Postfach);
 * - Zone3 schreibt selbst Zeilen („… hat eine Einheit erledigt“,
 *   „Wochenziel geschafft“), ohne Zahlen und ohne Grund;
 * - Nachrichten bleiben unbegrenzt, ein neues Mitglied sieht sie ab seinem
 *   Beitritt.
 *
 * Diese Klasse ist die eine Stelle für alles, was im Chat steht und wer es
 * sieht. Eine Systemzeile wird je Betrachter geschrieben: welche Einheit
 * erledigt wurde, steht nur da, wenn das Mitglied sie dem Betrachter als
 * Freund zeigt ({@see FriendVisibility}); sonst heißt es „eine Einheit“.
 * Systemzeilen lösen keine Mitteilung aus und zählen nicht als ungelesen.
 */
class CrewChat
{
    /** So viele Zeilen kommen je Abruf. */
    public const PAGE = 50;

    /** Beim Nachfragen (alle paar Sekunden) höchstens so viele. */
    private const WINDOW = 300;

    /** Zwischen zwei Mitteilungen einer Crew an dasselbe Mitglied. */
    public const NOTIFY_EVERY_MINUTES = 60;

    /** So lange darf eine Nachricht liegen, bevor die Mitteilung rausgeht (wer gerade liest, bekommt keine). */
    public const NOTIFY_AFTER_SECONDS = 60;

    public function __construct(
        private Friends $friends,
        private FriendVisibility $visibility,
        private AdminPushService $messages,
    ) {}

    // ── Lesen ───────────────────────────────────────────────────────────

    /**
     * Was `$viewer` im Chat sieht: ab seinem Beitritt, ohne Nachrichten von
     * Leuten, die er blockiert hat (oder die ihn), ohne was er gemeldet hat.
     */
    public function visible(Crew $crew, User $viewer, ?CrewMember $member = null): Builder
    {
        $member ??= $this->member($crew, $viewer);
        $blocked  = $this->blockedIds($viewer);

        return CrewMessage::where('crew_id', $crew->id)
            ->when($member?->joined_at, fn ($q, $at) => $q->where('created_at', '>=', $at))
            ->when($blocked->isNotEmpty(), fn ($q) => $q->where(fn ($w) => $w->whereNull('user_id')->orWhereNotIn('user_id', $blocked)))
            ->where(fn ($q) => $q->whereNull('reported_by')->orWhere('reported_by', '!=', $viewer->id));
    }

    /**
     * Die Zeilen für die Seite. Ohne Angabe die neuesten; `from` = alles ab
     * dieser Zeile (so kommen beim Nachfragen auch Löschungen und
     * Reaktionen an), `before` = ältere.
     *
     * @return array{messages: list<array<string, mixed>>, more: bool, unread: int, first_new: ?int}
     */
    public function page(Crew $crew, User $viewer, ?int $from = null, ?int $before = null, bool $read = true): array
    {
        $member = $this->member($crew, $viewer);
        $query  = $this->visible($crew, $viewer, $member)->with(['user', 'subject', 'session', 'reactions', 'share.user']);

        if ($from) {
            $rows = $query->where('id', '>=', $from)->orderByDesc('id')->limit(self::WINDOW)->get();
            $more = null;
        } else {
            $rows = $query->when($before, fn ($q) => $q->where('id', '<', $before))->orderByDesc('id')->limit(self::PAGE + 1)->get();
            $more = $rows->count() > self::PAGE;
            $rows = $rows->take(self::PAGE);
        }

        // Bis hierhin war gelesen: die Seite setzt davor die Marke „Neu“.
        $readAt    = $member?->chat_read_at ?? $member?->joined_at;
        $firstNew  = $readAt ? $rows->filter(fn (CrewMessage $m) => $m->isText() && $m->user_id !== $viewer->id && $m->created_at->gt($readAt))->min('id') : null;
        $friendIds = $this->friends->ids($viewer);
        $out       = $rows->reverse()->map(fn (CrewMessage $m) => $this->present($m, $crew, $viewer, $friendIds))->filter()->values()->all();

        if ($read && $member) {
            $member->update(['chat_read_at' => now()]);
        }

        return [
            'messages'  => $out,
            'more'      => $more,
            'unread'    => $read ? 0 : $this->unread($crew, $viewer, $member),
            'first_new' => $firstNew,
        ];
    }

    /** Ungelesene Nachrichten anderer (keine Systemzeilen). */
    public function unread(Crew $crew, User $viewer, ?CrewMember $member = null): int
    {
        $member ??= $this->member($crew, $viewer);
        if (! $member) {
            return 0;
        }

        return $this->visible($crew, $viewer, $member)
            ->where('kind', CrewMessage::TEXT)
            ->where('user_id', '!=', $viewer->id)
            ->when($member->chat_read_at, fn ($q, $at) => $q->where('created_at', '>', $at))
            ->count();
    }

    /**
     * Ungelesenes über alle Crews: für den Punkt am Freunde-Knopf und am
     * Reiter „Crew“. Stumm geschaltete Crews zählen dort nicht mit (Jan,
     * 16.12.2026), an ihrer eigenen Karte schon.
     */
    public function unreadAll(User $viewer): int
    {
        $rows = CrewMember::with('crew')->where('user_id', $viewer->id)->where('status', CrewMember::ACTIVE)
            ->where('chat_muted', false)->get();

        return (int) $rows->filter(fn (CrewMember $m) => $m->crew)->sum(fn (CrewMember $m) => $this->unread($m->crew, $viewer, $m));
    }

    /**
     * Die neueste Nachricht eines Mitglieds als Zeile (Crew-Seite, Karte auf
     * Heute), dazu wie viele ungelesen sind und ob der Chat stumm ist.
     *
     * @return array{unread:int, muted:bool, last:?array<string, mixed>}
     */
    public function summary(Crew $crew, User $viewer): array
    {
        $member = $this->member($crew, $viewer);
        $last   = $this->visible($crew, $viewer, $member)->with('user')->where('kind', CrewMessage::TEXT)->latest('id')->first();

        return [
            'unread' => $this->unread($crew, $viewer, $member),
            'muted'  => (bool) $member?->chat_muted,
            'last'   => $last && $last->user ? [
                'id'     => $last->id,
                'author' => $this->author($last->user, $viewer, $this->friends->ids($viewer)),
                'text'   => $last->session_share_id ? ('hat eine Einheit geteilt' . ($last->body ? ' · ' . $last->body : '')) : $last->body,
                'at'     => $last->created_at->toIso8601String(),
            ] : null,
        ];
    }

    // ── Schreiben ───────────────────────────────────────────────────────

    public function post(Crew $crew, User $author, string $text): ?CrewMessage
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || ! $this->member($crew, $author)) {
            return null;
        }
        $message = CrewMessage::create([
            'crew_id' => $crew->id,
            'kind'    => CrewMessage::TEXT,
            'user_id' => $author->id,
            'body'    => mb_substr($text, 0, CrewMessage::MAX),
        ]);
        // Wer schreibt, hat gelesen.
        $this->member($crew, $author)?->update(['chat_read_at' => now()]);

        return $message;
    }

    /** Löschen darf der Autor und der Gründer. Systemzeilen löscht niemand. */
    public function canDelete(CrewMessage $message, Crew $crew, User $user): bool
    {
        return $message->isText() && ($message->user_id === $user->id || $crew->isFounder($user));
    }

    public function delete(CrewMessage $message, Crew $crew, User $user): bool
    {
        return $this->canDelete($message, $crew, $user) && (bool) $message->delete();
    }

    /** Eine Reaktion setzen; dieselbe noch einmal nimmt sie zurück. */
    public function react(CrewMessage $message, User $user, string $kind): void
    {
        if (! isset(SessionReaction::KINDS[$kind])) {
            return;
        }
        $mine = CrewMessageReaction::where('crew_message_id', $message->id)->where('user_id', $user->id)->first();
        if ($mine && $mine->kind === $kind) {
            $mine->delete();

            return;
        }
        CrewMessageReaction::updateOrCreate(['crew_message_id' => $message->id, 'user_id' => $user->id], ['kind' => $kind]);
    }

    /**
     * Melden: der Meldende sieht die Nachricht nicht mehr, die Admins
     * bekommen sie ins Postfach. True, wenn das die erste Meldung war.
     */
    public function report(CrewMessage $message, User $user): bool
    {
        if (! $message->isText() || $message->user_id === $user->id || $message->reported_at !== null) {
            return false;
        }

        return $message->update(['reported_at' => now(), 'reported_by' => $user->id]);
    }

    public function mute(Crew $crew, User $user, bool $muted): void
    {
        $this->member($crew, $user)?->update(['chat_muted' => $muted]);
    }

    // ── Zeilen von Zone3 ────────────────────────────────────────────────

    /**
     * Eine Planeinheit der laufenden Woche wurde erledigt: in jeder Crew des
     * Athleten steht eine Zeile. Hat er damit alles geschafft, heißt sie so;
     * hat die Crew damit ihr Wochenziel erreicht, folgt die Zeile dazu.
     */
    public function sessionDone(TrainingSession $session): void
    {
        if (! $this->counts($session) || $session->status !== 'completed') {
            return;
        }
        $crews = $this->crewsOf($session->user_id);
        if ($crews->isEmpty()) {
            return;
        }
        $monday = CarbonImmutable::today()->startOfWeek();
        $mine   = app(Crews::class)->tally(collect([$session->user_id]), $monday, $monday->endOfWeek())[$session->user_id] ?? null;
        $all    = $mine && $mine['total'] > 0 && $mine['done'] === $mine['total'];

        foreach ($crews as $crew) {
            $this->line($crew, 'done', "done:{$session->id}", $session->user_id, $session->id);
            if ($all) {
                $this->line($crew, 'all', "all:{$session->user_id}:{$monday->toDateString()}", $session->user_id);
            }
            if ($this->reached($crew)) {
                $this->line($crew, 'reached', "reached:{$monday->toDateString()}");
            }
        }
    }

    /** Die Einheit ist doch nicht erledigt (Aktivität gelöscht, neu zugeordnet): die Zeilen gehen wieder. */
    public function sessionUndone(TrainingSession $session): void
    {
        $crews = $this->crewsOf($session->user_id);
        if ($crews->isEmpty()) {
            return;
        }
        $monday = CarbonImmutable::today()->startOfWeek()->toDateString();
        CrewMessage::whereIn('crew_id', $crews->pluck('id'))
            ->whereIn('event_key', ["done:{$session->id}", "all:{$session->user_id}:{$monday}"])
            ->delete();
        foreach ($crews as $crew) {
            if (! $this->reached($crew)) {
                CrewMessage::where('crew_id', $crew->id)->where('event_key', "reached:{$monday}")->delete();
            }
        }
    }

    /** Ein neues Mitglied ist dabei. */
    public function joined(Crew $crew, User $user): void
    {
        $this->line($crew, 'joined', "joined:{$user->id}:" . now()->format('YmdHi'), $user->id);
    }

    /** Die Woche ist geschlossen: geschafft (falls die Zeile noch fehlt) oder sachlich verfehlt. */
    public function weekClosed(Crew $crew, CarbonImmutable $monday, bool $reached): void
    {
        $reached
            ? $this->line($crew, 'reached', "reached:{$monday->toDateString()}")
            : $this->line($crew, 'missed', "missed:{$monday->toDateString()}");
    }

    // ── Mitteilungen ────────────────────────────────────────────────────

    /**
     * Wer ungelesene Nachrichten hat, bekommt Bescheid: höchstens einmal je
     * Crew und Stunde, nicht für stumme Crews, nicht für Systemzeilen.
     * Gibt die Zahl der Mitteilungen zurück.
     */
    public function notifyDue(?CarbonImmutable $now = null): int
    {
        $now   ??= CarbonImmutable::now();
        $settled = $now->subSeconds(self::NOTIFY_AFTER_SECONDS);
        // Nur Crews, in denen zuletzt geschrieben wurde. Sechs Stunden decken
        // die Stunde Abstand und einen Ausfall des Zeitplans.
        $crewIds = CrewMessage::where('kind', CrewMessage::TEXT)
            ->where('created_at', '>', $now->subHours(6))
            ->where('created_at', '<=', $settled)
            ->distinct()->pluck('crew_id');
        if ($crewIds->isEmpty()) {
            return 0;
        }

        $members = CrewMember::with(['crew', 'user'])
            ->whereIn('crew_id', $crewIds)
            ->where('status', CrewMember::ACTIVE)
            ->where('chat_muted', false)
            ->where(fn ($q) => $q->whereNull('chat_notified_at')->orWhere('chat_notified_at', '<=', $now->subMinutes(self::NOTIFY_EVERY_MINUTES)))
            ->get();

        $sent = 0;
        foreach ($members as $member) {
            if (! $member->crew || ! $member->user) {
                continue;
            }
            $since = collect([$member->joined_at, $member->chat_read_at, $member->chat_notified_at])->filter()->max();
            $fresh = $this->visible($member->crew, $member->user, $member)->with('user')
                ->where('kind', CrewMessage::TEXT)
                ->where('user_id', '!=', $member->user_id)
                ->when($since, fn ($q) => $q->where('created_at', '>', $since))
                ->orderBy('id')->get()->filter(fn (CrewMessage $m) => $m->user);
            if ($fresh->isEmpty() || $fresh->first()->created_at->gt($settled)) {
                continue;
            }

            $names = $fresh->map(fn (CrewMessage $m) => Friends::first($m->user));
            $one   = $fresh->first();
            $body  = $fresh->count() === 1
                ? $names->first() . ': ' . ($one->session_share_id
                    ? 'hat eine Einheit geteilt' . ($one->body ? ' · ' . $one->body : '')
                    : $one->body)
                : $fresh->count() . ' neue Nachrichten von ' . FriendFeed::names($names);
            $member->update(['chat_notified_at' => $now]);
            try {
                $this->messages->notify($member->user, $member->crew->name, $body, self::url($member->crew));
                $sent++;
            } catch (Throwable $e) {
                Log::warning('Crew-Chat: Mitteilung nicht zugestellt', ['user_id' => $member->user_id, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    public static function url(Crew $crew): string
    {
        return route('friends.crews.show', ['crew' => $crew->id, 'tab' => 'chat'], false);
    }

    // ── Hilfen ──────────────────────────────────────────────────────────

    /**
     * Eine Zeile so, wie `$viewer` sie liest. Null, wenn sie niemanden mehr
     * hat, von dem sie handelt.
     *
     * @return array<string, mixed>|null
     */
    private function present(CrewMessage $m, Crew $crew, User $viewer, Collection $friendIds): ?array
    {
        $text = $m->isText() ? $m->body : $this->systemText($m, $viewer);
        // Eine geteilte Einheit ist eine Nachricht des Absenders, der Text ist freiwillig.
        $share = $m->isText() && $m->session_share_id && $m->share ? app(SessionShares::class)->chatCard($m->share, $viewer) : null;
        if (($text === null && ! $share) || ($m->isText() && ! $m->user)) {
            return null;
        }
        $kinds = $m->reactions->countBy('kind');

        return [
            'id'     => $m->id,
            'kind'   => $m->kind,
            'event'  => $m->event,
            'text'   => $text,
            'at'     => $m->created_at->toIso8601String(),
            'mine'   => $m->isText() && $m->user_id === $viewer->id,
            'author' => $m->isText() ? $this->author($m->user, $viewer, $friendIds) : null,
            'reactions' => [
                'kinds' => $kinds->all(),
                'total' => $m->reactions->count(),
                'mine'  => $m->reactions->firstWhere('user_id', $viewer->id)?->kind,
            ],
            'share'      => $share,
            'can_delete' => $this->canDelete($m, $crew, $viewer),
            'can_report' => $m->isText() && $m->user_id !== $viewer->id,
        ];
    }

    /** Vorname, Initialen, Bild: mehr sieht die Crew von einem Mitglied nicht. */
    private function author(User $u, User $viewer, Collection $friendIds): array
    {
        return [
            'id'       => $u->id,
            'first'    => Friends::first($u),
            'initials' => Friends::initials($u),
            'avatar'   => $u->avatar,
            'me'       => $u->id === $viewer->id,
            'friend'   => $friendIds->contains($u->id),
        ];
    }

    private function systemText(CrewMessage $m, User $viewer): ?string
    {
        if (in_array($m->event, ['done', 'all', 'joined', 'took'], true) && ! $m->subject) {
            return null;
        }
        $me   = $m->subject_id === $viewer->id;
        $name = $m->subject ? Friends::first($m->subject) : '';

        return match ($m->event) {
            'done' => (function () use ($m, $viewer, $me, $name) {
                $who = $me ? 'Du hast' : "{$name} hat";
                // Welche Einheit es war, nur wenn das Mitglied sie dem Betrachter zeigt.
                $label = $m->session && $this->visibility->canSee($viewer, $m->session) ? self::label($m->session) : null;

                return $label ? "{$who} eine Einheit erledigt: {$label}." : "{$who} eine Einheit erledigt.";
            })(),
            'all'     => $me ? 'Du hast diese Woche alles geschafft.' : "{$name} hat diese Woche alles geschafft.",
            'joined'  => $me ? 'Du bist jetzt dabei.' : "{$name} ist jetzt dabei.",
            'took'    => $me ? 'Du hast die Einheit übernommen.' : "{$name} hat die Einheit übernommen.",
            'reached' => 'Wochenziel geschafft.',
            'missed'  => 'Diese Woche hat es nicht gereicht. Am Montag geht es neu los.',
            default   => null,
        };
    }

    private static function label(TrainingSession $s): string
    {
        if ($s->type === 'cross_training' && $s->sport_type) {
            return $s->sportLabel();
        }

        return TrainingSession::TYPE_LABELS[$s->type] ?? 'Einheit';
    }

    /** Zählt die Einheit für das Wochenziel (wie {@see Crews::tally()}) und liegt sie in der laufenden Woche? */
    private function counts(TrainingSession $s): bool
    {
        if ($s->type === 'rest' || $s->was_unplanned || ! $s->planned_date) {
            return false;
        }
        $monday = CarbonImmutable::today()->startOfWeek();

        return $s->planned_date->betweenIncluded($monday, $monday->endOfWeek());
    }

    private function reached(Crew $crew): bool
    {
        $crews = app(Crews::class);
        $ids   = $crews->activeIds($crew);
        if ($ids->count() < Crews::MIN) {
            return false;
        }
        $week   = $crews->current($crew);
        $monday = CarbonImmutable::parse($week->week_start);

        return Crews::standing($ids, $crews->tally($ids, $monday, $monday->addDays(6)), $week->target_pct)['reached'];
    }

    /** Eine Systemzeile, je Crew und Anlass höchstens einmal. */
    private function line(Crew $crew, string $event, string $key, ?int $subjectId = null, ?int $sessionId = null): void
    {
        try {
            CrewMessage::firstOrCreate(
                ['crew_id' => $crew->id, 'event_key' => $key],
                ['kind' => CrewMessage::SYSTEM, 'event' => $event, 'subject_id' => $subjectId, 'training_session_id' => $sessionId],
            );
        } catch (UniqueConstraintViolationException) {
            // Zwei Wege zur selben Zeit: die Zeile steht schon.
        }
    }

    /** @return Collection<int, Crew> */
    private function crewsOf(int $userId): Collection
    {
        return Crew::whereIn('id', CrewMember::where('user_id', $userId)->where('status', CrewMember::ACTIVE)->select('crew_id'))->get();
    }

    private function member(Crew $crew, User $user): ?CrewMember
    {
        return CrewMember::where('crew_id', $crew->id)->where('user_id', $user->id)->where('status', CrewMember::ACTIVE)->first();
    }

    /** Wen `$viewer` blockiert hat und wer ihn. */
    private function blockedIds(User $viewer): Collection
    {
        return FriendBlock::where('user_id', $viewer->id)->pluck('blocked_id')
            ->merge(FriendBlock::where('blocked_id', $viewer->id)->pluck('user_id'))
            ->unique()->values();
    }
}
