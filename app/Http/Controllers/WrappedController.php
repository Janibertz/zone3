<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateWrappedReviewJob;
use App\Services\WrappedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class WrappedController extends Controller
{
    public function __construct(protected WrappedService $wrapped) {}

    public function index(Request $request): Response
    {
        $user    = $request->user();
        $periods = $this->wrapped->availablePeriods($user);
        $data    = $request->validate([
            'jahr'  => 'nullable|integer|min:2000|max:2100',
            'monat' => 'nullable|integer|min:1|max:12',
        ]);

        // Ohne Angabe das jüngste Jahr mit Training; im Januar ist das meist
        // noch das vorige (Heute führt mit ?jahr= hierher).
        $year  = $data['jahr'] ?? ($periods['years'][0] ?? (int) now()->year);
        $month = isset($data['monat'], $data['jahr']) ? (int) $data['monat'] : null;
        $coach = $user->coach;

        // Ein geöffneter Jahresrückblick nimmt die Kachel auf Heute weg.
        if ($month === null) {
            $this->wrapped->markOpened($user, (int) $year);
        }

        return Inertia::render('Wrapped', [
            'initialStats'     => $this->wrapped->generate($user, $month ? 'month' : 'year', $year, $month),
            'availablePeriods' => $periods,
            'coach'            => $coach ? ['name' => $coach->name, 'slug' => $coach->slug] : null,
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        $data = $this->validatePeriod($request);

        return response()->json([
            'stats' => $this->wrapped->generate($request->user(), $data['period'], $data['year'] ?? null, $data['month'] ?? null),
        ]);
    }

    /**
     * POST, nicht GET: der Aufruf kann ein Modell anstoßen, und ein GET, der
     * Geld kostet, löst schon ein Prefetch aus.
     */
    public function review(Request $request): JsonResponse
    {
        $data  = $this->validatePeriod($request);
        $user  = $request->user();
        $stats = $this->wrapped->generate($user, $data['period'], $data['year'] ?? null, $data['month'] ?? null);

        if (empty($stats['has_data'])) {
            return response()->json(['review' => null, 'pending' => false]);
        }

        // Nach den Zahlen gemerkt: neu geschrieben wird nur, wenn sie sich ändern.
        $hash = md5(json_encode($stats['totals']) . json_encode($stats['top']) . $stats['type']['key'] . $stats['period_label']);
        $key  = "wrapped_review2:{$user->id}:{$stats['period']}:{$stats['period_label']}:{$hash}";

        if (Cache::has($key)) {
            return response()->json(['review' => Cache::get($key) ?: null, 'pending' => false]);
        }

        // Einmal anstoßen, danach nur nachfragen.
        if (Cache::add($key . ':pending', true, now()->addMinutes(5))) {
            GenerateWrappedReviewJob::dispatch($user->id, $data['period'], $data['year'] ?? null, $data['month'] ?? null, $key);
        }

        return response()->json(['review' => Cache::get($key) ?: null, 'pending' => ! Cache::has($key)]);
    }

    private function validatePeriod(Request $request): array
    {
        return $request->validate([
            'period' => 'required|in:year,month',
            'year'   => 'nullable|integer|min:2000|max:2100',
            'month'  => 'nullable|integer|min:1|max:12',
        ]);
    }
}
