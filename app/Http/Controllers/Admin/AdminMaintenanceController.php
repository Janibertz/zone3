<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminPushService;
use App\Services\Maintenance\Maintenance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

/**
 * Admin → Mehr → Wartung (Mockup „Zone3 Wartung und Offline“, Board C):
 * Zeitfenster, Vorlauf des Hinweises, Text, Telegram, jetzt starten, beenden.
 */
class AdminMaintenanceController extends Controller
{
    public function __construct(private Maintenance $maintenance) {}

    public function show(AdminPushService $push)
    {
        $m = $this->maintenance;

        return Inertia::render('Admin/Maintenance', [
            'state' => [
                'active'       => $m->isActive(),
                'by_hand'      => $m->startedByHand(),
                'announced'    => $m->isAnnounced(),
                'starts_at'    => $m->startsAt()?->format('Y-m-d\TH:i'),
                'ends_at'      => $m->endsAt()?->format('Y-m-d\TH:i'),
                'text'         => $m->text(),
                'banner_hours' => $m->bannerHours(),
                'telegram'     => $m->announcesOnTelegram(),
                'telegram_sent'=> $m->startsAt() && $m->announcedFor() === $m->startsAt()->toIso8601String(),
                'line'         => $m->line(),
            ],
            'telegramReach' => $push->audience('group', 'telegram')->count(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'starts_at'    => 'required|date|after:now',
            'ends_at'      => 'required|date|after:starts_at',
            'text'         => 'nullable|string|max:300',
            'banner_hours' => 'required|integer|in:1,3,6,12,24,48',
            'telegram'     => 'boolean',
        ]);
        $this->maintenance->schedule($data);
        Log::info('Wartung angekündigt', ['user_id' => $request->user()->id, 'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at']]);

        return back()->with('success', 'Wartung angekündigt.');
    }

    public function start(Request $request)
    {
        $data = $request->validate(['ends_at' => 'nullable|date|after:now', 'text' => 'nullable|string|max:300']);
        if (array_key_exists('text', $data)) {
            \App\Models\AppSetting::set('maintenance_text', $data['text']);
        }
        $this->maintenance->startNow($data['ends_at'] ?? null);
        Log::warning('Wartung gestartet', ['user_id' => $request->user()->id]);

        return back()->with('success', 'Wartung läuft. Athleten sehen jetzt den Wartungsbildschirm.');
    }

    public function end(Request $request)
    {
        $this->maintenance->end();
        Log::warning('Wartung beendet', ['user_id' => $request->user()->id]);

        return back()->with('success', 'Wartung beendet.');
    }
}
