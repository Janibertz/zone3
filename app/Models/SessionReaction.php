<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Eine Reaktion eines Freundes auf eine erledigte Einheit, höchstens eine je Person. */
class SessionReaction extends Model
{
    /** Schlüssel → Zeichen. Die Seite zeigt dieselben fünf (`useFriends.js`). */
    public const KINDS = ['fire' => '🔥', 'respect' => '🙌', 'thumb' => '👍', 'strong' => '💪', 'heart' => '❤️'];

    protected $fillable = ['training_session_id', 'user_id', 'kind'];

    public function user()    { return $this->belongsTo(User::class); }
    public function session() { return $this->belongsTo(TrainingSession::class, 'training_session_id'); }
}
