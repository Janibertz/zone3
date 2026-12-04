<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;

/**
 * Eine Zeile je gelöschtem Konto, ohne Namen und Mail (Jan, 04.12.2026).
 * Geschrieben vom `deleted`-Hook in `User`; der Löschweg setzt vorher
 * `User::$deletionContext`, sonst steht dort „other“.
 */
class AccountDeletion extends Model
{
    public const UPDATED_AT = null;

    public const BY_SELF     = 'self';
    public const BY_ADMIN    = 'admin';
    public const BY_WAITLIST = 'waitlist';
    public const BY_OTHER    = 'other';

    public const REASON_MAX = 1000;

    protected $fillable = [
        'user_id', 'registered_on', 'signup_source', 'was_waitlisted',
        'deleted_by', 'admin_id', 'while_impersonating', 'reason',
    ];

    protected function casts(): array
    {
        return [
            'registered_on'       => 'date',
            'was_waitlisted'      => 'boolean',
            'while_impersonating' => 'boolean',
            'created_at'          => 'datetime',
        ];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /**
     * @param array{by?: string, admin_id?: int|null, impersonating?: bool, reason?: string|null} $context
     */
    public static function record(User $user, array $context): self
    {
        $reason = trim((string) ($context['reason'] ?? ''));

        $row = self::create([
            'user_id'             => $user->id,
            'registered_on'       => $user->created_at?->toDateString(),
            'signup_source'       => $user->signup_source,
            'was_waitlisted'      => $user->waitlisted_at !== null,
            'deleted_by'          => $context['by'] ?? self::BY_OTHER,
            'admin_id'            => $context['admin_id'] ?? null,
            'while_impersonating' => (bool) ($context['impersonating'] ?? false),
            'reason'              => $reason === '' ? null : mb_substr($reason, 0, self::REASON_MAX),
        ]);

        Log::info('Konto gelöscht', [
            'user_id'    => $user->id,
            'deleted_by' => $row->deleted_by,
            'admin_id'   => $row->admin_id,
        ]);

        return $row;
    }
}
