<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An wen eine Einheit ging: ein Freund oder eine Crew. */
class SessionShareTarget extends Model
{
    protected $fillable = ['session_share_id', 'user_id', 'crew_id', 'note'];

    public function share() { return $this->belongsTo(SessionShare::class, 'session_share_id'); }
    public function user()  { return $this->belongsTo(User::class); }
    public function crew()  { return $this->belongsTo(Crew::class); }
}
