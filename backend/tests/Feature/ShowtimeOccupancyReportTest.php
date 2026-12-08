<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\Showtime;
use App\Models\TheaterShow;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Lement előadások riport: terem, eladott, foglalt de át nem vett és szabad helyek, nap / hét / hónap / év szerint. */
class ShowtimeOccupancyReportTest extends TestCase
{
    use RefreshDatabase;

    private function showtime(\DateTimeInterface $startsAt, array $attributes = [], ?int $auditoriumId = null): Showtime
    {
        $now = now();
        $auditoriumId ??= DB::table('auditoria')->insertGetId(['name' => 'Nagyterem', 'rows' => 3, 'columns' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $movie = Movie::create(['title' => 'Film']);

        return Showtime::create($attributes + [
            'movie_id' => $movie->id,
            'auditorium_id' => $auditoriumId,
            'starts_at' => $startsAt,
            'status' => 'active',
            'pricing_override_json' => ['rows' => ['A' => 2000]],
        ]);
    }

    private function cashier(string $role = Roles::MANAGER): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => $role]), ['admin:access']);
    }

    /** Eladott és foglalt jegyek egy (még jövőbeli) előadásra, amit utána a múltba tolunk. */
    private function sellAndHold(Showtime $showtime, int $sold, int $held): void
    {
        $seats = fn(string $row, int $n) => array_map(fn($i) => sprintf('%s-%02d', $row, $i), range(1, $n));

        if ($sold > 0) {
            $this->postJson('/api/pos/sell', ['showtime_id' => $showtime->id, 'seatKeys' => $seats('A', $sold), 'payment_method' => 'cash'])->assertCreated();
        }
        if ($held > 0) {
            $this->postJson('/api/pos/hold', ['showtime_id' => $showtime->id, 'seatKeys' => $seats('B', $held), 'customer_name' => 'Kiss Pál', 'customer_phone' => '+36301234567'])->assertCreated();
        }
    }

    public function test_report_lists_finished_showtimes_with_sold_missed_and_free_seats(): void
    {
        $this->cashier();
        $showtime = $this->showtime(now()->addDay());
        $this->sellAndHold($showtime, 4, 3);
        $showtime->update(['starts_at' => now()->subHours(3)]);

        $date = now()->setTimezone('Europe/Budapest')->subHours(3)->toDateString();
        $response = $this->getJson("/api/reports/showtimes?period=day&date={$date}")->assertOk();

        $response->assertJsonPath('rows.0.id', $showtime->id)
            ->assertJsonPath('rows.0.auditorium', 'Nagyterem')
            ->assertJsonPath('rows.0.capacity', 15)
            ->assertJsonPath('rows.0.sold', 4)
            ->assertJsonPath('rows.0.missed', 3)
            ->assertJsonPath('rows.0.free', 8)
            ->assertJsonPath('summary.showtimes', 1)
            ->assertJsonPath('summary.sold', 4)
            ->assertJsonPath('summary.free', 8);
    }

    public function test_only_started_regular_showtimes_are_listed_and_periods_filter_them(): void
    {
        $this->cashier();
        $past = $this->showtime(now()->subDays(2));
        $this->showtime(now()->addDay());
        $this->showtime(now()->subDays(2), ['status' => 'cancelled']);
        $this->showtime(now()->subDays(2), ['is_external' => true, 'external_url' => 'https://jegy.example.test']);

        $venueShow = TheaterShow::create(['title' => 'Előadás', 'venue_sales_only' => true]);
        $this->showtime(now()->subDays(2), ['movie_id' => null, 'theater_show_id' => $venueShow->id]);

        $day = now()->setTimezone('Europe/Budapest')->subDays(2)->toDateString();
        $ids = fn(string $period, string $date) => collect($this->getJson("/api/reports/showtimes?period={$period}&date={$date}")->assertOk()->json('rows'))->pluck('id')->all();

        foreach (['day', 'week', 'month', 'year'] as $period) {
            // A hét / hónap / év a megadott napot tartalmazza: itt mindig megvan az előadás (a határokat a nap-tesztek fedik)
            $this->assertContains($past->id, $ids($period, $day), $period);
        }
        $this->assertSame([$past->id], $ids('day', $day));
        $this->assertSame([], $ids('day', now()->setTimezone('Europe/Budapest')->subDays(10)->toDateString()));
        $this->assertSame([], $ids('year', now()->setTimezone('Europe/Budapest')->subYears(2)->toDateString()));
    }

    public function test_validation_and_permission(): void
    {
        $this->cashier(Roles::CASHIER);
        $this->getJson('/api/reports/showtimes?period=day&date=2026-01-01')->assertForbidden();

        $this->cashier(Roles::MANAGER);
        $this->getJson('/api/reports/showtimes?period=century&date=2026-01-01')->assertStatus(422);
        $this->getJson('/api/reports/showtimes?period=day')->assertStatus(422);
    }
}
