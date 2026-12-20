<?php

namespace App\Actions\Todolist;

use App\Models\Todolist;
use Illuminate\Support\Facades\DB;

class ToggleTodolistStatusAction
{
    public function __invoke(Todolist $todolist, bool $status): Todolist
    {
        $todolist->update([
            'status' => $status,
        ]);

        $todolist->reminders()->update([
            'aktif' => $status ? false : true,
            'server_version' => DB::raw('COALESCE(server_version, 1) + 1'),
            'updated_at' => now(),
        ]);

        return $todolist->fresh(['reminders']);
    }
}
