<?php

namespace Tests\Feature\Ai;

use App\Http\Controllers\Api\AuthController;
use App\Models\AiChatMessage;
use App\Models\AiChatSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiChatSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_rename_an_owned_chat_session(): void
    {
        $user = $this->activeUser();
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Judul lama']);

        $this->actingAs($user)
            ->patchJson(route('ai.sessions.update', $session), ['title' => '  Judul baru  '])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('session.title', 'Judul baru');

        $this->assertDatabaseHas('ai_chat_sessions', [
            'id' => $session->id,
            'user_id' => $user->id,
            'title' => 'Judul baru',
        ]);
    }

    public function test_blank_chat_session_title_is_rejected_without_changing_data(): void
    {
        $user = $this->activeUser();
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Tetap sama']);

        $this->actingAs($user)
            ->patchJson(route('ai.sessions.update', $session), ['title' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title');

        $this->assertDatabaseHas('ai_chat_sessions', [
            'id' => $session->id,
            'title' => 'Tetap sama',
        ]);
    }

    public function test_user_cannot_rename_or_delete_another_users_chat_session(): void
    {
        $owner = $this->activeUser();
        $intruder = $this->activeUser();
        $session = AiChatSession::create(['user_id' => $owner->id, 'title' => 'Percakapan privat']);

        $this->actingAs($intruder)
            ->patchJson(route('ai.sessions.update', $session), ['title' => 'Diambil alih'])
            ->assertNotFound();
        $this->actingAs($intruder)
            ->deleteJson(route('ai.sessions.destroy', $session))
            ->assertNotFound();

        $this->assertDatabaseHas('ai_chat_sessions', [
            'id' => $session->id,
            'user_id' => $owner->id,
            'title' => 'Percakapan privat',
        ]);
    }

    public function test_user_can_delete_an_owned_chat_session_and_its_messages(): void
    {
        $user = $this->activeUser();
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Akan dihapus']);
        $message = AiChatMessage::create([
            'session_id' => $session->id,
            'role' => 'user',
            'content' => 'Isi percakapan',
        ]);

        $this->actingAs($user)
            ->deleteJson(route('ai.sessions.destroy', $session))
            ->assertOk()
            ->assertJson([
                'status' => 'success',
                'session_id' => $session->id,
            ]);

        $this->assertDatabaseMissing('ai_chat_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('ai_chat_messages', ['id' => $message->id]);
    }

    public function test_mobile_can_delete_only_the_signed_in_users_chat_session(): void
    {
        $user = $this->activeUser();
        $otherUser = $this->activeUser();
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Riwayat saya']);
        $otherSession = AiChatSession::create(['user_id' => $otherUser->id, 'title' => 'Riwayat akun lain']);
        $message = AiChatMessage::create([
            'session_id' => $session->id,
            'role' => 'user',
            'content' => 'Isi percakapan',
        ]);
        $url = route('api.v1.ai.sessions.destroy', $session);

        $this->deleteJson($url)->assertUnauthorized();
        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;
        $this->withToken($token)
            ->deleteJson(route('api.v1.ai.sessions.destroy', $otherSession))
            ->assertNotFound();

        $this->deleteJson($url)->assertOk()
            ->assertJsonPath('session_id', $session->id);
        $this->getJson(route('api.v1.ai.sessions.show', $session))->assertNotFound();
        $this->assertDatabaseMissing('ai_chat_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('ai_chat_messages', ['id' => $message->id]);
        $this->assertDatabaseHas('ai_chat_sessions', ['id' => $otherSession->id]);
    }

    public function test_user_cannot_delete_chat_session_while_a_run_is_active_on_web_or_mobile(): void
    {
        $user = $this->activeUser();
        $turn = app(\App\Services\Ai\AiConversationBranchService::class)->beginTurn($user, 'Sedang berjalan');
        $session = $turn['session'];
        $run = $turn['run'];
        $run->update([
            'heartbeat_at' => now(),
            'lease_expires_at' => now()->addMinutes(5),
        ]);

        $this->actingAs($user)
            ->deleteJson(route('ai.sessions.destroy', $session))
            ->assertStatus(409)
            ->assertJsonPath('status', 'error');

        $this->app['auth']->forgetGuards();
        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;
        $this->withToken($token)
            ->deleteJson(route('api.v1.ai.sessions.destroy', $session))
            ->assertStatus(409)
            ->assertJsonPath('status', 'error');

        $this->assertDatabaseHas('ai_chat_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('ai_chat_runs', ['id' => $run->id, 'status' => 'running']);

        // Once the run lease expires, recovery marks it failed and allows deletion.
        $run->update(['lease_expires_at' => now()->subMinute()]);
        $this->travel(5)->seconds();

        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->actingAs($user)
            ->deleteJson(route('ai.sessions.destroy', $session))
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseMissing('ai_chat_sessions', ['id' => $session->id]);
    }

    private function activeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'account_status' => 'active',
        ]);
    }
}
