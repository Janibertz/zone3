<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Ein Eintrag im Gedächtnis des Coaches (Stufe 3, seit 01.12.2026).
 * Regeln (Ablauf, Doppelte, Grenze) stehen in {@see \App\Services\Coach\CoachMemory}.
 */
class MemoryEntry extends Model
{
    protected $table = 'coach_memories';

    protected $fillable = ['user_id', 'kind', 'text', 'source', 'coach_message_id', 'valid_until', 'replaced_by', 'cleaned_up_at'];

    protected $casts = [
        'valid_until' => 'date',
        'cleaned_up_at' => 'datetime',
    ];

    public const KINDS = ['beschwerde', 'voruebergehend', 'vorliebe', 'lebensumstand', 'motivation', 'alt'];

    /** Was der Coach anlegen darf; „alt“ gibt es nur aus der Übernahme der Notizen. */
    public const WRITABLE_KINDS = ['vorliebe', 'beschwerde', 'lebensumstand', 'motivation', 'voruebergehend'];

    public const KIND_LABELS = [
        'beschwerde'     => 'Beschwerde',
        'voruebergehend' => 'Vorübergehend',
        'vorliebe'       => 'Vorliebe',
        'lebensumstand'  => 'Lebensumstand',
        'motivation'     => 'Motivation',
        'alt'            => 'Übernommen',
    ];

    public const SOURCES = ['chat', 'telegram', 'interview', 'review', 'athlet', 'alt'];

    public const SOURCE_LABELS = [
        'chat'      => 'aus dem Chat',
        'telegram'  => 'aus Telegram',
        'interview' => 'aus dem Plan-Interview',
        'review'    => 'Antwort nach einer Einheit',
        'athlet'    => 'von dir eingetragen',
        'alt'       => 'aus den alten Notizen',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Gilt heute: nicht abgelöst und nicht abgelaufen. */
    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('replaced_by')
            ->where(fn ($w) => $w->whereNull('valid_until')->orWhereDate('valid_until', '>=', CarbonImmutable::today()));
    }

    public function label(): string
    {
        return self::KIND_LABELS[$this->kind] ?? $this->kind;
    }
}
