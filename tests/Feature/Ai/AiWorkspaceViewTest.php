<?php

namespace Tests\Feature\Ai;

use App\Models\AiActionProposal;
use App\Models\AiChatRun;
use App\Models\AiChatSession;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\Enums\ThinkingEffort;
use DOMDocument;
use DOMElement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiWorkspaceViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_composer_and_edit_template_share_the_message_character_limit(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $response = $this->actingAs($user)->get(route('ai.workspace', ['new' => 1]));

        $response->assertOk()->assertSee('maxlength="8000"', false)->assertDontSee('maxlength="2000"', false);
        $this->assertGreaterThanOrEqual(2, substr_count($response->getContent(), 'maxlength="8000"'));
    }

    public function test_science_tier1_flag_defaults_to_false_and_reflects_config(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        config(['ai_science.tier1.enabled' => false]);
        $this->actingAs($user)->get(route('ai.workspace', ['new' => 1]))
            ->assertOk()
            ->assertSee('data-science-tier1-enabled="false"', false)
            ->assertDontSee('data-science-cache-scope', false)
            ->assertDontSee('data-science-kernel-enabled', false);

        config(['ai_science.tier1.enabled' => true]);
        $this->get(route('ai.workspace', ['new' => 1]))
            ->assertOk()
            ->assertSee('data-science-tier1-enabled="true"', false);
    }

    public function test_ai_mode_uses_chat_navigation_and_workspace_mode_keeps_workspace_navigation(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $this->actingAs($user)->get(route('ai.workspace', ['new' => 1]))
            ->assertOk()
            ->assertSee('aria-label="Mode AI"', false)
            ->assertSee('aria-label="Percakapan AI"', false)
            ->assertDontSee('aria-label="Menu workspace"', false)
            ->assertSee('data-ai-input', false);

        $this->get(route('workspace.home'))
            ->assertOk()
            ->assertSee('aria-label="Mode AI"', false)
            ->assertSee('aria-label="Menu workspace"', false)
            ->assertDontSee('aria-label="Percakapan AI"', false);
    }

    public function test_returning_to_ai_mode_opens_a_fresh_composer_without_creating_a_session(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Percakapan yang tersimpan']);
        $session->messages()->create([
            'role' => 'assistant', 'content' => 'Jawaban dari percakapan sebelumnya', 'status' => 'completed',
        ]);
        $sessionUrl = route('ai.workspace', ['session' => $session->id]);

        $this->actingAs($user)->get($sessionUrl)
            ->assertOk()->assertSee('Jawaban dari percakapan sebelumnya');
        $workspace = $this->get(route('workspace.home'))->assertOk();
        $this->assertSame(1, preg_match('/<a[^>]+href="([^"]+)"[^>]+aria-label="Mode AI"/', $workspace->getContent(), $matches));

        $this->get(html_entity_decode($matches[1], ENT_QUOTES))
            ->assertOk()
            ->assertViewHas('currentSession', fn ($current) => $current === null)
            ->assertViewHas('activeRun', fn ($run) => $run === null)
            ->assertSee('Apa yang ingin kamu bereskan?')
            ->assertSee('Percakapan yang tersimpan')
            ->assertDontSee('Jawaban dari percakapan sebelumnya');
        $this->get(route('ai.workspace', ['new' => 1]))
            ->assertOk()->assertViewHas('currentSession', fn ($current) => $current === null);

        $this->assertDatabaseCount('ai_chat_sessions', 1);
        $this->assertDatabaseCount('ai_chat_messages', 1);
        $this->assertDatabaseCount('ai_chat_branches', 0);
        $this->assertDatabaseCount('user_ai_assistants', 0);

        $this->get($sessionUrl)
            ->assertOk()
            ->assertViewHas('currentSession', fn ($current) => $current?->id === $session->id)
            ->assertSee('Jawaban dari percakapan sebelumnya');
    }

    public function test_deepseek_workspace_shows_accessible_thinking_control_with_saved_effort(): void
    {
        config(['services.ai_provider' => 'deepseek']);
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        UserAiAssistant::create([
            'user_id' => $user->id,
            'assistant_name' => 'PolyBot',
            'personality_tone' => 'friendly_peer',
            'thinking_effort' => ThinkingEffort::Low,
        ]);

        $response = $this->actingAs($user)->get(route('ai.workspace', ['new' => 1]));

        $response->assertOk()
            ->assertSee('data-ai-thinking', false)
            ->assertSee('Atur tingkat thinking, saat ini Low')
            ->assertSee('data-ai-thinking-option', false)
            ->assertSee('value="low" data-ai-thinking-option checked', false)
            ->assertSeeInOrder(['class="ai-composer-send"', 'data-ai-thinking', 'data-ai-send'], false)
            ->assertSee('id="ai-input-hint" class="sr-only"', false)
            ->assertSee(route('ai.settings.thinking.update'), false);
    }

    public function test_history_displays_latest_messages_in_order_and_excludes_failed_messages(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Riwayat panjang']);
        for ($i = 0; $i < 102; $i++) {
            $session->messages()->create([
                'role' => 'user', 'content' => 'Pesan urutan '.$i.' selesai', 'status' => 'completed',
                'created_at' => now()->subMinutes(102 - $i),
            ]);
        }
        $session->messages()->create(['role' => 'user', 'content' => 'Pesan gagal tersembunyi', 'status' => 'failed']);

        $this->actingAs($user)->get(route('ai.workspace', ['session' => $session->id]))
            ->assertOk()
            ->assertDontSee('Pesan urutan 0 selesai')
            ->assertDontSee('Pesan urutan 1 selesai')
            ->assertDontSee('Pesan gagal tersembunyi')
            ->assertSeeInOrder(['Pesan urutan 2 selesai', 'Pesan urutan 101 selesai']);
    }

    public function test_history_items_expose_keyboard_accessible_session_actions(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Rencana semester']);

        $this->actingAs($user)->get(route('ai.workspace', ['session' => $session->id]))
            ->assertOk()
            ->assertSee('data-ai-history-menu-trigger', false)
            ->assertSee('aria-label="Opsi untuk Rencana semester"', false)
            ->assertSee('data-ai-history-action="rename"', false)
            ->assertSee('data-ai-history-action="delete"', false);
    }

    public function test_confirmed_proposal_keeps_its_persisted_status_on_reload(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Proposal tersimpan']);
        $proposal = AiActionProposal::create([
            'user_id' => $user->id, 'session_id' => $session->id, 'action_id' => 'act_view_test',
            'tool_name' => 'create_todolist', 'summary' => 'Baca materi', 'payload_json' => ['nama_item' => 'Baca materi'],
            'signature' => str_repeat('a', 64), 'status' => 'confirmed', 'expires_at' => now()->addMinutes(15),
        ]);
        $session->messages()->create([
            'role' => 'assistant', 'content' => 'Usulan siap.',
            'tool_calls_json' => [['action_id' => $proposal->action_id, 'signature' => $proposal->signature,
                'summary' => $proposal->summary, 'expires_at' => $proposal->expires_at->toIso8601String()]],
        ]);
        $response = $this->actingAs($user)->get(route('ai.workspace', ['session' => $session->id]))
            ->assertOk()
            ->assertSee('data-status="confirmed"', false)
            ->assertSee('Sudah disimpan')
            ->assertSee('Item to-do berhasil disimpan.')
            ->assertSee('Buka To-Do')
            ->assertSee('data-action-acknowledgements', false);
        $this->assertMatchesRegularExpression('/data-proposal-actions\s+hidden/', $response->getContent());
    }

    public function test_assistant_markdown_is_rendered_safely_when_history_is_loaded(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Markdown']);
        $session->messages()->create([
            'role' => 'assistant',
            'content' => '**Jadwal aman** <script>alert("xss")</script>',
            'status' => 'completed',
        ]);

        $this->actingAs($user)->get(route('ai.workspace', ['session' => $session->id]))
            ->assertOk()
            ->assertSee('<strong>Jadwal aman</strong>', false)
            ->assertDontSee('alert("xss")', false);
    }

    public function test_loaded_user_message_does_not_preserve_blade_indentation_as_bubble_whitespace(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Pesan ringkas']);
        $session->messages()->create([
            'role' => 'user',
            'content' => 'Apa jadwal saya?',
            'status' => 'completed',
        ]);

        $this->actingAs($user)->get(route('ai.workspace', ['session' => $session->id]))
            ->assertOk()
            ->assertSee('<div class="ai-message-text" data-message-text>Apa jadwal saya?</div>', false);
    }

    public function test_code_artifact_is_rendered_in_history_with_a_sandboxed_html_preview(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Kode HTML']);
        $session->messages()->create([
            'role' => 'assistant',
            'content' => "```html\n<!doctype html><title>Demo</title><h1>Aman</h1>\n```",
            'status' => 'completed',
        ]);

        $this->actingAs($user)->get(route('ai.workspace', ['session' => $session->id]))
            ->assertOk()
            ->assertSee('data-code-artifact', false)
            ->assertSee('data-code-copy', false)
            ->assertSee('data-code-download', false)
            ->assertSee('data-code-run', false)
            ->assertSee('data-code-preview', false)
            ->assertSee('data-code-preview-shell-url="'.route('ai.code-preview').'"', false)
            ->assertSee('sandbox="allow-scripts"', false)
            ->assertDontSee('allow-same-origin', false)
            ->assertDontSee('<h1>Aman</h1>', false);
    }

    public function test_code_preview_shell_uses_isolated_cdn_csp_without_weakening_parent_workspace(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);

        $parentResponse = $this->actingAs($user)->get(route('ai.workspace'))->assertOk();
        $parentCsp = (string) $parentResponse->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('https://unpkg.com', $parentCsp);
        $this->assertStringNotContainsString('https://cdn.jsdelivr.net', $parentCsp);

        $shellResponse = $this->get(route('ai.code-preview'))
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertSee('polylife:preview-ready', false)
            ->assertSee('polylife:preview-render', false);

        $previewCsp = (string) $shellResponse->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $previewCsp);
        $this->assertStringContainsString("connect-src 'none'", $previewCsp);
        $this->assertStringContainsString('img-src data: blob:', $previewCsp);
        $this->assertStringContainsString("frame-src 'none'", $previewCsp);
        $this->assertStringContainsString("object-src 'none'", $previewCsp);
        $this->assertStringContainsString("form-action 'none'", $previewCsp);
        $this->assertStringContainsString("base-uri 'none'", $previewCsp);
        $this->assertStringContainsString("frame-ancestors 'self'", $previewCsp);
        $this->assertStringContainsString('https://unpkg.com', $previewCsp);
        $this->assertStringContainsString('https://cdn.jsdelivr.net', $previewCsp);
        $this->assertStringContainsString('https://cdnjs.cloudflare.com', $previewCsp);
        $this->assertStringContainsString('https://esm.sh', $previewCsp);
        $this->assertStringNotContainsString("'unsafe-eval'", $previewCsp);
        $this->assertStringNotContainsString('polyfill.io', $previewCsp);
        $this->assertStringNotContainsString('raw.githubusercontent.com', $previewCsp);
    }

    public function test_workspace_resumes_an_active_run_with_inline_thinking_state(): void
    {
        config(['services.ai_provider' => 'deepseek', 'ai_subscription.enforced' => false]);

        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Masih berpikir']);
        $branch = $session->branches()->create();
        $session->update(['active_branch_id' => $branch->id]);
        $message = $session->messages()->create([
            'branch_id' => $branch->id,
            'role' => 'user',
            'content' => 'Besok ngapain ya?',
            'status' => 'pending',
        ]);
        $branch->update(['head_message_id' => $message->id]);
        $run = AiChatRun::create([
            'session_id' => $session->id,
            'branch_id' => $branch->id,
            'user_message_id' => $message->id,
            'status' => 'running',
            'started_at' => now(),
            'lease_expires_at' => now()->addMinutes(5),
        ]);

        $response = $this->actingAs($user)->get(route('ai.workspace', ['session' => $session->id]))
            ->assertOk()
            ->assertSee('data-ai-response-mode="default"', false)
            ->assertSee('value="0" aria-valuetext="Default" data-ai-mode-slider', false)
            ->assertSee('data-active-run-id="'.$run->id.'"', false)
            ->assertSee('Besok ngapain ya?')
            ->assertSee('data-ai-thinking-indicator', false)
            ->assertSee('Memproses permintaan')
            ->assertDontSee('data-ai-thinking-copy>Thinking', false)
            ->assertSee('data-ai-tool-icon-template', false)
            ->assertSee('data-ai-effort-slider', false)
            ->assertSee('data-ai-stop-icon', false)
            ->assertDontSee('sedang menyiapkan jawaban');

        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);

        foreach (['ai-effort-slider', 'ai-settings-effort-slider'] as $sliderId) {
            $slider = $document->getElementById($sliderId);
            $this->assertInstanceOf(DOMElement::class, $slider);
            foreach (['type' => 'range', 'min' => '0', 'max' => '3', 'step' => '1', 'data-effort-stops' => '4'] as $name => $value) {
                $this->assertSame($value, $slider->getAttribute($name), "$sliderId: $name");
            }
        }
    }
}
