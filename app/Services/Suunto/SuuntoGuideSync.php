<?php

namespace App\Services\Suunto;

use App\Models\SuuntoScheduledGuide;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Garmin\GarminWorkoutSync;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Die Läufe der nächsten sieben Tage als SuuntoPlus Guides auf die Uhr.
 *
 * - Dieselbe Auswahl wie bei Garmin: aktiver Plan und Einheiten ohne Plan,
 *   nur geplante Läufe, keine Rennen, kein Vereinstermin.
 * - Verglichen wird lokal über `payload_hash`; ein unveränderter Plan kostet
 *   keinen Aufruf. Geändert wird per PUT (Suunto kann ersetzen).
 * - Was aus dem Plan fällt, wird gelöscht; vergangene und erledigte bleiben
 *   stehen (die Uhr räumt alte Guides selbst ab).
 */
class SuuntoGuideSync
{
    public const DAYS_AHEAD = 7;

    public function __construct(
        private readonly SuuntoClient $client,
        private readonly SuuntoGuideBuilder $builder,
    ) {}

    /** @return array{written:int, removed:int, unchanged:int}|null null = keine Verbindung */
    public function sync(User $user): ?array
    {
        $connection = $user->suuntoConnection;
        if (! $connection) {
            return null;
        }

        $wanted   = $this->wanted($user);
        $existing = SuuntoScheduledGuide::where('user_id', $user->id)->get()->keyBy('training_session_id');
        $result   = ['written' => 0, 'removed' => 0, 'unchanged' => 0];

        try {
            foreach ($wanted as $sessionId => $w) {
                $row = $existing[$sessionId] ?? null;
                if ($row && $row->payload_hash === $w['hash']) {
                    $result['unchanged']++;
                    continue;
                }

                $zip = $this->builder->zip($w['guide']);
                $id  = $row && $this->client->updateGuide($connection, $row->guide_id, $zip)
                    ? $row->guide_id
                    : $this->create($connection, $w['guide']['externalId'], $zip);

                SuuntoScheduledGuide::updateOrCreate(
                    ['user_id' => $user->id, 'training_session_id' => $sessionId],
                    ['guide_id' => $id, 'planned_date' => $w['date'], 'payload_hash' => $w['hash']],
                );
                $result['written']++;
            }

            foreach ($existing->reject(fn ($row, $sessionId) => $wanted->has($sessionId)) as $row) {
                $session = $row->training_session_id ? TrainingSession::find($row->training_session_id) : null;
                $keep    = $row->planned_date->lt(today()) || $session?->status === 'completed';
                if (! $keep) {
                    $this->client->deleteGuide($connection, $row->guide_id);
                    $result['removed']++;
                }
                $row->delete();
            }

            $connection->update(['guides_synced_at' => now()]);
        } catch (SuuntoException $e) {
            if ($e->revoked()) {
                $connection->update(['last_error' => 'Suunto nimmt die Verbindung nicht mehr an', 'last_error_at' => now()]);
            }
            Log::warning('Suunto-Guides: Abgleich abgebrochen', ['user_id' => $user->id, 'error' => $e->getMessage()] + $result);

            return $result;
        }

        if ($result['written'] || $result['removed']) {
            Log::info('Suunto-Guides abgeglichen', ['user_id' => $user->id] + $result);
        }

        return $result;
    }

    /** 409: Suunto kennt die Kennung schon — dann diesen Guide ersetzen. */
    private function create($connection, string $externalId, string $zip): string
    {
        try {
            return $this->client->createGuide($connection, $zip);
        } catch (SuuntoException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }
            $id = $this->client->guideIds($connection)[$externalId] ?? null;
            if (! $id) {
                throw $e;
            }
            $this->client->updateGuide($connection, $id, $zip);

            return $id;
        }
    }

    /** Beim Trennen: was noch bevorsteht, von der Uhr nehmen. */
    public function removeAll(User $user): void
    {
        $connection = $user->suuntoConnection;
        $upcoming   = SuuntoScheduledGuide::where('user_id', $user->id)
            ->whereDate('planned_date', '>=', today()->toDateString())
            ->pluck('guide_id');

        if ($connection) {
            foreach ($upcoming as $id) {
                try {
                    $this->client->deleteGuide($connection, $id);
                } catch (Throwable $e) {
                    Log::warning('Suunto-Guides: beim Trennen nicht gelöscht', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                    break;
                }
            }
        }

        SuuntoScheduledGuide::where('user_id', $user->id)->delete();
    }

    /**
     * Was auf der Uhr stehen soll, nach Einheit.
     *
     * @return Collection<int, array{date:string, guide:array, hash:string}>
     */
    public function wanted(User $user): Collection
    {
        $plan      = $user->activeTrainingPlan;
        $weekly    = $user->runnerProfile?->weekly_availability ?? [];
        $overrides = $plan?->availability_overrides ?? [];

        return TrainingSession::where('user_id', $user->id)
            ->where(function ($q) use ($plan) {
                $q->whereNull('training_plan_id');
                if ($plan) {
                    $q->orWhere('training_plan_id', $plan->id);
                }
            })
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', today()->toDateString())
            ->whereDate('planned_date', '<=', today()->addDays(self::DAYS_AHEAD - 1)->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')
            ->get()
            ->reject(fn (TrainingSession $s) => GarminWorkoutSync::isFixedAppointment($s, $weekly, $overrides))
            ->filter(fn (TrainingSession $s) => SuuntoGuideBuilder::supports($s))
            ->mapWithKeys(function (TrainingSession $s) {
                $guide = $this->builder->forSession($s);

                return [$s->id => [
                    'date'  => $guide['localDate'],
                    'guide' => $guide,
                    'hash'  => hash('sha256', json_encode($guide)),
                ]];
            });
    }

    public static function errorText(SuuntoException $e): string
    {
        return $e->revoked() ? 'Suunto nimmt die Verbindung nicht mehr an' : Str::limit($e->getMessage(), 250);
    }
}
