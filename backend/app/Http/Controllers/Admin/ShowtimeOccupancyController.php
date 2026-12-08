<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReservationItem;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Services\ActivityLogger;
use App\Services\PricingService;
use App\Services\SeatMapService;
use App\Support\TicketCategory;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Riport a már lement előadásokról: terem, eladott jegyek, foglalt de át nem vett jegyek, szabadon maradt helyek. */
class ShowtimeOccupancyController extends Controller
{
    private const TZ = 'Europe/Budapest';

    public function index(Request $request, SeatMapService $seatMaps, PricingService $pricing): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'in:day,week,month,year'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $anchor = Carbon::createFromFormat('Y-m-d', $data['date'], self::TZ);
        [$from, $to] = match ($data['period']) {
            'week' => [$anchor->copy()->startOfWeek(Carbon::MONDAY), $anchor->copy()->endOfWeek(Carbon::SUNDAY)],
            'month' => [$anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()],
            'year' => [$anchor->copy()->startOfYear(), $anchor->copy()->endOfYear()],
            default => [$anchor->copy()->startOfDay(), $anchor->copy()->endOfDay()],
        };

        // Csak a már megkezdődött előadások; a külső jegyértékesítős és a csak a Vigadóban árult előadásokhoz nincs saját értékesítési adat
        $showtimes = Showtime::query()
            ->with(['movie', 'auditorium'])
            ->where('status', 'active')
            ->where('is_external', false)
            ->whereDoesntHave('theaterShow', fn($q) => $q->where('venue_sales_only', true))
            ->where('starts_at', '>=', $from->copy()->utc())
            ->where('starts_at', '<=', $to->copy()->utc()->min(now()))
            ->orderBy('starts_at')
            ->get();

        $ids = $showtimes->pluck('id');

        // Eladott jegyek (a sztornózottak nélkül; a szolgáltatás-nyugták nem jegyek)
        $sold = Ticket::query()
            ->whereIn('showtime_id', $ids)
            ->where(fn($q) => $q->whereNull('category')->orWhere('category', '!=', TicketCategory::SERVICE))
            ->selectRaw('showtime_id, COUNT(*) as total')
            ->groupBy('showtime_id')
            ->pluck('total', 'showtime_id');

        // Foglalt, de át nem vett jegyek: a lejárat nélküli, még ki nem fizetett foglalások székei
        $missed = ReservationItem::query()
            ->join('reservations', 'reservations.id', '=', 'reservation_items.reservation_id')
            ->whereIn('reservations.showtime_id', $ids)
            ->where('reservations.status', 'PENDING')
            ->whereNull('reservations.expires_at')
            ->selectRaw('reservations.showtime_id as showtime_id, COUNT(*) as total')
            ->groupBy('reservations.showtime_id')
            ->pluck('total', 'showtime_id');

        $capacities = [];
        $rows = $showtimes->map(function (Showtime $showtime) use (&$capacities, $seatMaps, $pricing, $sold, $missed) {
            // A terem férőhelye (a letiltott székek nélkül) terememként egyszer számolódik
            $capacity = $capacities[$showtime->auditorium_id] ??= $this->capacity($showtime, $seatMaps, $pricing);
            $soldCount = (int) ($sold[$showtime->id] ?? 0);
            $missedCount = (int) ($missed[$showtime->id] ?? 0);
            $free = max(0, $capacity - $soldCount - $missedCount);

            return [
                'id' => $showtime->id,
                'starts_at' => $showtime->starts_at->toIso8601String(),
                'title' => $showtime->program_title,
                'is_theater' => $showtime->theater_show_id !== null,
                'auditorium' => $showtime->auditorium?->name,
                'capacity' => $capacity,
                'sold' => $soldCount,
                'missed' => $missedCount,
                'free' => $free,
                'occupancy' => $capacity > 0 ? round($soldCount / $capacity * 100, 1) : 0.0,
            ];
        })->values();

        ActivityLogger::log('report.showtime_occupancy', "Lement előadások riport: {$from->toDateString()} – {$to->toDateString()} ({$data['period']})", null, $data);

        return response()->json([
            'period' => $data['period'],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'summary' => [
                'showtimes' => $rows->count(),
                'capacity' => $rows->sum('capacity'),
                'sold' => $rows->sum('sold'),
                'missed' => $rows->sum('missed'),
                'free' => $rows->sum('free'),
            ],
            'rows' => $rows,
        ]);
    }

    private function capacity(Showtime $showtime, SeatMapService $seatMaps, PricingService $pricing): int
    {
        if (!$showtime->auditorium) {
            return 0;
        }

        return collect($seatMaps->getFullSeatMap($showtime, $pricing)['seats'])
            ->flatten(1)
            ->filter(fn($seat) => !empty($seat['bookable']) && ($seat['type'] ?? '') !== 'aisle')
            ->count();
    }
}
