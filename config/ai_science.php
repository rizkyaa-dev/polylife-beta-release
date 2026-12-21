<?php

return [
    'version' => 'science-tiers-1',

    // Tier 0: Pure-PHP deterministic expression & compound-unit evaluator (zero extra dependencies).
    'tier0' => [
        'enabled' => (bool) env('AI_SCIENCE_TIER0_ENABLED', false),
        'max_expression_length' => (int) env('AI_SCIENCE_TIER0_MAX_LENGTH', 512),
        'max_depth' => (int) env('AI_SCIENCE_TIER0_MAX_DEPTH', 24),
        'max_nodes' => (int) env('AI_SCIENCE_TIER0_MAX_NODES', 256),
        'max_factorial' => 170,
    ],

    // Tier 1: Optional lazy-loaded browser scientific runtime (Pyodide/NumPy/SciPy/SymPy/Pint).
    'tier1' => [
        'enabled' => (bool) env('AI_SCIENCE_TIER1_ENABLED', false),
        'engine' => (string) env('AI_SCIENCE_TIER1_ENGINE', 'pyodide'),
        'pyodide_index_url' => (string) env('AI_SCIENCE_PYODIDE_INDEX_URL', '/vendor/pyodide/'),
        'timeout_ms' => (int) env('AI_SCIENCE_TIER1_TIMEOUT_MS', 30000),
        'max_source_bytes' => (int) env('AI_SCIENCE_TIER1_MAX_SOURCE_BYTES', 24000),
        'max_input_bytes' => (int) env('AI_SCIENCE_TIER1_MAX_INPUT_BYTES', 16384),
        'max_output_bytes' => (int) env('AI_SCIENCE_TIER1_MAX_OUTPUT_BYTES', 65536),
    ],

    // Tier 2: Isolated server Python scientific sandbox (SymPy/NumPy/SciPy/Pint/CVXPY/statsmodels).
    'tier2' => [
        'enabled' => (bool) env('AI_SCIENCE_TIER2_ENABLED', false),
        'url' => (string) env('AI_SCIENCE_SANDBOX_URL', 'http://science-sandbox:8090'),
        'token' => env('AI_SCIENCE_SANDBOX_TOKEN'),
        'timeout_seconds' => (int) env('AI_SCIENCE_SANDBOX_TIMEOUT_SECONDS', 30),
        'connect_timeout_seconds' => (int) env('AI_SCIENCE_SANDBOX_CONNECT_TIMEOUT_SECONDS', 3),
        'retry_on_busy' => (bool) env('AI_SCIENCE_SANDBOX_RETRY_ON_BUSY', true),
        'busy_retry_delay_ms' => (int) env('AI_SCIENCE_SANDBOX_BUSY_RETRY_DELAY_MS', 350),
        'max_source_bytes' => (int) env('AI_SCIENCE_TIER2_MAX_SOURCE_BYTES', 32000),
        'max_input_bytes' => (int) env('AI_SCIENCE_TIER2_MAX_INPUT_BYTES', 65536),
        'max_output_bytes' => (int) env('AI_SCIENCE_TIER2_MAX_OUTPUT_BYTES', 131072),
        'verify_tls' => (bool) env('AI_SCIENCE_SANDBOX_VERIFY_TLS', true),
    ],

    'routing' => [
        'prefer_tier0' => true,
        'fallback_to_client_script' => true,
    ],
];
