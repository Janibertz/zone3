<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ein Einstellungsvorschlag des Coaches aus einem Muster (Stufe 4, seit
 * 01.12.2026), z. B. „Mittwoch aus dem Wochenraster nehmen?“. Regeln in
 * {@see \App\Services\Coach\SettingProposals}.
 */
class SettingProposal extends Model
{
    protected $table = 'coach_setting_proposals';

    protected $fillable = ['user_id', 'kind', 'payload', 'question', 'reason', 'status', 'applies_from', 'responded_at', 'applied_at'];

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected $casts = [
        'payload'      => 'array',
        'applies_from' => 'date',
        'responded_at' => 'datetime',
        'applied_at'   => 'datetime',
    ];

    public const STATUS_PENDING  = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED  = 'expired';

    /** Einen Wochentag aus dem Wochenraster nehmen. */
    public const KIND_DROP_WEEKDAY = 'drop_weekday';

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
