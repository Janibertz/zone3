<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiLog;
use App\Models\Coach;
use App\Services\Coach\CoachVoice;
use Inertia\Inertia;

/**
 * Die vier Coaches im Admin: wer wie viele Athleten hat, was er kostet und
 * wie er spricht. **Nur lesen** (seit 05.12.2026): der Seeder schreibt die
 * Texte aus `CoachVoice` bei jedem Deploy neu, eine Änderung hier hätte bis
 * zum nächsten Deploy gehalten.
 */
class AdminCoachController extends Controller
{
    public function index()
    {
        $coaches = Coach::withCount('users')->get()->map(function ($coach) {
            $userIds = $coach->users()->pluck('id');
            $stats   = AiLog::whereIn('user_id', $userIds)
                ->selectRaw('COUNT(*) as calls, SUM(cost_eur) as cost, SUM(total_tokens) as tokens')
                ->first();

            $coach->ai_calls  = (int)   ($stats->calls  ?? 0);
            $coach->ai_cost   = (float) ($stats->cost   ?? 0);
            $coach->ai_tokens = (int)   ($stats->tokens ?? 0);

            return $coach;
        });

        return Inertia::render('Admin/Coaches/Index', [
            'coaches' => $coaches,
        ]);
    }

    public function show(Coach $coach)
    {
        $coach->loadCount('users');

        $userIds = $coach->users()->pluck('id');
        $aiStats = [
            'total_calls'  => AiLog::whereIn('user_id', $userIds)->count(),
            'total_cost'   => (float) AiLog::whereIn('user_id', $userIds)->sum('cost_eur'),
            'total_tokens' => (int)   AiLog::whereIn('user_id', $userIds)->sum('total_tokens'),
        ];

        $recentUsers = $coach->users()
            ->latest()
            ->limit(8)
            ->get(['id', 'name', 'email', 'created_at']);

        return Inertia::render('Admin/Coaches/Show', [
            'coach'       => $coach,
            // Die Texte stehen im Code (`CoachVoice`), hier nur zum Lesen.
            'voice'       => CoachVoice::forAdmin($coach),
            'aiStats'     => $aiStats,
            'recentUsers' => $recentUsers,
        ]);
    }
}
