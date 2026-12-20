# PolyLife Science Sandbox (Tier 2)

Isolated Python scientific computing service supporting:
`NumPy`, `SciPy`, `SymPy`, `Pint`, `CVXPY`, `pandas`, `statsmodels`, `mpmath`, `matplotlib` (headless `Agg`), and `networkx`.

This service is **disabled by default** (`profiles: ["science"]` in `docker-compose.yml` and `AI_SCIENCE_TIER2_ENABLED=false` in Laravel).

## Security model
- Runs in a dedicated container with non-root user (`sandbox`).
- Every execution spawns a fresh isolated subprocess (`python -I`) with scrubbed environment variables and `resource.setrlimit` caps.
-Recommended production flags:
  - Internal isolated Docker network (`internal: true`, no outbound internet).
  - `read_only: true` root filesystem with bounded `tmpfs` `/tmp`.
  - `cap_drop: [ALL]` and `security_opt: [no-new-privileges:true]`.
  - Strong `SANDBOX_TOKEN` matched with `AI_SCIENCE_SANDBOX_TOKEN`.
  - Optional gVisor runtime (`--runtime=runsc`) for stronger kernel isolation.

## Enable locally
```bash
docker compose --profile science up -d --build science-sandbox
```
Then set in `.env`:
```dotenv
AI_SCIENCE_TIER2_ENABLED=true
AI_SCIENCE_SANDBOX_URL=http://science-sandbox:8090
AI_SCIENCE_SANDBOX_TOKEN=<shared-random-secret>
```
