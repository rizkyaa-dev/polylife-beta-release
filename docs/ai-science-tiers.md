# Modular 3-Tier Scientific Computing (`science-tiers-1`)

The legacy PHP/JS registered kernel (`linear_system`, `integrate`, `ode_ivp`, `root_scalar`, `rc_linear`, `ScienceCacheScope`) has been removed and replaced with a modular 3-tier architecture. **All new tiers default to disabled (`false`).** The existing isolated `client_script` (QuickJS WASM / mobile QuickJS JNI) remains operational while new tiers are off.

## Tiers & Flags (`config/ai_science.php`)

| Tier | Default | Env Flag | Implementation | Trust Level |
| --- | --- | --- | --- | --- |
| **Tier 0** | `false` | `AI_SCIENCE_TIER0_ENABLED` | Pure-PHP bounded expression parser + compound SI/non-SI unit algebra (`app/Services/Ai/Science/Tier0/`) | `server_evaluated_expression` |
| **Tier 1** | `false` | `AI_SCIENCE_TIER1_ENABLED` | Lazy-loaded browser Pyodide Web Worker (`app/Services/Ai/Science/Tier1/`, `resources/js/ai/science/pyodide/`) | `client_reported_only` |
| **Tier 2** | `false` | `AI_SCIENCE_TIER2_ENABLED` | Isolated Python scientific sandbox HTTP service (`app/Services/Ai/Science/Tier2/`, `services/science-sandbox/`) | `server_sandbox_executed` |
| Fallback | existing | `AI_SCIENCE_BROWSER_ENABLED` + `AI_SCIENCE_DYNAMIC_ENABLED` | Isolated QuickJS `client_script` (web & mobile) | `client_reported_only` |

## Routing
`ScienceTierRouter` performs single-hop selection based on enabled flags and request shape (`expression` -> Tier 0, heavy/`python_code` -> Tier 2, Pyodide-capable browser -> Tier 1, otherwise `client_script` or `unsupported`). No tier silently executes arbitrary code on the Laravel host.

## Enabling Tier 2 Sandbox
See [services/science-sandbox/README.md](../services/science-sandbox/README.md) (`docker compose --profile science up -d --build science-sandbox`).
