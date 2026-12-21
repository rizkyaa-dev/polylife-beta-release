<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
    ],

    'fcm' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
    ],

    'deepseek' => [
        'api_key' => env('DEEPSEEK_API_KEY'),
        'model' => env('DEEPSEEK_MODEL', 'deepseek-flash'),
        'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
    ],

    'ai_provider' => env('AI_PROVIDER', 'gemini'),
    'local_ai' => [
        'base_url' => env('AI_LOCAL_BASE_URL'),
        'model' => env('AI_LOCAL_MODEL'),
        'api_key' => env('AI_LOCAL_API_KEY'),
        'streaming' => (bool) env('AI_LOCAL_STREAMING', true),
        'default_base_urls' => [
            'lmstudio' => 'http://127.0.0.1:1234/v1',
            'vllm' => 'http://127.0.0.1:8000/v1',
            'ollama' => 'http://127.0.0.1:11434/v1',
        ],
    ],
    'ai_queue_connection' => env('AI_QUEUE_CONNECTION'),
    'ai_fast_queue' => env('AI_FAST_QUEUE', 'ai-fast'),
    'ai_heavy_queue' => env('AI_HEAVY_QUEUE', 'ai-heavy'),
    'ai_compute_queue' => env('AI_COMPUTE_QUEUE', 'ai-compute'),
    'ai_science_browser_enabled' => (bool) env('AI_SCIENCE_BROWSER_ENABLED', false),
    'ai_redispatch_after_seconds' => (int) env('AI_REDISPATCH_AFTER_SECONDS', 120),
    'ai_worker_start_timeout_seconds' => (int) env('AI_WORKER_START_TIMEOUT_SECONDS', 300),
    'ai_max_dispatch_attempts' => (int) env('AI_MAX_DISPATCH_ATTEMPTS', 3),
    'ai_rate_limit_per_minute' => (int) env('AI_RATE_LIMIT_PER_MINUTE', 8),
    'ai_max_active_runs_per_user' => (int) env('AI_MAX_ACTIVE_RUNS_PER_USER', 2),
    'ai_max_active_runs_global' => (int) env('AI_MAX_ACTIVE_RUNS_GLOBAL', 100),
    'ai_provider_max_concurrency' => (int) env('AI_PROVIDER_MAX_CONCURRENCY', 20),
    'ai_provider_retries' => (int) env('AI_PROVIDER_RETRIES', 1),
    'ai_circuit_failure_threshold' => (int) env('AI_CIRCUIT_FAILURE_THRESHOLD', 5),
    'ai_circuit_cooldown_seconds' => (int) env('AI_CIRCUIT_COOLDOWN_SECONDS', 30),
    'ai_provider_success_log_sample' => (float) env('AI_PROVIDER_SUCCESS_LOG_SAMPLE', 0.05),
    'ai_sensitive_data_retention_days' => (int) env('AI_SENSITIVE_DATA_RETENTION_DAYS', 30),
    'ai_context_token_budget' => (int) env('AI_CONTEXT_TOKEN_BUDGET', 24000),
    'ai_max_tool_calls_per_response' => (int) env('AI_MAX_TOOL_CALLS_PER_RESPONSE', 8),
    'ai_max_tool_calls_per_run' => (int) env('AI_MAX_TOOL_CALLS_PER_RUN', 16),
    'ai_coding_delegation_enabled' => (bool) env('AI_CODING_DELEGATION_ENABLED', false),
    'ai_coding_output_tokens' => (int) env('AI_CODING_OUTPUT_TOKENS', 16384),
    'ai_coding_thinking_effort_cap' => env('AI_CODING_THINKING_EFFORT_CAP', 'high'),
    'ai_science_syntax_node_binary' => env('AI_SCIENCE_SYNTAX_NODE_BINARY', 'node'),
    'ai_science_syntax_timeout_seconds' => (float) env('AI_SCIENCE_SYNTAX_TIMEOUT_SECONDS', 5.0),
    'ai_science_dynamic_enabled' => (bool) env('AI_SCIENCE_DYNAMIC_ENABLED', false),
    'ai_science_client_auto_execute' => (bool) env('AI_SCIENCE_CLIENT_AUTO_EXECUTE', true),
    'ai_science_capability_telemetry_enabled' => (bool) env('AI_SCIENCE_CAPABILITY_TELEMETRY_ENABLED', false),

    'midtrans' => [
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'signature_secret_key' => env('MIDTRANS_SIGNATURE_SECRET_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'merchant_id' => env('MIDTRANS_MERCHANT_ID'),
        'timeout_seconds' => max(3, (int) env('MIDTRANS_TIMEOUT_SECONDS', 15)),
    ],

];
