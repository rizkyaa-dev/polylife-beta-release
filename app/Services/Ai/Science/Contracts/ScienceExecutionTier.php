<?php

namespace App\Services\Ai\Science\Contracts;

enum ScienceExecutionTier: string
{
    case Tier0Expression = 'tier0_expression';
    case Tier1Pyodide = 'tier1_pyodide';
    case Tier2Sandbox = 'tier2_sandbox';
    case ClientScript = 'client_script';
    case Unsupported = 'unsupported';
}
