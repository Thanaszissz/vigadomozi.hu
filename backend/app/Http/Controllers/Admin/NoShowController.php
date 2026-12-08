<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NoShowIncident;
use App\Services\ActivityLogger;
use App\Services\NoShowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Fekete lista: azok a nézők, akik a lefoglalt jegyet nem vették át. */
class NoShowController extends Controller
{
    public function __construct(private NoShowService $noShows)
    {
    }

    public function index(): JsonResponse
    {
        $this->noShows->sync();

        return response()->json([
            'notorious_after' => NoShowService::NOTORIOUS_AFTER,
            'customers' => $this->noShows->customers(),
        ]);
    }

    /** Egy bejegyzés visszavonása (pl. mégis átvette a jegyet): a számlálóból kikerül, és nem keletkezik újra. */
    public function dismiss(NoShowIncident $incident, Request $request): JsonResponse
    {
        if ($incident->dismissed_at === null) {
            $incident->update(['dismissed_at' => now()]);

            ActivityLogger::log(
                'blacklist.incident_dismissed',
                sprintf('Fekete lista: %s át nem vett foglalása visszavonva (#%d, %s)', $incident->email, $incident->reservation_id, $incident->program_title ?? '—'),
                null,
                ['email' => $incident->email, 'reservation_id' => $incident->reservation_id],
                subjectLabel: $incident->email
            );
        }

        return response()->json(['status' => 'ok']);
    }

    /** A vásárló törlése a fekete listáról: az összes bejegyzése visszavonva lesz. */
    public function remove(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = mb_strtolower(trim($data['email']));

        $count = NoShowIncident::active()->where('email', $email)->update(['dismissed_at' => now()]);

        ActivityLogger::log(
            'blacklist.removed',
            sprintf('Fekete lista: %s törölve a listáról (%d bejegyzés)', $email, $count),
            null,
            ['email' => $email, 'incidents' => $count],
            subjectLabel: $email
        );

        return response()->json(['status' => 'ok', 'dismissed' => $count]);
    }
}
