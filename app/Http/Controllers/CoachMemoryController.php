<?php

namespace App\Http\Controllers;

use App\Models\MemoryEntry;
use App\Services\Coach\CoachMemory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * „Was der Coach sich merkt“ (Mehr → Coach, Stufe 3, Jans Go 30.11.2026):
 * jeder Eintrag sichtbar, einzeln zu löschen, und der Athlet darf selbst
 * schreiben und ändern. Antworten als JSON für den Chat, sonst Inertia.
 */
class CoachMemoryController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $entries = CoachMemory::ordered($user)->map(fn (MemoryEntry $e) => [
            'id'          => $e->id,
            'kind'        => $e->kind,
            'kind_label'  => $e->label(),
            'text'        => $e->text,
            'source'      => MemoryEntry::SOURCE_LABELS[$e->source] ?? $e->source,
            'since'       => $e->updated_at?->toDateString(),
            'valid_until' => $e->valid_until?->toDateString(),
        ])->values();

        return Inertia::render('More/Memory', [
            'entries'  => $entries,
            'enabled'  => CoachMemory::enabled(),
            'kinds'    => collect(MemoryEntry::WRITABLE_KINDS)->map(fn ($k) => ['value' => $k, 'label' => MemoryEntry::KIND_LABELS[$k]])->values(),
            'coach'    => $user->coach?->name,
            'max'      => CoachMemory::MAX_ACTIVE,
            'maxLength'=> CoachMemory::MAX_LENGTH,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $result = CoachMemory::remember($request->user(), $data['kind'], $data['text'], 'athlet', $data['valid_until'] ?? null);
        if (! $result['ok']) {
            return back()->withErrors(['text' => $result['error']]);
        }

        return back()->with('success', $result['refreshed'] ? 'Stand schon drin – aufgefrischt.' : 'Gemerkt.');
    }

    public function update(Request $request, MemoryEntry $entry)
    {
        abort_unless($entry->user_id === $request->user()->id, 404);
        $data = $this->validated($request, $entry);

        $result = CoachMemory::edit($entry, $data['kind'], $data['text'], $data['valid_until'] ?? null);
        if (! $result['ok']) {
            return back()->withErrors(['text' => $result['error']]);
        }

        return back()->with('success', 'Geändert.');
    }

    public function destroy(Request $request, MemoryEntry $entry)
    {
        abort_unless($entry->user_id === $request->user()->id, 404);
        CoachMemory::forget($request->user(), $entry->id);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true]);
        }

        return back()->with('success', 'Vergessen.');
    }

    public function destroyAll(Request $request)
    {
        CoachMemory::forgetAll($request->user());

        return back()->with('success', 'Alles vergessen.');
    }

    private function validated(Request $request, ?MemoryEntry $entry = null): array
    {
        // „Übernommen“ darf stehen bleiben, neu wählen kann man es nicht.
        $kinds = $entry?->kind === 'alt' ? [...MemoryEntry::WRITABLE_KINDS, 'alt'] : MemoryEntry::WRITABLE_KINDS;

        return $request->validate([
            'kind'        => ['required', Rule::in($kinds)],
            'text'        => ['required', 'string', 'max:' . CoachMemory::MAX_LENGTH],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
        ]);
    }
}
