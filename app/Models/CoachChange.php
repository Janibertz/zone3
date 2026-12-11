<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Ein Paket Planänderungen des Coaches mit Vorher-Stand
 * ({@see \App\Services\Coach\PlanChange}). `undo()` stellt den alten Plan
 * wieder her, solange keine der Einheiten erledigt ist.
 */
class CoachChange extends Model
{
    protected $fillable = ['user_id', 'steps', 'lines', 'before', 'created_ids', 'plan_id', 'plan_overrides_before', 'undone_at'];

    protected $casts = [
        'steps'                 => 'array',
        'lines'                 => 'array',
        'before'                => 'array',
        'created_ids'           => 'array',
        'plan_overrides_before' => 'array',
        'undone_at'             => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Warum sich das Paket nicht mehr zurücknehmen lässt — null, wenn es geht.
     */
    public function undoBlocker(): ?string
    {
        if ($this->undone_at) {
            return 'Schon rückgängig gemacht.';
        }

        $ids = array_merge(array_map(fn ($row) => (int) $row['id'], $this->before ?? []), $this->created_ids ?? []);
        $completed = TrainingSession::whereIn('id', $ids)->where('status', 'completed')->exists();
        if ($completed) {
            return 'Eine der Einheiten ist inzwischen erledigt — das lässt sich nicht mehr zurücknehmen.';
        }

        // Ein Plan-Neubau löscht den alten Plan und schreibt die offenen
        // Tage neu. Der Vorher-Stand zeigt dann auf einen Plan, den es nicht
        // mehr gibt: roh zurückgeschrieben scheiterte das am Fremdschlüssel
        // (11.12.2026, Lea: „Plan aktualisieren“ zwischen Änderung und
        // Rückgängig), und ginge es, stünde die alte Einheit neben der neuen.
        $planIds = collect($this->before ?? [])->pluck('training_plan_id')
            ->push($this->plan_id)->filter()->unique();
        if ($planIds->isNotEmpty() && TrainingPlan::whereIn('id', $planIds)->count() < $planIds->count()) {
            return 'Dein Plan wurde inzwischen neu berechnet — das lässt sich nicht mehr zurücknehmen.';
        }

        foreach ($this->before ?? [] as $row) {
            // Eine nachgeholte Einheit kam von einem verstrichenen Tag — sie
            // darf dorthin zurück und ist dann wieder „verpasst“.
            if (($row['status'] ?? null) === TrainingSession::STATUS_MISSED) {
                continue;
            }
            if (substr((string) ($row['planned_date'] ?? ''), 0, 10) < today()->toDateString()) {
                return 'Der Tag ist vorbei — das lässt sich nicht mehr zurücknehmen.';
            }
        }

        return null;
    }

    /** Den Vorher-Stand wiederherstellen. Gibt false zurück, wenn es nicht geht. */
    public function undo(): bool
    {
        if ($this->undoBlocker()) {
            return false;
        }

        DB::transaction(function () {
            TrainingSession::where('user_id', $this->user_id)->whereIn('id', $this->created_ids ?? [])->get()->each->delete();

            foreach ($this->before ?? [] as $row) {
                $session = TrainingSession::find($row['id']) ?? new TrainingSession();
                $attributes = array_diff_key($row, array_flip(['created_at', 'updated_at']));
                // Eine Zeile von vor dem 04.12.2026 trägt die Tageszeit noch
                // im Titel („Morgens: …“). Roh zurückgeschrieben stünde sie
                // dort wieder, am Setter vorbei.
                [$part, $title] = TrainingSession::splitDayPart($attributes['title'] ?? null);
                if ($part) {
                    $attributes['title']    = $title;
                    $attributes['day_part'] = $part;
                }
                // Die Zeile kommt roh aus der Datenbank: JSON als Text, so
                // wie es gespeichert war.
                $session->setRawAttributes(array_merge($session->getAttributes(), $attributes));
                $session->exists = TrainingSession::whereKey($row['id'])->exists();
                $session->save();
            }

            if ($this->plan_id && ($plan = TrainingPlan::find($this->plan_id))) {
                $plan->availability_overrides = $this->plan_overrides_before;
                $plan->save();
            }

            $this->undone_at = now();
            $this->save();
        });

        app(\App\Services\Coach\SessionWriter::class)->invalidateCoachCaches($this->user);

        return true;
    }
}
