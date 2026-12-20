<?php

return [
    'enabled' => (bool) env('AI_ECO_ENABLED', true),
    // Soft planning targets: exact task inputs and provider transcripts are never cut.
    'context_token_budget' => (int) env('AI_ECO_CONTEXT_TOKEN_BUDGET', 6000),
    'recent_turns' => (int) env('AI_ECO_RECENT_TURNS', 2),
    'memory_token_budget' => (int) env('AI_ECO_MEMORY_TOKEN_BUDGET', 1200),
    'retrieval_message_limit' => (int) env('AI_ECO_RETRIEVAL_MESSAGE_LIMIT', 1000),
    'root_thinking_effort' => env('AI_ECO_ROOT_THINKING_EFFORT', 'low'),
    'specialist_thinking_effort' => env('AI_ECO_SPECIALIST_THINKING_EFFORT', 'low'),
    'max_output_tokens' => (int) env('AI_ECO_MAX_OUTPUT_TOKENS', 8192),
];
