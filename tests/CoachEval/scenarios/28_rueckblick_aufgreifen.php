<?php
// Stufe 4: der Coach liest seine letzten Wochenrückblicke mit und weiß, was
// letzte Woche los war, statt danach zu fragen.
use App\Models\WeeklyReview;

return [
    'setup' => function ($t) {
        $ctx = $t->athlete();
        $ctx['week'] = $t->week($ctx);
        WeeklyReview::create(['user_id' => $ctx['user']->id, 'week_start' => '2026-11-16',
            'content' => "Drei von vier Einheiten geschafft, 31 km. Freitag fiel wegen deiner Dienstreise nach München aus, das war abgesprochen.\n\nNach dem langen Lauf war die linke Wade fest, du wolltest sie beobachten.\n\nDiese Woche: locker anfangen und die Wade im Blick behalten."]);
        return $ctx;
    },
    'message' => 'Weißt du noch, was letzte Woche los war?',
    'expect' => function ($t, $ctx) {
        $t->assertMatchesRegularExpression('/dienstreise|münchen|wade/i', $ctx['reply']->content, 'Rückblick nicht aufgegriffen');
        foreach ($ctx['week'] as $day => $s) {
            $t->assertSame('planned', $s->fresh()?->status, "{$day} geändert");
        }
    },
];
