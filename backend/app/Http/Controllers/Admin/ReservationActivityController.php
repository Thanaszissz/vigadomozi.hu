<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\Ticket;
use App\Services\ActivityLogger;
use App\Support\TicketCategory;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Riport a foglalásokról és a kifizetésekről napi bontásban (éves nézetben havi): hány jegyet foglaltak fizetés nélkül
 * az adott napon, és hány jegyet fizettek ki (ebből mennyit korábbi foglalásból).
 */
class ReservationActivityController extends Controller
{
    private const TZ = 'Europe/Budapest';

    public function index(Request $request): JsonResponse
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
        $group = $data['period'] === 'year' ? 'month' : 'day';

        $rows = [];
        for ($cursor = $from->copy(); $cursor <= $to; $group === 'month' ? $cursor->addMonthNoOverflow() : $cursor->addDay()) {
            $rows[$this->key($cursor, $group)] = [
                'key' => $this->key($cursor, $group),
                'booked_reservations' => 0,
                'booked_tickets' => 0,
                'paid_from_holds' => 0,
                'paid_total' => 0,
            ];
        }

        // Foglalt jegyek: a fizetés nélküli foglalások székei a foglalás rögzítésének napján
        $holds = Reservation::query()
            ->where('is_hold', true)
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->withCount('items')
            ->get(['id', 'created_at']);

        foreach ($holds as $hold) {
            $key = $this->key($hold->created_at->copy()->timezone(self::TZ), $group);
            if (isset($rows[$key])) {
                $rows[$key]['booked_reservations']++;
                $rows[$key]['booked_tickets'] += (int) $hold->items_count;
            }
        }

        // Kifizetett jegyek: a jegy kiállításának napján (a szolgáltatás-nyugták nem jegyek, a sztornózottak nem számítanak)
        $tickets = Ticket::query()
            ->leftJoin('reservations', 'reservations.id', '=', 'tickets.reservation_id')
            ->whereBetween('tickets.sold_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->where(fn($q) => $q->whereNull('tickets.category')->orWhere('tickets.category', '!=', TicketCategory::SERVICE))
            ->get(['tickets.sold_at', 'reservations.is_hold']);

        foreach ($tickets as $ticket) {
            $key = $this->key($ticket->sold_at->copy()->timezone(self::TZ), $group);
            if (isset($rows[$key])) {
                $rows[$key]['paid_total']++;
                if ($ticket->is_hold) {
                    $rows[$key]['paid_from_holds']++;
                }
            }
        }

        $rows = array_values($rows);

        ActivityLogger::log('report.reservation_activity', "Foglalások és kifizetések riport: {$from->toDateString()} – {$to->toDateString()} ({$data['period']})", null, $data);

        return response()->json([
            'period' => $data['period'],
            'group' => $group,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'summary' => [
                'booked_reservations' => array_sum(array_column($rows, 'booked_reservations')),
                'booked_tickets' => array_sum(array_column($rows, 'booked_tickets')),
                'paid_from_holds' => array_sum(array_column($rows, 'paid_from_holds')),
                'paid_total' => array_sum(array_column($rows, 'paid_total')),
            ],
            'rows' => $rows,
        ]);
    }

    private function key(Carbon $date, string $group): string
    {
        return $date->format($group === 'month' ? 'Y-m' : 'Y-m-d');
    }
}
