<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Eine Crew: feste Gruppe aus Freunden mit gemeinsamem Wochenziel (Paket C). */
class Crew extends Model
{
    protected $fillable = ['founder_id', 'name', 'reported_at', 'reported_by'];

    protected $casts = ['reported_at' => 'datetime'];

    public function founder() { return $this->belongsTo(User::class, 'founder_id'); }
    public function members() { return $this->hasMany(CrewMember::class); }
    public function weeks()   { return $this->hasMany(CrewWeek::class); }
    public function messages() { return $this->hasMany(CrewMessage::class); }

    public function active()
    {
        return $this->members()->where('status', CrewMember::ACTIVE);
    }

    public function isFounder(User|int $user): bool
    {
        return $this->founder_id === ($user instanceof User ? $user->id : $user);
    }
}
