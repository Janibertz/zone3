<?php

namespace App\Services\Friends;

use App\Models\FriendBlock;
use App\Models\FriendSetting;
use App\Models\Friendship;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Wer mit wem befreundet ist (Paket A, Jan 09.12.2026).
 *
 * Eine Freundschaft sind zwei Zeilen in `friendships`, je Richtung eine: so
 * hängt an jeder Richtung, was der eine dem anderen vom Plan zeigt. Verbunden
 * wird über den persönlichen Link oder QR-Code ({@see code()}); wer ihn
 * bestätigt, ist befreundet. Höchstens {@see MAX} Freunde je Konto.
 *
 * Was Freunde sehen, entscheidet {@see FriendVisibility}, nicht diese Klasse.
 */
class Friends
{
    public const MAX = 150;

    /** Ergebnisse von {@see connect()}. */
    public const CONNECTED = 'connected';
    public const ALREADY   = 'already';
    public const SELF      = 'self';
    public const BLOCKED   = 'blocked';
    public const FULL      = 'full';
    public const DISABLED  = 'disabled';

    public function settings(User|int $user): FriendSetting
    {
        return FriendSetting::firstOrCreate(['user_id' => $user instanceof User ? $user->id : $user]);
    }

    /** Der Code im persönlichen Link; entsteht beim ersten Aufruf. */
    public function code(User $user): string
    {
        if (! $user->friend_code || ! self::isCode($user->friend_code)) {
            $user->forceFill(['friend_code' => $this->freshCode()])->save();
        }

        return $user->friend_code;
    }

    /** Ein neuer Link macht den alten tot; bestehende Freunde bleiben. */
    public function renewCode(User $user): string
    {
        $user->forceFill(['friend_code' => $this->freshCode()])->save();

        return $user->friend_code;
    }

    public function byCode(string $code): ?User
    {
        $code = self::normalize($code);
        $user = $code === '' ? null : User::where('friend_code', $code)->first();

        return $user && $user->hasFriends() ? $user : null;
    }

    public function link(User $user): string
    {
        return route('friends.join', ['code' => $this->code($user)]);
    }

    /**
     * Die IDs der Freunde, die Freunde noch nutzen dürfen.
     *
     * @return Collection<int, int>
     */
    public function ids(User|int $user): Collection
    {
        return Friendship::query()
            ->where('friendships.user_id', $user instanceof User ? $user->id : $user)
            ->join('users', 'users.id', '=', 'friendships.friend_id')
            ->where('users.friends_enabled', true)
            ->pluck('friendships.friend_id')
            ->map(fn ($id) => (int) $id);
    }

    /** @return Collection<int, User> nach Namen */
    public function of(User $user): Collection
    {
        return User::whereIn('id', $this->ids($user))->orderBy('name')->get();
    }

    public function count(User $user): int
    {
        return $this->ids($user)->count();
    }

    public function areFriends(User|int $a, User|int $b): bool
    {
        $a = $a instanceof User ? $a->id : $a;
        $b = $b instanceof User ? $b->id : $b;

        return $a !== $b && $this->ids($a)->contains($b);
    }

    public function isBlocked(User $a, User $b): bool
    {
        return FriendBlock::where(fn ($q) => $q->where('user_id', $a->id)->where('blocked_id', $b->id))
            ->orWhere(fn ($q) => $q->where('user_id', $b->id)->where('blocked_id', $a->id))
            ->exists();
    }

    /**
     * Zwei Konten verbinden. Jede Richtung beginnt mit der Vorgabe dessen,
     * der zeigt (`plan_default`).
     */
    public function connect(User $a, User $b): string
    {
        if ($a->id === $b->id) {
            return self::SELF;
        }
        if (! $a->hasFriends() || ! $b->hasFriends()) {
            return self::DISABLED;
        }
        if ($this->isBlocked($a, $b)) {
            return self::BLOCKED;
        }
        if (Friendship::where('user_id', $a->id)->where('friend_id', $b->id)->exists()) {
            return self::ALREADY;
        }
        if ($this->count($a) >= self::MAX || $this->count($b) >= self::MAX) {
            return self::FULL;
        }

        DB::transaction(function () use ($a, $b) {
            foreach ([[$a, $b], [$b, $a]] as [$from, $to]) {
                Friendship::firstOrCreate(
                    ['user_id' => $from->id, 'friend_id' => $to->id],
                    ['plan_level' => $this->settings($from)->plan_default],
                );
            }
        });

        return self::CONNECTED;
    }

    public function remove(User $a, User $b): void
    {
        Friendship::where(fn ($q) => $q->where('user_id', $a->id)->where('friend_id', $b->id))
            ->orWhere(fn ($q) => $q->where('user_id', $b->id)->where('friend_id', $a->id))
            ->delete();
    }

    /** Blockieren trennt und verhindert ein neues Verbinden, in beide Richtungen. */
    public function block(User $user, User $other): void
    {
        $this->remove($user, $other);
        FriendBlock::firstOrCreate(['user_id' => $user->id, 'blocked_id' => $other->id]);
    }

    public function unblock(User $user, User $other): void
    {
        FriendBlock::where('user_id', $user->id)->where('blocked_id', $other->id)->delete();
    }

    /** Was `$owner` dem `$viewer` vom Plan zeigt: none, week oder full. */
    public function planLevel(User|int $owner, User|int $viewer): string
    {
        $owner  = $owner instanceof User ? $owner->id : $owner;
        $viewer = $viewer instanceof User ? $viewer->id : $viewer;

        return Friendship::where('user_id', $owner)->where('friend_id', $viewer)->value('plan_level') ?? 'none';
    }

    public function setPlanLevel(User $owner, User $viewer, string $level): void
    {
        Friendship::where('user_id', $owner->id)->where('friend_id', $viewer->id)
            ->update(['plan_level' => in_array($level, Friendship::LEVELS, true) ? $level : 'none']);
    }

    /** So heißt jemand für seine Freunde: der Vorname. */
    public static function first(User $user): string
    {
        return Str::before(trim((string) $user->name), ' ') ?: 'Jemand';
    }

    /** @return array{id:int,name:string,first:string,initials:string,avatar:?string} */
    public static function person(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'first' => self::first($user), 'initials' => self::initials($user), 'avatar' => $user->avatar];
    }

    /**
     * Die Initialen im Kreis: Vor- und Nachname („LT“), überall dieselben
     * (Jan, 11.12.2026). Sie reisen eigens mit, weil manche Ansicht nur den
     * Vornamen bekommt und der Kreis dort sonst „LE“ zeigte.
     */
    public static function initials(User $user): string
    {
        $parts = preg_split('/\s+/u', trim((string) $user->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) >= 2) {
            return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr(end($parts), 0, 1));
        }

        return mb_strtoupper(mb_substr($parts[0] ?? 'U', 0, 2));
    }

    /**
     * Der Freundescode (Jan, 09.12.2026): acht Zeichen, zum Abtippen und
     * Ansagen. Ohne 0/O, 1/I/L, damit man sich nicht verliest. Derselbe Code
     * steckt im Link und im QR-Code; ein neuer macht alle drei Wege tot.
     */
    public const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    public const CODE_LENGTH   = 8;

    /** So wird der Code gezeigt: „K7QF-3MXA“. */
    public static function display(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    /** Eingabe egal wie: klein, mit Strich oder Leerzeichen. */
    public static function normalize(string $input): string
    {
        return mb_substr(Str::upper(preg_replace('/[^A-Za-z0-9]/', '', $input) ?? ''), 0, 24);
    }

    public static function isCode(string $code): bool
    {
        return strlen($code) === self::CODE_LENGTH && strspn($code, self::CODE_ALPHABET) === self::CODE_LENGTH;
    }

    public function freshCode(): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $max)];
            }
        } while (User::where('friend_code', $code)->exists());

        return $code;
    }
}
