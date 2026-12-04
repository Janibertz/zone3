<?php

namespace App\Models;

use App\Services\Health\HealthSources;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class GarminDailyMetric extends Model
{
    protected $fillable = [
        'user_id',
        'date',
        'source',
        'hrv',
        'resting_hr',
        'sleep_hours',
        'sleep_score',
        'body_battery_low',
        'body_battery_high',
        'body_battery_now',
        'body_battery_at',
        'recovery_score',
        'recharge_status',
        'stress_avg',
        'steps',
        'vo2max',
        'vo2max_cycling',
        'fitness_age',
        'spo2',
        'respiration_rate',
    ];

    protected $casts = [
        'date'           => 'date',
        'body_battery_at' => 'datetime',
        'hrv'            => 'float',
        'sleep_hours'    => 'float',
        'vo2max'         => 'float',
        'vo2max_cycling' => 'float',
        'spo2'           => 'float',
        'respiration_rate' => 'float',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Die Tageszeile einer Quelle — vorhanden oder neu, noch nicht
     * gespeichert. Jede Quelle hat ihre eigene Zeile je Tag (seit
     * 04.12.2026): vorher teilten sich alle Uhren eine, `source` zeigte nur
     * den letzten Schreiber, und beim Trennen blieben fremde Werte stehen.
     *
     * whereDate, nicht where: SQLite speichert das Datum mit Uhrzeit.
     */
    public static function rowFor(int $userId, string $date, string $source): self
    {
        return self::where('user_id', $userId)->where('source', $source)->whereDate('date', $date)->first()
            ?? new self(['user_id' => $userId, 'date' => $date, 'source' => $source]);
    }

    /**
     * Je Tag nur die Zeile der ranghöchsten Quelle (`HealthSources::ORDER`).
     * Wer Erholungswerte liest, liest über diesen Scope — sonst zählt ein
     * Tag doppelt, an dem zwei Uhren geschrieben haben (Uhrenwechsel).
     */
    public function scopeLeading(Builder $query): Builder
    {
        $table = $this->getTable();

        return $query->whereNotExists(fn ($better) => $better
            ->selectRaw('1')
            ->from("{$table} as better")
            ->whereColumn('better.user_id', "{$table}.user_id")
            ->whereColumn('better.date', "{$table}.date")
            ->whereRaw(HealthSources::rankSql('better.source') . ' < ' . HealthSources::rankSql("{$table}.source")));
    }
}
