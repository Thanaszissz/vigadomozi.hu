<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\SeatUnavailableException;
use App\Exceptions\SimplePayException;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\SeatLock;
use App\Models\Ticket;
use App\Services\ActivityLogger;
use App\Services\AnalyticsSettings;
use App\Services\SeatClaimService;
use App\Services\TicketAccess;
use App\Services\SimplePayService;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReservationController extends Controller
{
    /**
     * A foglalás nyilvános adatai a fizetési és visszaigazoló oldalakhoz. Az azonosító sorszámszerű (kitalálható),
     * ezért a vásárló személyes adatai csak elmaszkolva szerepelnek, így a végigpróbálgatás nem gyűjt be adatot.
     */
    public function show(Reservation $reservation, Request $request)
    {
        $reservation->load('items', 'showtime.movie', 'showtime.auditorium');
        $data = $reservation->toArray();

        $data['customer_name'] = self::maskName($reservation->customer_name);
        $data['customer_email'] = self::maskEmail($reservation->customer_email);
        $data['customer_phone'] = self::maskPhone($reservation->customer_phone);
        unset($data['payment_ref'], $data['handled_by_admin_id']);

        // A kezelő hivatkozás kulcsával a függő foglalás kifizethető és lemondható
        $data['can_manage'] = $reservation->status === 'PENDING' && TicketAccess::checkManage($reservation->id, $request->query('k'));

        // A SimplePay azonosítók (a fizetés utáni átirányításban kapott kulccsal) a vásárlónak megjeleníthetők
        if (TicketAccess::check($reservation->id, $request->query('k'))) {
            $payment = Payment::where('reservation_id', $reservation->id)
                ->where('provider', SimplePayService::PROVIDER)
                ->whereNotNull('transaction_id')
                ->latest('id')
                ->first();

            $data['payment'] = $payment ? [
                'order_ref' => $payment->order_ref,
                'transaction_id' => $payment->transaction_id,
                'status' => $payment->status,
                'amount' => (int) $payment->amount,
                'currency' => $payment->currency,
                'date' => ($payment->completed_at ?? $payment->updated_at)?->toIso8601String(),
            ] : null;
        }

        return response()->json($data, 200);
    }

    private static function maskName(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return $name;
        }

        return collect(preg_split('/\s+/u', trim($name)))
            ->map(fn($part) => mb_substr($part, 0, 1) . '***')
            ->implode(' ');
    }

    private static function maskEmail(?string $email): ?string
    {
        if (!$email || !str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 2) . '***@' . mb_substr($domain, 0, 1) . '***' . (str_contains($domain, '.') ? substr($domain, strrpos($domain, '.')) : '');
    }

    private static function maskPhone(?string $phone): ?string
    {
        if (!$phone) {
            return $phone;
        }

        return str_repeat('*', max(0, mb_strlen($phone) - 3)) . mb_substr($phone, -3);
    }

    /** A kifizetett foglalás jegyei letöltéshez; csak a fizetés utáni átirányításban kapott kulccsal kérhető. */
    public function tickets(Reservation $reservation, Request $request)
    {
        if (!TicketAccess::check($reservation->id, $request->query('k'))) {
            return response()->json(['message' => 'A jegyek letöltési hivatkozása érvénytelen.'], 403);
        }

        $tickets = Ticket::where('reservation_id', $reservation->id)->orderBy('id')->get();
        if ($reservation->status !== 'PAID' || $tickets->isEmpty()) {
            return response()->json(['message' => 'A jegyek még nem állnak készen. Próbáld újra néhány másodperc múlva.'], 409);
        }

        return response()->json($tickets->map(fn(Ticket $t) => [
            'ticket_number' => $t->ticket_number,
            'movie_title' => $t->movie_title,
            'starts_at' => $t->starts_at,
            'auditorium_name' => $t->auditorium_name,
            'row_label' => $t->row_label,
            'seat_number' => $t->seat_number,
            'section' => $t->section,
            'price_amount' => $t->price_amount,
            'sold_at' => $t->sold_at,
        ])->values());
    }

    /**
     * A purchase mérési esemény egyszeri jóváhagyása: a rendelésenként csak az első hívás kap "first: true" választ, így az
     * oldal frissítésekor vagy a visszaigazoló link újbóli megnyitásakor az esemény nem megy ki újra.
     */
    public function analyticsPurchase(Reservation $reservation, Request $request, AnalyticsSettings $analytics)
    {
        if (!$analytics->isActive() || !TicketAccess::check($reservation->id, $request->query('k'))) {
            return response()->json(['first' => false]);
        }

        $payment = Payment::where('reservation_id', $reservation->id)
            ->where('provider', SimplePayService::PROVIDER)
            ->where('status', 'SUCCESS')
            ->latest('id')
            ->first();

        if (!$payment || $reservation->status !== 'PAID') {
            return response()->json(['first' => false]);
        }

        $first = Payment::where('id', $payment->id)->whereNull('analytics_sent_at')->update(['analytics_sent_at' => now()]) === 1;
        if (!$first) {
            return response()->json(['first' => false]);
        }

        $value = (int) $reservation->total_amount;
        $config = $analytics->config();

        return response()->json([
            'first' => true,
            'transaction_id' => $analytics->transactionId($payment),
            'value' => $value,
            'tax' => $analytics->tax($value),
            'fee' => 0,
            'payment_type' => 'bankkártya',
            'postal_code' => $config['send_postal_code'] ? (string) ($reservation->customer_zip ?? '') : '',
        ]);
    }

    /**
     * A vásárló lemondja a (még ki nem fizetett) foglalását a visszaigazoló e-mailben kapott hivatkozás kulcsával:
     * a foglalás lemondott lesz, a székek felszabadulnak. Kifizetett foglalás, illetve folyamatban lévő online fizetés
     * esetén nem mondható le.
     */
    public function cancel(Reservation $reservation, Request $request)
    {
        if (!TicketAccess::checkManage($reservation->id, $request->query('k'))) {
            return response()->json(['message' => 'A foglalás kezelésére szolgáló hivatkozás érvénytelen.'], 403);
        }

        $result = DB::transaction(function () use ($reservation) {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->first();

            if (!$locked || $locked->status !== 'PENDING') {
                return ['message' => 'A foglalás már nem mondható le, mert ki van fizetve vagy korábban le lett mondva.', 'status' => 409];
            }

            $timeout = (int) (app(SimplePayService::class)->config()['timeout_minutes'] ?? 30) + 5;
            $paymentInProgress = Payment::where('reservation_id', $locked->id)
                ->where('provider', SimplePayService::PROVIDER)
                ->where('status', 'INIT')
                ->where('created_at', '>', now()->subMinutes($timeout))
                ->exists();
            if ($paymentInProgress) {
                return ['message' => 'A foglalás online fizetése folyamatban van, ezért most nem mondható le. Kérjük, próbálja meg később.', 'status' => 409];
            }

            $seats = $locked->items()->pluck('seat_key')->all();

            $locked->update(['status' => 'CANCELLED', 'expires_at' => null]);
            SeatLock::where('reservation_id', $locked->id)->delete();

            ActivityLogger::log(
                'reservation.cancelled',
                sprintf('Foglalás lemondva a vásárló által: #%d, %s, %d szék (%s)', $locked->id, $locked->customer_name ?? 'N/A', count($seats), implode(', ', $seats)),
                $locked,
                ['seats' => $seats, 'amount' => $locked->total_amount, 'showtime_id' => $locked->showtime_id, 'by' => 'customer'],
                user: null,
                subjectLabel: "Foglalás #{$locked->id}"
            );

            return ['ok' => true];
        });

        if (isset($result['message'])) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return response()->json(['status' => 'cancelled', 'reservation_id' => $reservation->id]);
    }

    public function pay(Reservation $reservation, Request $request)
    {
        // Check if reservation is still PENDING and not expired
        if ($reservation->status !== 'PENDING') {
            return response()->json(
                ['message' => 'Reservation is not in PENDING status.'],
                400
            );
        }

        if ($reservation->expires_at && $reservation->expires_at < now()) {
            return response()->json(
                ['message' => 'Reservation has expired.'],
                400
            );
        }

        $reservation->load('items');

        // Ingyenes előadás foglalását nem lehet online kifizetni
        if ($reservation->showtime?->isFree()) {
            return response()->json(['message' => 'Erre az ingyenes előadásra nem vásárolható jegy.'], 422);
        }

        // Ne indíthassunk fizetést olyan foglaláshoz, amelynek székei közben felszabadultak és másé lehettek
        try {
            app(SeatClaimService::class)->assertStillHeld($reservation);
        } catch (SeatUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        // Ha az OTP SimplePay be van állítva, a bankkártyás fizetés azon keresztül megy
        $simplePay = app(SimplePayService::class);
        if ($simplePay->isEnabled()) {
            try {
                $paymentUrl = $simplePay->start($reservation);
            } catch (SimplePayException $e) {
                Log::error('SimplePay fizetés indítása sikertelen: ' . $e->getMessage());

                return response()->json(['message' => 'A fizetés indítása most nem sikerült. Kérjük, próbálja meg később.'], $e->status >= 500 ? 502 : $e->status);
            }

            return response()->json([
                'checkout_url' => $paymentUrl,
                'provider' => 'simplepay',
                'reservation_id' => $reservation->id,
            ], 200);
        }

        $checkoutUrl = app(StripeService::class)->createCheckoutSession($reservation);

        return response()->json([
            'checkout_url' => $checkoutUrl,
            'reservation_id' => $reservation->id,
        ], 200);
    }
}

