<?php

namespace App\Services;

use App\Models\NoShowIncident;
use App\Models\Reservation;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A fekete lista: az át nem vett foglalások gyűjtése és a vásárlók összesítése e-mail cím szerint.
 * Aki a határnál többször nem vette át a lefoglalt jegyét, notórius jegy át nem vevőnek számít, ezt a pénztáros látja.
 */
class NoShowService
{
    /** Ennyi alkalom fölött (azaz a 4.-től) notórius jegy át nem vevő. */
    public const NOTORIOUS_AFTER = 3;

    /** Az előadás kezdete után ennyi percig még kifizethető a foglalás (a pénztári jegyeladás határával egyezik). */
    public const GRACE_MINUTES = 30;

    /** A helyszíni (pénztári) foglalások helyettesítő e-mail címe: nem azonosít vásárlót. */
    public const WALK_IN_EMAIL = 'helyszini@vigadojegy.hu';

    /**
     * Az előadásuk kezdete után sem kifizetett foglalások felvétele. Gyakori hívásra tervezve: percenként legfeljebb
     * egyszer fut (kivéve, ha kényszerítik), ezért a listák betöltésekor és időzítve is hívható.
     *
     * @return int az újonnan felvett bejegyzések száma
     */
    public function sync(bool $force = false): int
    {
        if (!$force && !Cache::add('no-show-sync', 1, 60)) {
            return 0;
        }

        $since = Setting::find('no_show_tracking_since')?->value;
        if (!$since) {
            return 0;
        }

        $created = 0;

        Reservation::query()
            ->where('status', 'PENDING')
            // Csak a lejárat nélküli (tudatos, fizetés nélküli) foglalás számít: az elhagyott online fizetés lejárati idős
            ->whereNull('expires_at')
            ->whereNotNull('customer_email')
            ->where('customer_email', '!=', self::WALK_IN_EMAIL)
            ->whereNotIn('id', NoShowIncident::query()->select('reservation_id'))
            ->whereHas('showtime', fn($q) => $q
                ->where('status', 'active')
                ->where('starts_at', '>=', $since)
                ->where('starts_at', '<', now()->subMinutes(self::GRACE_MINUTES)))
            ->with(['items', 'showtime.movie', 'showtime.theaterShow'])
            ->orderBy('id')
            ->chunkById(200, function ($reservations) use (&$created) {
                foreach ($reservations as $reservation) {
                    $email = mb_strtolower(trim((string) $reservation->customer_email));
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $reservation->items->isEmpty()) {
                        continue;
                    }

                    try {
                        NoShowIncident::create([
                            'reservation_id' => $reservation->id,
                            'email' => $email,
                            'name' => $reservation->customer_name,
                            'phone' => $reservation->customer_phone,
                            'showtime_id' => $reservation->showtime_id,
                            'program_title' => $reservation->showtime?->program_title,
                            'showtime_starts_at' => $reservation->showtime?->starts_at,
                            'seat_count' => $reservation->items->count(),
                            'amount' => (int) $reservation->items->sum('price_amount'),
                        ]);
                        $created++;
                    } catch (\Throwable $e) {
                        // Párhuzamos futásnál a másik folyamat már felvette (egyedi reservation_id): nem hiba
                        Log::debug('Fekete lista: a bejegyzés már létezik vagy nem menthető: ' . $e->getMessage());
                    }
                }
            });

        return $created;
    }

    /**
     * A vásárlók e-mail cím szerint összesítve, az érvényes bejegyzések alapján (a legtöbbet át nem vevők elöl).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function customers(): Collection
    {
        return NoShowIncident::active()
            ->orderByDesc('showtime_starts_at')
            ->get()
            ->groupBy('email')
            ->map(function (Collection $incidents, string $email) {
                $latest = $incidents->first();
                $count = $incidents->count();

                return [
                    'email' => $email,
                    'name' => $incidents->pluck('name')->filter()->first(),
                    'phone' => $incidents->pluck('phone')->filter()->first(),
                    'count' => $count,
                    'notorious' => $count > self::NOTORIOUS_AFTER,
                    'last_at' => $latest->showtime_starts_at?->toIso8601String(),
                    'incidents' => $incidents->map(fn(NoShowIncident $i) => [
                        'id' => $i->id,
                        'reservation_id' => $i->reservation_id,
                        'program_title' => $i->program_title,
                        'showtime_starts_at' => $i->showtime_starts_at?->toIso8601String(),
                        'seat_count' => $i->seat_count,
                        'amount' => $i->amount,
                    ])->values(),
                ];
            })
            ->sort(fn(array $a, array $b) => [$b['count'], $b['last_at']] <=> [$a['count'], $a['last_at']])
            ->values();
    }

    /**
     * A megadott e-mail címek át nem vett foglalásainak száma (a pénztári foglalási lista jelöléséhez).
     *
     * @param  array<int, string|null>  $emails
     * @return array<string, int> kisbetűs e-mail => darabszám
     */
    public function countsFor(array $emails): array
    {
        $emails = collect($emails)->filter()->map(fn($e) => mb_strtolower(trim((string) $e)))->unique()->values();
        if ($emails->isEmpty()) {
            return [];
        }

        return NoShowIncident::active()
            ->whereIn('email', $emails)
            ->selectRaw('email, COUNT(*) as total')
            ->groupBy('email')
            ->pluck('total', 'email')
            ->map(fn($n) => (int) $n)
            ->all();
    }
}
