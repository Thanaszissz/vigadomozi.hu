<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\SeatUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ExtraService;
use App\Models\Reservation;
use App\Models\SeatLock;
use App\Models\Showtime;
use App\Models\Ticket;
use App\Services\ActivityLogger;
use App\Services\ReservationMailer;
use App\Services\SeatClaimService;
use App\Services\SimplePayService;
use App\Services\TicketService;
use App\Support\PaymentSplit;
use App\Support\TicketCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosController extends Controller
{
    private const WALK_IN_EMAIL = 'helyszini@vigadojegy.hu';

    // Az előadás kezdete után ennyi percig még adható el jegy
    private const SALES_GRACE_MINUTES = 30;

    public function __construct(private TicketService $tickets, private SeatClaimService $claims)
    {
    }

    /**
     * Új helyszíni eladás: a kiválasztott székek lefoglalása és azonnali kifizetése.
     */
    public function sell(Request $request): JsonResponse
    {
        $data = $request->validate([
            'showtime_id' => ['required', 'integer', 'exists:showtimes,id'],
            'seatKeys' => ['required', 'array', 'min:1', 'max:20'],
            'seatKeys.*' => ['string', 'max:120', 'distinct'],
            'payment_method' => ['required_without:payments', 'nullable', 'string', 'in:cash,card,szep_card'],
            'payments' => ['sometimes', 'array', 'min:1', 'max:5'],
            'payments.*.method' => ['required', 'string', Rule::in(PaymentSplit::METHODS)],
            'payments.*.amount' => ['required', 'integer', 'min:1', 'max:10000000'],
            'customer_name' => ['nullable', 'string', 'max:255', 'regex:/^[^<>\x00-\x1F\x7F]+$/u'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'seat_categories' => ['nullable', 'array'],
            'seat_categories.*' => ['string', Rule::in(TicketCategory::SEAT)],
        ]);
        $this->assertCategoriesMatchSeats($data);

        $showtime = Showtime::with(['movie', 'auditorium'])->findOrFail($data['showtime_id']);

        if ($error = $this->salesClosedReason($showtime)) {
            return response()->json(['message' => $error], 422);
        }

        try {
            // A foglalás, a székek zárolása és a fizetés egyetlen tranzakció: ütközésnél semmi nem marad félig kész
            $reservation = DB::transaction(function () use ($showtime, $data, $request) {
                $reservation = Reservation::create([
                    'showtime_id' => $showtime->id,
                    'customer_email' => self::WALK_IN_EMAIL,
                    'customer_name' => $data['customer_name'] ?? null ?: 'Helyszíni vásárló',
                    'customer_phone' => $data['customer_phone'] ?? null,
                    'status' => 'PENDING',
                    'currency' => 'HUF',
                    'total_amount' => 0,
                    'expires_at' => null,
                ]);

                $this->claims->claimSeats($showtime, $reservation, $data['seatKeys'], null, $data['seat_categories'] ?? []);

                return $this->markPaid($reservation, $data['payment_method'] ?? null, $request, $data['payments'] ?? null);
            });
        } catch (SeatUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json($this->payload($reservation), 201);
    }

    /**
     * Egy tranzakcióban több különböző előadásra szóló jegyeladás, egyéb szolgáltatások értékesítése, és a kosárba tett,
     * még ki nem fizetett foglalások kifizetése: előadásonként külön foglalás készül, a szolgáltatásokból darabonként nyugta,
     * a fizetés (akár részfizetés) az egész kosárra egyben történik, és a sorszámozás folyamatos.
     * Bármelyik tétel hibájakor semmi nem kerül rögzítésre.
     */
    public function sellMulti(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required_without_all:services,reservations', 'array', 'max:10'],
            'items.*.showtime_id' => ['required', 'integer', 'distinct', 'exists:showtimes,id'],
            'items.*.seatKeys' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.seatKeys.*' => ['string', 'max:120', 'distinct'],
            'items.*.seat_categories' => ['nullable', 'array'],
            'items.*.seat_categories.*' => ['string', Rule::in(TicketCategory::SEAT)],
            // A kosárba tett foglalások: a seat_keys a most kifizetett székek (részfizetésnél a többi a foglalásban marad)
            'reservations' => ['required_without_all:items,services', 'array', 'max:10'],
            'reservations.*.reservation_id' => ['required', 'integer', 'distinct', 'exists:reservations,id'],
            'reservations.*.seat_keys' => ['required', 'array', 'min:1', 'max:20'],
            'reservations.*.seat_keys.*' => ['string', 'max:120', 'distinct'],
            'services' => ['required_without_all:items,reservations', 'array', 'max:20'],
            'services.*.service_id' => ['required', 'integer', 'distinct', 'exists:extra_services,id'],
            'services.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'payment_method' => ['required_without:payments', 'nullable', 'string', 'in:cash,card,szep_card'],
            'payments' => ['sometimes', 'array', 'min:1', 'max:5'],
            'payments.*.method' => ['required', 'string', Rule::in(PaymentSplit::METHODS)],
            'payments.*.amount' => ['required', 'integer', 'min:1', 'max:10000000'],
            'customer_name' => ['nullable', 'string', 'max:255', 'regex:/^[^<>\x00-\x1F\x7F]+$/u'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
        ]);

        $items = $data['items'] ?? [];
        $reservationRows = $data['reservations'] ?? [];

        $serviceLines = [];
        if (!empty($data['services'])) {
            $services = ExtraService::whereIn('id', array_column($data['services'], 'service_id'))->get()->keyBy('id');
            foreach ($data['services'] as $row) {
                $service = $services[$row['service_id']];
                if ($service->kind !== ExtraService::KIND_SERVICE) {
                    return response()->json(['message' => "A(z) {$service->name} székhez kötött, a székválasztásnál adható el."], 422);
                }
                for ($i = 0; $i < $row['quantity']; $i++) {
                    $serviceLines[] = ['name' => $service->name, 'price' => $service->price];
                }
            }
        }

        $seatCount = array_sum(array_map(fn($item) => count($item['seatKeys']), $items))
            + array_sum(array_map(fn($row) => count($row['seat_keys']), $reservationRows));
        if ($seatCount + count($serviceLines) > 50) {
            return response()->json(['message' => 'Egyszerre legfeljebb 50 tétel adható el.'], 422);
        }

        $showtimes = Showtime::with(['movie', 'auditorium'])->findMany(array_column($items, 'showtime_id'))->keyBy('id');
        foreach ($items as $item) {
            $this->assertCategoriesMatchSeats($item);

            $showtime = $showtimes[$item['showtime_id']];
            if ($error = $this->salesClosedReason($showtime)) {
                return response()->json(['message' => "{$showtime->program_title}: {$error}"], 422);
            }
        }

        try {
            $result = DB::transaction(function () use ($showtimes, $items, $reservationRows, $serviceLines, $data, $request) {
                // A kosárba tett foglalások elsőként: zárolás és ellenőrzés, a részfizetésnél a kifizetett székek külön foglalásba kerülnek
                $paidReservations = [];
                foreach ($reservationRows as $row) {
                    $reservation = Reservation::whereKey($row['reservation_id'])->lockForUpdate()->first();
                    if (!$reservation) {
                        throw ValidationException::withMessages(['reservations' => 'A foglalás már nem létezik.']);
                    }
                    $reservation->load('items', 'showtime.movie', 'showtime.auditorium');
                    if ($error = $this->cartReservationError($reservation, $row['seat_keys'])) {
                        throw ValidationException::withMessages(['reservations' => $error]);
                    }

                    $paidReservations[] = count($row['seat_keys']) < $reservation->items->count()
                        ? $this->splitOffPaidSeats($reservation, $row['seat_keys'], $request)
                        : $reservation;
                }

                $created = [];
                foreach ($items as $item) {
                    $showtime = $showtimes[$item['showtime_id']];
                    $reservation = Reservation::create([
                        'showtime_id' => $showtime->id,
                        'customer_email' => self::WALK_IN_EMAIL,
                        'customer_name' => $data['customer_name'] ?? null ?: 'Helyszíni vásárló',
                        'customer_phone' => $data['customer_phone'] ?? null,
                        'status' => 'PENDING',
                        'currency' => 'HUF',
                        'total_amount' => 0,
                        'expires_at' => null,
                    ]);

                    try {
                        $this->claims->claimSeats($showtime, $reservation, $item['seatKeys'], null, $item['seat_categories'] ?? []);
                    } catch (SeatUnavailableException $e) {
                        throw new SeatUnavailableException("{$showtime->program_title}: {$e->getMessage()}", $e->status);
                    }
                    $created[] = $reservation;
                }

                $toPay = array_merge($created, $paidReservations);
                $payables = array_map(
                    fn(Reservation $r) => (int) $r->items()->get()->reject(fn($i) => $i->category === TicketCategory::EXPERIENCE_CARD)->sum('price_amount'),
                    $toPay
                );
                $payable = array_sum($payables) + (int) array_sum(array_column($serviceLines, 'price'));

                $splitter = null;
                $payments = isset($data['payments']) ? PaymentSplit::normalize($data['payments']) : null;
                if ($payments && $payable > 0) {
                    $entered = array_sum(array_column($payments, 'amount'));
                    if ($entered !== $payable) {
                        throw ValidationException::withMessages([
                            'payments' => sprintf(
                                'A részfizetés összege (%s Ft) nem egyezik a fizetendő összeggel (%s Ft).',
                                number_format($entered, 0, ',', ' '),
                                number_format($payable, 0, ',', ' ')
                            ),
                        ]);
                    }
                    $splitter = new PaymentSplit($payments);
                }

                foreach ($toPay as $i => $reservation) {
                    $parts = $splitter ? $splitter->allocate($payables[$i]) : null;
                    $method = $parts ? null : ($data['payment_method'] ?? null);
                    $this->markPaid($reservation, $method, $request, $parts ?: null);
                }

                $serviceTickets = collect();
                if ($serviceLines) {
                    $rest = $splitter ? $splitter->remaining() : [];
                    $method = count($rest) > 1 ? PaymentSplit::MIXED : ($rest[0]['method'] ?? $data['payment_method'] ?? $payments[0]['method'] ?? 'cash');
                    $serviceTickets = $this->tickets->issueForServices($serviceLines, $method, $request->user(), $rest ?: null);
                }

                return ['reservations' => $toPay, 'serviceTickets' => $serviceTickets];
            });
        } catch (SeatUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $payloads = array_map(fn(Reservation $r) => $this->payload($r), $result['reservations']);

        return response()->json([
            'reservation' => $payloads[0]['reservation'] ?? null,
            'reservations' => array_column($payloads, 'reservation'),
            'tickets' => collect($payloads)->pluck('tickets')->flatten(1)->concat($result['serviceTickets'])->values(),
        ], 201);
    }

    /**
     * Helyszíni foglalás fizetés nélkül: a székek lejárati idő nélkül zároltak, a foglalás a foglalások között jelenik meg,
     * és később a pénztárban kifizethető. Név és telefonszám kötelező, az e-mail nem.
     */
    public function hold(Request $request): JsonResponse
    {
        $data = $request->validate([
            'showtime_id' => ['required', 'integer', 'exists:showtimes,id'],
            'seatKeys' => ['required', 'array', 'min:1', 'max:20'],
            'seatKeys.*' => ['string', 'max:120', 'distinct'],
            'customer_name' => ['required', 'string', 'max:255', 'regex:/^[^<>\x00-\x1F\x7F]+$/u'],
            'customer_phone' => ['required', 'string', 'max:20'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_zip' => ['nullable', 'string', 'max:10', 'regex:/^[0-9A-Za-z\- ]+$/'],
            'seat_categories' => ['nullable', 'array'],
            'seat_categories.*' => ['string', Rule::in(TicketCategory::SEAT)],
        ], ['customer_zip.regex' => 'Az irányítószám csak betűket, számjegyeket és kötőjelet tartalmazhat.']);
        $this->assertCategoriesMatchSeats($data);

        $showtime = Showtime::with(['movie', 'auditorium'])->findOrFail($data['showtime_id']);

        if ($error = $this->salesClosedReason($showtime)) {
            return response()->json(['message' => $error], 422);
        }

        $email = trim((string) ($data['customer_email'] ?? ''));

        try {
            $reservation = DB::transaction(function () use ($showtime, $data, $email) {
                $reservation = Reservation::create([
                    'showtime_id' => $showtime->id,
                    'customer_email' => $email !== '' ? $email : self::WALK_IN_EMAIL,
                    'customer_name' => $data['customer_name'],
                    'customer_phone' => $data['customer_phone'],
                    'customer_zip' => filled($data['customer_zip'] ?? null) ? trim($data['customer_zip']) : null,
                    'status' => 'PENDING',
                    'currency' => 'HUF',
                    'total_amount' => 0,
                    'expires_at' => null,
                    'is_hold' => true,
                ]);

                $this->claims->claimSeats($showtime, $reservation, $data['seatKeys'], null, $data['seat_categories'] ?? []);

                return $reservation;
            });
        } catch (SeatUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        ActivityLogger::log(
            'reservation.created',
            sprintf('Helyszíni foglalás: #%d, %s, %d szék (%s)', $reservation->id, $data['customer_name'], count($data['seatKeys']), implode(', ', $data['seatKeys'])),
            $reservation,
            ['seats' => $data['seatKeys'], 'amount' => $reservation->total_amount, 'showtime_id' => $showtime->id],
            subjectLabel: "Foglalás #{$reservation->id}"
        );

        // Visszaigazoló e-mail csak akkor megy, ha a vásárló megadott címet
        if ($email !== '') {
            app(ReservationMailer::class)->reservationReceived($reservation);
        }

        Customer::remember($data['customer_name'], $data['customer_phone'], $email, $data['customer_zip'] ?? null);

        return response()->json($this->payload($reservation), 201);
    }

    /** A kategóriák csak a kiválasztott székekre vonatkozhatnak. */
    private function assertCategoriesMatchSeats(array $data): void
    {
        $unknown = array_diff(array_keys($data['seat_categories'] ?? []), $data['seatKeys']);
        if ($unknown) {
            throw ValidationException::withMessages(['seat_categories' => 'A jegykategória nem kiválasztott székre vonatkozik.']);
        }
    }

    /** A pénztár "Egyéb szolgáltatások" menüjének tételei és a Dolgozó jegy beállított ára (a székes eladáshoz). */
    public function services(): JsonResponse
    {
        return response()->json([
            'services' => ExtraService::where('kind', ExtraService::KIND_SERVICE)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'price']),
            'staff_price' => ExtraService::staffPrice(),
        ]);
    }

    /**
     * Egyéb szolgáltatások értékesítése: minden darabról külön, folyamatos sorszámú nyugta készül, rajta a szolgáltatás
     * nevével és az árral. Az árat mindig a szerver az adatbázisból veszi.
     */
    public function sellServices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.service_id' => ['required', 'integer', 'distinct', 'exists:extra_services,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'payment_method' => ['required', 'string', 'in:cash,card,szep_card'],
        ]);

        $services = ExtraService::whereIn('id', collect($data['items'])->pluck('service_id'))->get()->keyBy('id');

        $lines = [];
        foreach ($data['items'] as $item) {
            $service = $services[$item['service_id']];
            if ($service->kind !== ExtraService::KIND_SERVICE) {
                return response()->json(['message' => "A(z) {$service->name} székhez kötött, a székválasztásnál adható el."], 422);
            }
            for ($i = 0; $i < $item['quantity']; $i++) {
                $lines[] = ['name' => $service->name, 'price' => $service->price];
            }
        }
        if (count($lines) > 50) {
            return response()->json(['message' => 'Egyszerre legfeljebb 50 darab adható el.'], 422);
        }

        $tickets = $this->tickets->issueForServices($lines, $data['payment_method'], $request->user());

        return response()->json(['tickets' => $tickets->values(), 'total' => (int) $tickets->sum('price_amount')], 201);
    }

    /** A mai szolgáltatás-nyugták (sztornózáshoz): a pénztáros a sajátjait, a vezető mindenkiét látja. */
    public function serviceTickets(Request $request): JsonResponse
    {
        $from = Carbon::now('Europe/Budapest')->startOfDay()->utc();

        $tickets = Ticket::where('category', TicketCategory::SERVICE)
            ->where('sold_at', '>=', $from)
            ->when(!$request->user()->hasPermission('daily_close.all'), fn($q) => $q->where('sold_by_user_id', $request->user()->id))
            ->orderByDesc('id')
            ->get();

        return response()->json($tickets->values());
    }

    /** Vásárlók keresése a helyszíni foglalás névmezőjének javaslataihoz (név, telefonszám vagy e-mail részlet alapján). */
    public function searchCustomers(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('q', ''));
        if (mb_strlen($search) < 2) {
            return response()->json([]);
        }

        $like = '%' . addcslashes($search, '%_\\') . '%';

        return response()->json(
            Customer::where(fn($q) => $q->where('name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like))
                ->orderBy('name')
                ->limit(8)
                ->get(['id', 'name', 'email', 'phone', 'zip'])
        );
    }

    /**
     * Függő (kifizetetlen) foglalások keresése foglalási szám alapján, minden még értékesíthető előadásban;
     * a találat az előadás azonosítóját is tartalmazza, hogy a pénztár odaugorhasson.
     */
    public function searchReservations(Request $request): JsonResponse
    {
        $digits = preg_replace('/\D+/', '', (string) $request->query('q', ''));
        if ($digits === '') {
            return response()->json([]);
        }

        $reservations = Reservation::query()
            ->where('status', 'PENDING')
            ->where('id', 'like', $digits . '%')
            ->whereHas('showtime', fn($q) => $q
                ->where('status', 'active')
                ->where('is_external', false)
                ->whereDoesntHave('theaterShow', fn($t) => $t->where('venue_sales_only', true))
                ->where('starts_at', '>=', now()->subMinutes(self::SALES_GRACE_MINUTES)))
            ->with(['items', 'showtime.movie'])
            ->orderByRaw('id = ? desc', [(int) $digits])
            ->orderBy('id')
            ->limit(8)
            ->get();

        return response()->json($reservations->map(fn(Reservation $r) => [
            'id' => $r->id,
            'showtime_id' => $r->showtime_id,
            'customer_name' => $r->customer_name,
            'customer_phone' => $r->customer_phone,
            'total_amount' => $r->total_amount,
            'seat_keys' => $r->items->pluck('seat_key')->values(),
            'movie_title' => $r->showtime?->movie?->title,
            'starts_at' => $r->showtime?->starts_at,
        ])->values());
    }

    /**
     * Függő foglalás módosítása: vásárlói adatok és/vagy a székek cseréje.
     * Kifizetett és online fizetés alatt álló foglalás nem módosítható.
     */
    public function updateReservation(Reservation $reservation, Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:255', 'regex:/^[^<>\x00-\x1F\x7F]+$/u'],
            'customer_phone' => ['required', 'string', 'max:20'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'seatKeys' => ['sometimes', 'array', 'min:1', 'max:20'],
            'seatKeys.*' => ['string', 'max:120', 'distinct'],
        ]);

        try {
            $result = DB::transaction(function () use ($reservation, $data, $request) {
                $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->first();

                if (!$locked || $locked->status !== 'PENDING') {
                    return ['message' => 'Csak függő (ki nem fizetett) foglalás módosítható.', 'status' => 409];
                }
                if ($locked->payment_provider === SimplePayService::PROVIDER) {
                    return ['message' => 'Az online fizetés alatt álló foglalás nem módosítható.', 'status' => 409];
                }

                $locked->load('showtime.movie', 'showtime.auditorium', 'items');
                $before = $locked->items->pluck('seat_key')->sort()->values()->all();
                $wanted = isset($data['seatKeys']) ? collect($data['seatKeys'])->sort()->values()->all() : $before;
                $removed = array_values(array_diff($before, $wanted));
                $added = array_values(array_diff($wanted, $before));

                if (($removed || $added) && $locked->showtime && ($error = $this->salesClosedReason($locked->showtime))) {
                    return ['message' => $error, 'status' => 422];
                }

                $email = trim((string) ($data['customer_email'] ?? ''));
                $locked->update([
                    'customer_name' => $data['customer_name'],
                    'customer_phone' => $data['customer_phone'],
                    'customer_email' => $email !== '' ? $email : self::WALK_IN_EMAIL,
                ]);

                if ($removed) {
                    $locked->items()->whereIn('seat_key', $removed)->delete();
                    SeatLock::where('reservation_id', $locked->id)->whereIn('seat_key', $removed)->delete();
                }
                if ($added) {
                    $this->claims->claimSeats($locked->showtime, $locked, $added, null);
                }
                if ($removed || $added) {
                    $locked->update(['total_amount' => (int) $locked->items()->sum('price_amount')]);
                }

                ActivityLogger::log(
                    'reservation.updated',
                    sprintf('Foglalás módosítva: #%d, %s%s%s', $locked->id, $data['customer_name'], $added ? ', új székek: ' . implode(', ', $added) : '', $removed ? ', elvett székek: ' . implode(', ', $removed) : ''),
                    $locked,
                    ['added' => $added, 'removed' => $removed, 'amount' => $locked->total_amount, 'showtime_id' => $locked->showtime_id],
                    $request->user(),
                    "Foglalás #{$locked->id}"
                );

                return ['reservation' => $locked];
            });
        } catch (SeatUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        if (isset($result['message'])) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return response()->json($this->payload($result['reservation']->fresh()));
    }

    /**
     * Meglévő (függő) foglalás kifizetése a pénztárban.
     */
    public function payReservation(Reservation $reservation, Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required_without:payments', 'nullable', 'string', 'in:cash,card,szep_card'],
            'payments' => ['sometimes', 'array', 'min:1', 'max:5'],
            'payments.*.method' => ['required', 'string', Rule::in(PaymentSplit::METHODS)],
            'payments.*.amount' => ['required', 'integer', 'min:1', 'max:10000000'],
            // Részfizetés: csak ezeket a székeket fizeti ki, a többi a foglalásban marad
            'seat_keys' => ['sometimes', 'array', 'min:1', 'max:20'],
            'seat_keys.*' => ['string', 'max:120', 'distinct'],
        ]);

        $reservation->load('showtime.movie', 'showtime.auditorium');

        if ($reservation->status !== 'PENDING') {
            return response()->json(['message' => 'A foglalás nem függő állapotú.'], 422);
        }

        if ($reservation->expires_at && $reservation->expires_at < now()) {
            return response()->json(['message' => 'A foglalás lejárt.'], 422);
        }

        if ($reservation->showtime && ($error = $this->salesClosedReason($reservation->showtime))) {
            return response()->json(['message' => $error], 422);
        }

        try {
            $paid = DB::transaction(function () use ($reservation, $data, $request) {
                $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->first();
                if (!$locked || $locked->status !== 'PENDING') {
                    return ['message' => 'A foglalás nem függő állapotú.', 'status' => 422];
                }

                $locked->load('items', 'showtime.movie', 'showtime.auditorium');
                $paySeats = array_values($data['seat_keys'] ?? []);
                $allSeats = $locked->items->pluck('seat_key')->all();

                if (!$paySeats || count($paySeats) >= count($allSeats)) {
                    return ['reservation' => $this->markPaid($locked, $data['payment_method'] ?? null, $request, $data['payments'] ?? null)];
                }
                if (array_diff($paySeats, $allSeats)) {
                    return ['message' => 'A kiválasztott szék nem tartozik a foglaláshoz.', 'status' => 422];
                }
                if ($locked->payment_provider === SimplePayService::PROVIDER) {
                    return ['message' => 'Az online fizetés alatt álló foglalás nem osztható.', 'status' => 409];
                }

                $paidReservation = $this->splitOffPaidSeats($locked, $paySeats, $request);

                return ['reservation' => $this->markPaid($paidReservation, $data['payment_method'] ?? null, $request, $data['payments'] ?? null)];
            });
        } catch (SeatUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        if (isset($paid['message'])) {
            return response()->json(['message' => $paid['message']], $paid['status']);
        }

        return response()->json($this->payload($paid['reservation']));
    }

    /**
     * Részfizetés: a kifizetett székek külön (fizetett) foglalásba kerülnek, a többi az eredeti foglalásban marad.
     * Tranzakcióban hívandó, zárolt foglalásra.
     */
    private function splitOffPaidSeats(Reservation $locked, array $paySeats, Request $request): Reservation
    {
        $allSeats = $locked->items->pluck('seat_key')->all();

        $paidReservation = Reservation::create([
            'showtime_id' => $locked->showtime_id,
            'customer_email' => $locked->customer_email,
            'customer_name' => $locked->customer_name,
            'customer_phone' => $locked->customer_phone,
            'customer_zip' => $locked->customer_zip,
            'status' => 'PENDING',
            'currency' => $locked->currency,
            'total_amount' => 0,
            'expires_at' => null,
            'is_hold' => (bool) $locked->is_hold,
        ]);

        $locked->items()->whereIn('seat_key', $paySeats)->update(['reservation_id' => $paidReservation->id]);
        SeatLock::where('reservation_id', $locked->id)->whereIn('seat_key', $paySeats)->update(['reservation_id' => $paidReservation->id]);

        $paidReservation->update(['total_amount' => (int) $paidReservation->items()->sum('price_amount')]);
        $locked->update(['total_amount' => (int) $locked->items()->sum('price_amount')]);

        ActivityLogger::log(
            'reservation.updated',
            sprintf('Részfizetés: #%d foglalásból %d szék kifizetve (új foglalás: #%d), %d szék foglalt marad', $locked->id, count($paySeats), $paidReservation->id, count($allSeats) - count($paySeats)),
            $locked,
            ['paid_seats' => $paySeats, 'paid_reservation_id' => $paidReservation->id, 'showtime_id' => $locked->showtime_id],
            $request->user(),
            "Foglalás #{$locked->id}"
        );

        return $paidReservation->load('showtime.movie', 'showtime.auditorium');
    }

    public function reservationTickets(Reservation $reservation): JsonResponse
    {
        return response()->json(
            $reservation->tickets()->orderBy('id')->get()
        );
    }

    /** @throws SeatUnavailableException */
    private function markPaid(Reservation $reservation, ?string $method, Request $request, ?array $payments = null): Reservation
    {
        // A székek zárolása nem törlődik, hanem véglegessé válik: az eladott szék nem adható ki újra
        $this->claims->finalizeClaims($reservation);

        $payments = $payments ? PaymentSplit::normalize($payments) : null;
        if ($payments) {
            // Az élménykártyás jegyek értékét a kártya fedezi, a befizetéseknek a többi tétel árát kell kiadniuk
            $payable = (int) $reservation->items()->get()
                ->reject(fn($item) => $item->category === TicketCategory::EXPERIENCE_CARD)
                ->sum('price_amount');

            if ($payable <= 0) {
                $payments = null;
            } else {
                $entered = array_sum(array_column($payments, 'amount'));
                if ($entered !== $payable) {
                    throw ValidationException::withMessages([
                        'payments' => sprintf(
                            'A részfizetés összege (%s Ft) nem egyezik a fizetendő összeggel (%s Ft).',
                            number_format($entered, 0, ',', ' '),
                            number_format($payable, 0, ',', ' ')
                        ),
                    ]);
                }
                $method = count($payments) > 1 ? PaymentSplit::MIXED : $payments[0]['method'];
            }
        }
        $method ??= 'cash';

        $reservation->update([
            'status' => 'PAID',
            'payment_provider' => $method,
            'payment_ref' => 'pos',
            'expires_at' => null,
            'handled_by_admin_id' => $request->user()->id,
        ]);

        $this->tickets->issueForReservation($reservation, $method, $request->user(), 'pos', $payments);

        return $reservation;
    }

    private function payload(Reservation $reservation): array
    {
        $reservation->load('items', 'showtime.movie', 'showtime.auditorium');

        return [
            'reservation' => $reservation,
            'tickets' => $reservation->tickets()->orderBy('id')->get(),
        ];
    }

    /**
     * A kosárba tett foglalás fizethetőségének feltételei, ugyanazok, mint az egyedi kifizetésnél. Részfizetésnél
     * csak a foglalás székei fizethetők, és az online fizetés alatt álló foglalás nem osztható.
     */
    private function cartReservationError(Reservation $reservation, array $seatKeys): ?string
    {
        $label = "A #{$reservation->id} foglalás";

        if ($reservation->status !== 'PENDING') {
            return "{$label} nem függő állapotú.";
        }
        if ($reservation->expires_at && $reservation->expires_at < now()) {
            return "{$label} lejárt.";
        }
        if ($reservation->showtime && ($error = $this->salesClosedReason($reservation->showtime))) {
            return "{$label}: {$error}";
        }

        $allSeats = $reservation->items->pluck('seat_key')->all();
        if (array_diff($seatKeys, $allSeats)) {
            return "{$label}: a kiválasztott szék nem tartozik a foglaláshoz.";
        }
        if (count($seatKeys) < count($allSeats) && $reservation->payment_provider === SimplePayService::PROVIDER) {
            return "{$label}: az online fizetés alatt álló foglalás nem osztható.";
        }

        return null;
    }

    private function salesClosedReason(Showtime $showtime): ?string
    {
        if ($showtime->isVenueSalesOnly()) {
            return 'Erre az előadásra a jegyeket csak a Vigadóban árulják, a pénztárban nem adható el.';
        }

        if ($showtime->is_external) {
            return 'Erre az előadásra a jegyeket külső szolgáltató értékesíti, a pénztárban nem adható el.';
        }

        if ($showtime->status !== 'active') {
            return 'Ez az előadás nem aktív.';
        }

        if ($showtime->starts_at->copy()->addMinutes(self::SALES_GRACE_MINUTES)->isPast()) {
            return 'Erre az előadásra már lezárult a jegyeladás.';
        }

        return null;
    }
}
