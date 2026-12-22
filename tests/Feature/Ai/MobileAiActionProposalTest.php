<?php

namespace Tests\Feature\Ai;

use App\Http\Controllers\Api\AuthController;
use App\Models\AiActionProposal;
use App\Models\AiChatBranch;
use App\Models\AiChatMessage;
use App\Models\AiChatRun;
use App\Models\AiChatSession;
use App\Models\Catatan;
use App\Models\User;
use App\Services\Ai\ActionProposalExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileAiActionProposalTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_run_status_and_session_include_proposals_and_omit_stale_signatures(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;

        [$session, $assistant, $run, $proposal] = $this->seedProposalConversation($user, 'create_catatan', [
            'judul' => 'Materi Sistem Informasi',
            'isi' => 'Ringkasan bab 1',
            'tanggal' => now()->toDateString(),
            'show_preview' => true,
        ]);

        $this->withToken($token)
            ->getJson(route('api.v1.ai.runs.show', ['run' => $run->id]))
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('proposals.0.action_id', $proposal->action_id)
            ->assertJsonPath('proposals.0.status', 'pending')
            ->assertJsonPath('proposals.0.signature', $proposal->signature)
            ->assertJsonPath('proposals.0.summary', 'Catatan: Materi Sistem Informasi');

        $this->withToken($token)
            ->getJson(route('api.v1.ai.sessions.show', ['session' => $session->id]))
            ->assertOk()
            ->assertJsonPath('messages.1.proposals.0.action_id', $proposal->action_id)
            ->assertJsonPath('messages.1.proposals.0.status', 'pending')
            ->assertJsonPath('messages.1.proposals.0.signature', $proposal->signature);

        $this->withToken($token)
            ->postJson(route('api.v1.ai.action.confirm'), [
                'action_id' => $proposal->action_id,
                'signature' => 'invalid-signature',
            ])
            ->assertStatus(422);

        $this->withToken($token)
            ->postJson(route('api.v1.ai.action.confirm'), [
                'action_id' => $proposal->action_id,
                'signature' => $proposal->signature,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('action_id', $proposal->action_id)
            ->assertJsonPath('receipt.message', 'Catatan berhasil disimpan.')
            ->assertJsonPath('receipt.destination_label', 'Buka Catatan');

        $this->assertTrue(
            Catatan::query()->where('user_id', $user->id)->where('judul', 'Materi Sistem Informasi')->exists()
        );

        // After the short duplicate-write window expires, the DB status guard rejects replay with 422.
        $this->withToken($token)
            ->postJson(route('api.v1.ai.action.confirm'), [
                'action_id' => $proposal->action_id,
                'signature' => $proposal->signature,
            ])
            ->assertStatus(429);

        $this->travel(10)->seconds();

        $this->withToken($token)
            ->postJson(route('api.v1.ai.action.confirm'), [
                'action_id' => $proposal->action_id,
                'signature' => $proposal->signature,
            ])
            ->assertStatus(422);

        $sessionResponse = $this->withToken($token)
            ->getJson(route('api.v1.ai.sessions.show', ['session' => $session->id]))
            ->assertOk()
            ->assertJsonPath('messages.1.proposals.0.status', 'confirmed')
            ->assertJsonPath('messages.1.proposals.0.receipt.message', 'Catatan berhasil disimpan.')
            ->assertJsonPath('messages.1.proposals.0.receipt.destination_label', 'Buka Catatan')
            ->assertJsonMissingPath('messages.1.proposals.0.signature');

        $this->assertSame($assistant->content, $sessionResponse->json('messages.1.content'));
    }

    public function test_mobile_reject_and_expired_status_and_owner_isolation(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $ownerToken = $owner->createToken('mobile-owner', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;
        $otherToken = $other->createToken('mobile-other', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;

        [$session, , , $proposal] = $this->seedProposalConversation($owner, 'create_catatan', [
            'judul' => 'Catatan Rahasia',
            'isi' => 'Isi rahasia',
            'tanggal' => now()->toDateString(),
            'show_preview' => true,
        ]);

        $this->withToken($otherToken)
            ->postJson(route('api.v1.ai.action.reject'), [
                'action_id' => $proposal->action_id,
            ])
            ->assertStatus(422);

        $this->app['auth']->forgetGuards();

        $this->withToken($ownerToken)
            ->postJson(route('api.v1.ai.action.reject'), [
                'action_id' => $proposal->action_id,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('action_id', $proposal->action_id);

        $this->withToken($ownerToken)
            ->getJson(route('api.v1.ai.sessions.show', ['session' => $session->id]))
            ->assertOk()
            ->assertJsonPath('messages.1.proposals.0.status', 'rejected')
            ->assertJsonMissingPath('messages.1.proposals.0.signature');

        $this->assertFalse(
            Catatan::query()->where('user_id', $owner->id)->where('judul', 'Catatan Rahasia')->exists()
        );

        [$expiredSession, , , $expiredProposal] = $this->seedProposalConversation(
            $owner,
            'create_catatan',
            [
                'judul' => 'Catatan Lama',
                'isi' => 'Kedaluwarsa',
                'tanggal' => now()->toDateString(),
                'show_preview' => true,
            ],
            expiresAt: now()->subMinute()
        );

        $this->withToken($ownerToken)
            ->getJson(route('api.v1.ai.sessions.show', ['session' => $expiredSession->id]))
            ->assertOk()
            ->assertJsonPath('messages.1.proposals.0.action_id', $expiredProposal->action_id)
            ->assertJsonPath('messages.1.proposals.0.status', 'expired')
            ->assertJsonMissingPath('messages.1.proposals.0.signature');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: AiChatSession, 1: AiChatMessage, 2: AiChatRun, 3: AiActionProposal}
     */
    private function seedProposalConversation(
        User $user,
        string $toolName,
        array $payload,
        ?\Illuminate\Support\Carbon $expiresAt = null
    ): array {
        $actionId = 'act_'.Str::lower(Str::random(16));
        $expiresAt ??= now()->addMinutes(15);
        $canonical = ActionProposalExecutor::canonicalizePayload($payload);
        $signature = hash_hmac(
            'sha256',
            $actionId.'|'.$user->id.'|'.$toolName.'|'.json_encode($canonical),
            (string) config('app.key')
        );
        $summary = 'Catatan: '.($payload['judul'] ?? 'Tanpa judul');

        $session = AiChatSession::create([
            'user_id' => $user->id,
            'title' => 'Test Proposal',
        ]);
        $branch = AiChatBranch::create([
            'session_id' => $session->id,
            'label' => 'main',
        ]);
        $userMessage = AiChatMessage::create([
            'session_id' => $session->id,
            'branch_id' => $branch->id,
            'role' => 'user',
            'content' => 'Buatkan catatan',
            'status' => 'completed',
        ]);
        $proposalData = [
            'action_id' => $actionId,
            'tool_name' => $toolName,
            'summary' => $summary,
            'payload' => $payload,
            'signature' => $signature,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
        $assistant = AiChatMessage::create([
            'session_id' => $session->id,
            'branch_id' => $branch->id,
            'parent_message_id' => $userMessage->id,
            'role' => 'assistant',
            'content' => 'Saya siapkan usulan catatannya.',
            'status' => 'completed',
            'tool_calls_json' => [$proposalData],
        ]);
        $branch->update(['head_message_id' => $assistant->id]);
        $session->update(['active_branch_id' => $branch->id]);

        $run = AiChatRun::create([
            'session_id' => $session->id,
            'branch_id' => $branch->id,
            'user_message_id' => $userMessage->id,
            'assistant_message_id' => $assistant->id,
            'status' => 'completed',
            'request_id' => (string) Str::uuid(),
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $proposal = AiActionProposal::create([
            'action_id' => $actionId,
            'session_id' => $session->id,
            'user_id' => $user->id,
            'tool_name' => $toolName,
            'summary' => $summary,
            'payload_json' => $payload,
            'signature' => $signature,
            'status' => 'pending',
            'expires_at' => $expiresAt,
        ]);

        return [$session, $assistant, $run, $proposal];
    }
}
