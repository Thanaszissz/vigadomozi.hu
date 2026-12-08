<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Egy át nem vett foglalás: a vásárló lefoglalta a jegyet, de az előadás kezdetéig nem fizette ki és nem vette át. */
class NoShowIncident extends Model
{
    protected $fillable = [
        'reservation_id',
        'email',
        'name',
        'phone',
        'showtime_id',
        'program_title',
        'showtime_starts_at',
        'seat_count',
        'amount',
        'dismissed_at',
    ];

    protected $casts = [
        'showtime_starts_at' => 'datetime',
        'dismissed_at' => 'datetime',
    ];

    /** A még érvényes (nem visszavont) bejegyzések. */
    public function scopeActive($query)
    {
        return $query->whereNull('dismissed_at');
    }
}
