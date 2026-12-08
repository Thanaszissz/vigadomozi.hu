<?php

namespace Tests\Feature;

use App\Models\Showtime;
use App\Models\TheaterShow;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VenueOnlySalesTest extends TestCase
{
    use RefreshDatabase;

    private function showtime(bool $venueOnly): Showtime
    {
        $now = now();
        $auditoriumId = DB::table('auditoria')->insertGetId(['name' => 'Nagyterem', 'rows' => 3, 'columns' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $show = TheaterShow::create(['title' => 'Előadás', 'venue_sales_only' => $venueOnly]);

        return Showtime::create([
            'theater_show_id' => $show->id,
            'auditorium_id' => $auditoriumId,
            'starts_at' => $now->copy()->addDay(),
            'status' => 'active',
        ]);
    }

    public function test_venue_only_showtime_stays_listed_but_has_no_seat_map_and_cannot_be_booked_online(): void
    {
        $showtime = $this->showtime(true);

        $this->getJson('/api/showtimes')->assertOk()
            ->assertJsonPath('0.id', $showtime->id)
            ->assertJsonPath('0.movie.venue_sales_only', true);

        $this->getJson("/api/showtimes/{$showtime->id}")->assertOk()->assertJsonPath('seatMap', null);

        $payload = ['email' => 'a@example.test', 'name' => 'Teszt', 'phone' => '+36301234567', 'seatKeys' => ['A-01']];
        $this->postJson("/api/showtimes/{$showtime->id}/lock", $payload)->assertStatus(422);
        $this->postJson("/api/showtimes/{$showtime->id}/hold", $payload)->assertStatus(422);
        $this->assertSame(0, DB::table('reservations')->count());
    }

    public function test_regular_theater_showtime_still_has_a_seat_map(): void
    {
        $showtime = $this->showtime(false);

        $this->assertNotNull($this->getJson("/api/showtimes/{$showtime->id}")->assertOk()->json('seatMap'));
    }

    public function test_venue_only_showtime_cannot_be_sold_or_held_at_the_box_office(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => Roles::CASHIER]), ['admin:access']);
        $showtime = $this->showtime(true);
        $other = $this->showtime(false);

        $this->postJson('/api/pos/sell', ['showtime_id' => $showtime->id, 'seatKeys' => ['A-01'], 'payment_method' => 'cash'])->assertStatus(422);
        $this->postJson('/api/pos/hold', ['showtime_id' => $showtime->id, 'seatKeys' => ['A-01'], 'customer_name' => 'Kiss Pál', 'customer_phone' => '+36301234567'])->assertStatus(422);
        $this->postJson('/api/pos/sell-multi', [
            'items' => [['showtime_id' => $other->id, 'seatKeys' => ['A-01']], ['showtime_id' => $showtime->id, 'seatKeys' => ['A-02']]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('reservations')->count());
        $this->postJson('/api/pos/sell', ['showtime_id' => $other->id, 'seatKeys' => ['A-01'], 'payment_method' => 'cash'])->assertCreated();
    }

    public function test_flag_is_saved_from_the_theater_show_admin(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => Roles::ADMIN]), ['admin:access']);

        $id = $this->postJson('/api/theater-shows-admin', ['title' => 'Előadás', 'description' => 'Leírás', 'venue_sales_only' => '1'])
            ->assertCreated()->assertJsonPath('venue_sales_only', true)->json('id');

        $this->putJson("/api/theater-shows-admin/{$id}", ['venue_sales_only' => '0'])->assertOk()->assertJsonPath('venue_sales_only', false);
    }
}
