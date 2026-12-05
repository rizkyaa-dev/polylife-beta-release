<?php

namespace App\Queries\Dashboard;

use App\Models\Todolist;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class PriorityTodolistQuery
{
    /**
     * @return Collection<int, Todolist>
     */
    public function forUser(int $userId, Carbon $recentCompletionThreshold, int $limit = 8): Collection
    {
        $thresholdUtc = $recentCompletionThreshold->copy()->setTimezone(config('app.timezone', 'UTC'));

        $todos = Todolist::query()
            ->where('user_id', $userId)
            ->where(function ($query) use ($thresholdUtc) {
                $query->where('status', false)
                    ->orWhere(function ($sub) use ($thresholdUtc) {
                        $sub->where('status', true)
                            ->where('updated_at', '>=', $thresholdUtc);
                    });
            })
            ->orderBy('status')
            ->orderByDesc('updated_at')
            ->take($limit)
            ->get();

        $todos->each(function (Todolist $todo) use ($thresholdUtc) {
            $todo->recently_completed = $todo->status
                && $todo->updated_at !== null
                && $todo->updated_at->greaterThanOrEqualTo($thresholdUtc);
        });

        return $todos;
    }
}
