<?php

namespace Tests\Feature\Performance;

use App\Actions\Catatan\BulkForceDeleteCatatanAction;
use App\Actions\Catatan\BulkRestoreCatatanAction;
use App\Http\Controllers\Api\AuthController;
use App\Models\AiChatBranch;
use App\Models\AiChatMessage;
use App\Models\AiChatRun;
use App\Models\AiChatSession;
use App\Models\Catatan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_correlation_headers_are_attached(): void
    {
        $response = $this->get('/up');
        $response->assertOk();
        $this->assertNotEmpty($response->headers->get('X-Request-Id'));
        $this->assertNotNull($response->headers->get('X-Response-Time-Ms'));

        $customId = 'req-trace-12345';
        $traced = $this->withHeaders(['X-Request-Id' => $customId])->get('/up');
        $traced->assertOk();
        $this->assertSame($customId, $traced->headers->get('X-Request-Id'));
    }

    public function test_bulk_restore_bumps_server_version_and_bulk_force_delete_removes_trashed(): void
    {
        $user = User::factory()->create();
        $catatan = Catatan::create([
            'user_id' => $user->id,
            'judul' => 'Test Catatan',
            'isi' => 'Isi rahasia catatan',
            'tanggal' => now()->toDateString(),
            'status_sampah' => true,
            'server_version' => 2,
        ]);

        $restoredCount = app(BulkRestoreCatatanAction::class)(collect([$catatan]));
        $this->assertSame(1, $restoredCount);

        $fresh = $catatan->fresh();
        $this->assertNotNull($fresh);
        $this->assertFalse((bool) $fresh->status_sampah);
        $this->assertSame(3, (int) $fresh->server_version);

        $fresh->delete();
        $this->assertSoftDeleted('catatans', ['id' => $fresh->id]);

        $deletedCount = app(BulkForceDeleteCatatanAction::class)(collect([$fresh]));
        $this->assertSame(1, $deletedCount);
        $this->assertDatabaseMissing('catatans', ['id' => $fresh->id]);
    }

    public function test_sync_pull_supports_limit_pagination(): void
    {
        $user = User::factory()->create();
        for ($i = 1; $i <= 3; $i++) {
            Catatan::create([
                'user_id' => $user->id,
                'client_uuid' => (string) Str::uuid(),
                'judul' => "Note {$i}",
                'isi' => "Content {$i}",
                'tanggal' => now()->toDateString(),
                'status_sampah' => false,
                'server_version' => 1,
            ]);
        }

        $token = $user->createToken(
            'perf-test',
            [AuthController::MOBILE_API_ABILITY],
            now()->addDay()
        )->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/v1/sync/pull?limit=2');
        $response->assertOk();
        $response->assertJsonPath('data.has_more', true);
        $response->assertJsonCount(2, 'data.entities.catatan');
    }

    public function test_ai_run_status_uses_lightweight_controller_and_enforces_ownership(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $session = AiChatSession::create(['user_id' => $owner->id, 'title' => 'Sesi']);
        $branch = AiChatBranch::create(['session_id' => $session->id, 'title' => 'Utama']);
        $userMsg = AiChatMessage::create([
            'session_id' => $session->id,
            'branch_id' => $branch->id,
            'role' => 'user',
            'status' => 'completed',
            'content' => 'Halo',
        ]);
        $run = AiChatRun::create([
            'session_id' => $session->id,
            'branch_id' => $branch->id,
            'user_message_id' => $userMsg->id,
            'status' => 'running',
            'attempts' => 1,
            'started_at' => now(),
            'heartbeat_at' => now(),
            'lease_expires_at' => now()->addMinutes(5),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($owner)
            ->getJson(route('ai.runs.show', $run->id))
            ->assertStatus(202)
            ->assertJsonPath('status', 'running');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, count($queries));

        $this->actingAs($other)
            ->getJson(route('ai.runs.show', $run->id))
            ->assertNotFound();
    }

    public function test_workspace_app_css_includes_shared_sidebar_mode_switch_and_close_button_styles(): void
    {
        $appCss = file_get_contents(resource_path('css/app.css'));
        $sidebarCss = file_get_contents(resource_path('css/workspace-sidebar.css'));

        $this->assertIsString($appCss);
        $this->assertIsString($sidebarCss);

        $this->assertStringContainsString("@import './workspace-mode-switch.css';", $appCss);
        $this->assertStringContainsString("@import './workspace-sidebar.css';", $appCss);
        $this->assertStringNotContainsString("@import './ai-workspace.css';", $appCss);

        $this->assertStringContainsString('.ai-icon {', $sidebarCss);
        $this->assertStringContainsString('.ai-mobile-sidebar-close {', $sidebarCss);
        $this->assertMatchesRegularExpression(
            '/@media\s*\(min-width:\s*1025px\)\s*\{[^}]*\.ai-mobile-sidebar-close\s*\{[^}]*display:\s*none;/s',
            $sidebarCss
        );
    }
}
