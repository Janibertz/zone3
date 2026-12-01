<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\WeeklyReview;
use App\Services\AI\CoachingTextService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class GenerateWeeklyReview extends Command
{
    protected $signature   = 'ai:weekly-review {--user=* : Specific user IDs to process}';
    protected $description = 'Wochenrückblick für alle Athleten (Sonntagnacht, die Woche bis heute; sonst die letzte volle Woche)';

    public function handle(CoachingTextService $text): void
    {
        // Stufe 4: läuft Sonntagnacht für die Woche, die gerade endet. An
        // jedem anderen Tag (von Hand) die letzte volle Woche Mo–So.
        $weekEndC  = Carbon::today()->isSunday() ? Carbon::today() : Carbon::today()->previous(Carbon::SUNDAY);
        $weekEnd   = $weekEndC->toDateString();
        $weekStart = $weekEndC->copy()->subDays(6)->toDateString();

        $userIds = $this->option('user');
        $query   = User::query()->whereNull('waitlisted_at');
        if (! empty($userIds)) {
            $query->whereIn('id', $userIds);
        }

        $query->with('coach')->chunk(50, function ($users) use ($text, $weekStart, $weekEnd) {
            foreach ($users as $user) {
                // Skip if already generated for this week
                if (WeeklyReview::where('user_id', $user->id)->where('week_start', $weekStart)->exists()) {
                    continue;
                }

                $text->withCoach($user->coach?->personality_prompt);
                try {
                    $content = $text->generateWeeklyReview($user, $weekStart, $weekEnd);
                } catch (\Throwable $e) {
                    report($e);
                    continue;
                }

                if ($content) {
                    WeeklyReview::create([
                        'user_id'    => $user->id,
                        'week_start' => $weekStart,
                        'content'    => $content,
                    ]);
                    $this->line("✓ Weekly review generated for user #{$user->id}");
                } else {
                    $this->line("– Skipped user #{$user->id} (no data)");
                }
            }
        });
    }
}
