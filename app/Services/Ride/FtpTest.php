<?php

namespace App\Services\Ride;

use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Triathlon\TriathlonWorkouts;

/**
 * FTP-Test in Zone3 Ride (Jan, 24.12.2026: „beide Tests“, nach dem Vorbild
 * von Zwift und ROUVY).
 *
 * - **Rampentest** (`ftp_ramp`, sanft `ftp_ramp_lite`): feste Watt, jede
 *   Minute eine Stufe mehr, bis es nicht mehr geht. FTP = 75 % der besten
 *   Minute der Rampe. Braucht keine FTP im Profil und läuft ganz im
 *   ERG-Modus.
 * - **20-Minuten-Test** (`ftp_test`, derselbe Baustein wie im Triathlonplan):
 *   im Testblock ist ERG aus, FTP = 95 % des Schnitts.
 *
 * Das Ergebnis ist ein Vorschlag: es steht an der Fahrt
 * (`activities.ride_test_ftp`) und gilt erst nach „Übernehmen“.
 */
class FtpTest
{
    public const RAMP      = 'ftp_ramp';
    public const RAMP_LITE = 'ftp_ramp_lite';
    public const TWENTY    = TriathlonWorkouts::FTP_TEST;

    public const KINDS = [self::RAMP, self::RAMP_LITE, self::TWENTY];

    /** Start, Stufe, höchste Stufe in Watt; Einfahren in Watt. */
    public const RAMPS = [
        self::RAMP      => ['start' => 100, 'step' => 20, 'top' => 600, 'warmup' => 80],
        self::RAMP_LITE => ['start' => 60,  'step' => 10, 'top' => 400, 'warmup' => 50],
    ];

    public const RAMP_WARMUP_MIN   = 5;
    public const RAMP_COOLDOWN_MIN = 5;

    /** Anteil der besten Minute der Rampe bzw. des 20-Minuten-Schnitts. */
    public const RAMP_SHARE   = 0.75;
    public const TWENTY_SHARE = 0.95;

    /** Darunter gibt es kein Ergebnis: drei Stufen der Rampe, 19 der 20 Minuten. */
    public const RAMP_MIN_SECONDS   = 180;
    public const TWENTY_MIN_SECONDS = 1140;

    /**
     * Womit die Fahrseite rechnet, solange keine FTP im Profil steht: der
     * Rampentest fährt feste Watt, die Zahl ist dort nur der Maßstab.
     */
    public const REFERENCE_FTP = 200;

    public const FTP_MIN = 50;
    public const FTP_MAX = 600;

    public static function is(TrainingSession $session): bool
    {
        return in_array($session->workout_variant, self::KINDS, true);
    }

    public static function isRamp(?string $kind): bool
    {
        return isset(self::RAMPS[$kind]);
    }

    /**
     * Der Test als Einheit. Die gespeicherten Schritte sind die Kurzfassung
     * für Details und Kalender; die Stufen der Rampe baut {@see rampSegments()}.
     */
    public static function workout(string $kind): array
    {
        if ($kind === self::TWENTY) {
            return app(TriathlonWorkouts::class)->ftpTest();
        }

        $ramp    = self::RAMPS[$kind];
        $minutes = self::rampSteps($kind);
        $ref     = self::REFERENCE_FTP;

        return [
            'title'        => $kind === self::RAMP_LITE ? 'FTP-Rampentest sanft' : 'FTP-Rampentest',
            'description'  => "Nach dem Einfahren legt der Trainer jede Minute {$ramp['step']} Watt drauf, ab {$ramp['start']} Watt. "
                . 'Bleib sitzen und fahr, bis du die Leistung nicht mehr halten kannst. Hart sind nur die letzten Minuten. '
                . 'Deine FTP sind 75 % deiner besten Minute. Zone3 schlägt sie dir danach vor.',
            'intensity'    => 'high',
            'duration_min' => self::RAMP_WARMUP_MIN + $minutes + self::RAMP_COOLDOWN_MIN,
            'steps'        => [
                self::step('warmup', 'Einfahren', self::RAMP_WARMUP_MIN, $ramp['warmup'] / $ref, $ramp['warmup'] / $ref, 1),
                self::step('work', "Rampe: jede Minute {$ramp['step']} W mehr", $minutes, $ramp['start'] / $ref, $ramp['top'] / $ref, 5),
                self::step('cooldown', 'Ausfahren', self::RAMP_COOLDOWN_MIN, $ramp['warmup'] / $ref, $ramp['warmup'] / $ref, 1),
            ],
            'variant'      => $kind,
        ];
    }

    public static function rampSteps(string $kind): int
    {
        $ramp = self::RAMPS[$kind];

        return intdiv($ramp['top'] - $ramp['start'], $ramp['step']) + 1;
    }

    /**
     * Die Zeitachse des Rampentests: Einfahren, je Minute eine Stufe in festen
     * Watt, Ausfahren. Leistung als Anteil von `$reference`, damit die
     * Fahrseite wie bei jeder Einheit rechnet — heraus kommen genau die Watt.
     *
     * @return list<array<string, mixed>>
     */
    public static function rampSegments(string $kind, int $reference): array
    {
        $ramp  = self::RAMPS[$kind];
        $count = self::rampSteps($kind);
        $share = fn (int $watts) => round($watts / $reference, 4);
        $base  = ['cadence' => null, 'block' => null, 'blocks' => null, 'free' => false, 'fixed' => true, 'test' => null];

        $out   = [];
        $out[] = ['i' => 0, 'kind' => 'warmup', 'label' => 'Einfahren', 'seconds' => self::RAMP_WARMUP_MIN * 60,
            'from' => $share($ramp['warmup']), 'to' => $share($ramp['warmup']), 'low' => $share($ramp['warmup']), 'high' => $share($ramp['warmup']), 'zone' => 1] + $base;

        for ($n = 0; $n < $count; $n++) {
            $watts = $ramp['start'] + $n * $ramp['step'];
            $out[] = ['i' => $n + 1, 'kind' => 'work', 'label' => "Stufe {$watts} W", 'seconds' => 60,
                'from' => $share($watts), 'to' => $share($watts), 'low' => $share($watts), 'high' => $share($watts),
                'zone' => min(5, 1 + intdiv($n * 5, max(1, $count)))] + ['test' => 'ramp'] + $base;
        }

        $out[] = ['i' => $count + 1, 'kind' => 'cooldown', 'label' => 'Ausfahren', 'seconds' => self::RAMP_COOLDOWN_MIN * 60,
            'from' => $share($ramp['warmup']), 'to' => $share($ramp['warmup']), 'low' => $share($ramp['warmup']), 'high' => $share($ramp['warmup']), 'zone' => 1] + $base;

        return $out;
    }

    /**
     * Den Test für heute einplanen (oder den offenen von heute nehmen).
     */
    public static function schedule(User $user, string $kind): TrainingSession
    {
        $open = TrainingSession::currentFor($user)
            ->where('workout_variant', $kind)
            ->where('status', 'planned')
            ->whereDate('planned_date', today())
            ->first();

        if ($open) {
            return $open;
        }

        $test = self::workout($kind);
        $date = today()->toDateString();

        return TrainingSession::create([
            'user_id'          => $user->id,
            'training_plan_id' => null,
            'event_id'         => null,
            'planned_date'     => $date,
            'status'           => 'planned',
            'type'             => 'cross_training',
            'sport_type'       => 'VirtualRide',
            'title'            => $test['title'],
            'description'      => $test['description'],
            'intensity'        => $test['intensity'],
            'duration_min'     => $test['duration_min'],
            'steps'            => $test['steps'],
            'workout_variant'  => $test['variant'],
            'pinned_at'        => now(),
            'sort_order'       => (int) TrainingSession::where('user_id', $user->id)
                ->whereDate('planned_date', $date)->max('sort_order') + 1,
        ]);
    }

    /**
     * Die FTP aus einer Testfahrt, oder null (zu kurz, abgebrochen, unplausibel).
     *
     * @param  list<array<string, mixed>>  $segments  {@see RidePlan::segments()}
     * @param  list<array{i:int, from:int, to:int}>  $laps  Runden der Fahrt in Wanduhr-Sekunden
     * @param  list<array{t:int, w:int|float}>  $samples
     * @return array{ftp:int, basis:int, seconds:int, kind:string}|null
     */
    public static function evaluate(array $segments, array $laps, array $samples): ?array
    {
        $kinds = array_column($segments, 'test', 'i');
        $kind  = collect($kinds)->filter()->first();
        if (! $kind) {
            return null;
        }

        $watts = [];
        foreach ($laps as $lap) {
            if (($kinds[(int) ($lap['i'] ?? -1)] ?? null) !== $kind) {
                continue;
            }
            foreach ($samples as $p) {
                if ($p['t'] >= (int) $lap['from'] && $p['t'] < (int) $lap['to']) {
                    $watts[] = (float) $p['w'];
                }
            }
        }

        $n = count($watts);

        if ($kind === 'ramp') {
            if ($n < self::RAMP_MIN_SECONDS) {
                return null;
            }
            $sum  = array_sum(array_slice($watts, 0, 60));
            $best = $sum;
            for ($i = 60; $i < $n; $i++) {
                $sum += $watts[$i] - $watts[$i - 60];
                $best = max($best, $sum);
            }
            $basis = $best / 60;
            $ftp   = $basis * self::RAMP_SHARE;
        } else {
            if ($n < self::TWENTY_MIN_SECONDS) {
                return null;
            }
            $basis = array_sum($watts) / $n;
            $ftp   = $basis * self::TWENTY_SHARE;
        }

        $ftp = (int) round($ftp);

        return $ftp >= self::FTP_MIN && $ftp <= self::FTP_MAX
            ? ['ftp' => $ftp, 'basis' => (int) round($basis), 'seconds' => $n, 'kind' => $kind]
            : null;
    }

    /**
     * Die Nachricht nach einem FTP-Test, ohne Modell: das Ergebnis und der
     * Weg, es zu übernehmen. Der Test steht nur an der Fahrt aus Zone3 Ride;
     * kam die Fahrt von woanders, gibt es kein Ergebnis von hier.
     */
    public static function reviewFor(TrainingSession $session): string
    {
        $ftp     = (int) ($session->activity?->ride_test_ftp ?? 0);
        $current = (int) ($session->user?->runnerProfile?->ftp ?? 0);

        return match (true) {
            $ftp > 0 && $ftp === $current => "FTP-Test gefahren, das war hart. Deine FTP steht jetzt bei {$ftp} Watt, alle Radeinheiten rechnen damit.",
            $ftp > 0                      => "FTP-Test gefahren, das war hart. Heraus kommen {$ftp} Watt. Übernimm sie unter Ich → Rad, dann rechnen alle Radeinheiten damit.",
            default                       => 'FTP-Test gefahren. Für ein Ergebnis hat es diesmal nicht gereicht, trag deine FTP unter Ich → Rad ein oder fahr den Test noch einmal an einem frischen Tag.',
        };
    }

    private static function step(string $type, string $label, int $minutes, float $low, float $high, int $zone): array
    {
        return [
            'type' => $type, 'label' => $label, 'duration_min' => $minutes,
            'power_low' => round($low, 2), 'power_high' => round($high, 2),
            'pace_target' => null, 'zone' => $zone, 'repetitions' => null, 'watts' => null,
        ];
    }
}
