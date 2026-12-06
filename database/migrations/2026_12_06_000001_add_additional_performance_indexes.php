<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @return array<string, array<int, array{name: string, columns: array<int, string>}>>
     */
    private function indexes(): array
    {
        return [
            'reminders' => [
                ['name' => 'reminders_aktif_waktu_idx', 'columns' => ['aktif', 'waktu_reminder']],
            ],
            'affiliation_broadcasts' => [
                ['name' => 'aff_broadcast_image_path_idx', 'columns' => ['image_path']],
            ],
            'affiliation_broadcast_targets' => [
                ['name' => 'aff_broadcast_targets_b_tpl_idx', 'columns' => ['broadcast_id', 'affiliation_template_id']],
            ],
            'todolists' => [
                ['name' => 'todolists_user_status_updated_idx', 'columns' => ['user_id', 'status', 'updated_at']],
                ['name' => 'todolists_user_created_idx', 'columns' => ['user_id', 'created_at']],
            ],
            'catatans' => [
                ['name' => 'catatans_user_trash_tanggal_idx', 'columns' => ['user_id', 'status_sampah', 'tanggal', 'id']],
                ['name' => 'catatans_user_trash_updated_idx', 'columns' => ['user_id', 'status_sampah', 'updated_at', 'id']],
            ],
            'catatan_search_tokens' => [
                ['name' => 'catatan_tokens_user_hash_cid_idx', 'columns' => ['user_id', 'token_hash', 'catatan_id']],
            ],
            'jobs' => [
                ['name' => 'jobs_queue_reserved_avail_idx', 'columns' => ['queue', 'reserved_at', 'available_at']],
            ],
            'sessions' => [
                ['name' => 'sessions_activity_user_idx', 'columns' => ['last_activity', 'user_id']],
            ],
            'users' => [
                ['name' => 'users_aff_tpl_status_acc_idx', 'columns' => ['affiliation_template_id', 'affiliation_status', 'account_status']],
            ],
            'cache' => [
                ['name' => 'cache_expiration_idx', 'columns' => ['expiration']],
            ],
            'sync_operations' => [
                ['name' => 'sync_operations_created_idx', 'columns' => ['created_at']],
            ],
            'ai_chat_run_steps' => [
                ['name' => 'ai_steps_run_kind_status_idx', 'columns' => ['run_id', 'kind', 'status', 'id']],
                ['name' => 'ai_steps_tool_status_run_idx', 'columns' => ['tool_name', 'status', 'run_id', 'id']],
                ['name' => 'ai_steps_created_idx', 'columns' => ['created_at']],
            ],
            'ai_chat_messages' => [
                ['name' => 'ai_messages_created_idx', 'columns' => ['created_at']],
            ],
            'ai_action_proposals' => [
                ['name' => 'ai_proposals_status_updated_idx', 'columns' => ['status', 'updated_at']],
            ],
            'ai_science_executions' => [
                ['name' => 'ai_science_status_created_idx', 'columns' => ['status', 'created_at']],
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->indexes() as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($indexes as $index) {
                if (Schema::hasIndex($tableName, $index['name']) || Schema::hasIndex($tableName, $index['columns'])) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->index($index['columns'], $index['name']);
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach (array_reverse($indexes) as $index) {
                if (! Schema::hasIndex($tableName, $index['name'])) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index['name']);
                });
            }
        }
    }
};
