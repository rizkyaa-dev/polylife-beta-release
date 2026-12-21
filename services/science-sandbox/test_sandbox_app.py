"""Regression, isolation, cache, singleflight, and backpressure tests for sandbox_app.py."""

from __future__ import annotations

import asyncio
import importlib
import os
import signal
import sys
import unittest
from unittest.mock import patch

os.environ["SANDBOX_TOKEN"] = "unit-test-secret-token"
os.environ["SANDBOX_MAX_CONCURRENCY"] = "2"
os.environ["SANDBOX_MAX_QUEUE"] = "4"
os.environ["SANDBOX_QUEUE_WAIT_SECONDS"] = "2.0"
os.environ["SANDBOX_CACHE_MAX_ENTRIES"] = "32"
os.environ["SANDBOX_CACHE_TTL_SECONDS"] = "60"

import sandbox_app  # noqa: E402
from fastapi import HTTPException, Response  # noqa: E402


class SandboxAppTest(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self) -> None:
        sandbox_app.runtime.cache.clear()
        sandbox_app.runtime.max_concurrency = 2
        sandbox_app.runtime.max_queue = 4
        sandbox_app.runtime.queue_wait_seconds = 2.0
        sandbox_app.runtime._sem = None

    async def test_health_does_not_import_heavy_libraries_into_parent(self) -> None:
        data = await sandbox_app.health()
        self.assertEqual(data["status"], "ok")
        self.assertEqual(data["backend_version"], sandbox_app.BACKEND_VERSION)
        self.assertIn("numpy", data["libraries"])
        self.assertIsNotNone(data["libraries"]["numpy"])
        self.assertNotIn("sympy", sys.modules)
        self.assertNotIn("statsmodels", sys.modules)
        self.assertNotIn("scipy", sys.modules)

    async def test_auth_required_on_execute_and_metrics(self) -> None:
        req = sandbox_app.ExecuteRequest(code="result = 1")
        with self.assertRaises(HTTPException) as ctx:
            await sandbox_app.execute(req, Response(), x_sandbox_token="wrong")
        self.assertEqual(ctx.exception.status_code, 401)

        with self.assertRaises(HTTPException) as mctx:
            await sandbox_app.metrics(x_sandbox_token=None)
        self.assertEqual(mctx.exception.status_code, 401)

    async def test_core_modes_unicode_and_secret_scrubbing(self) -> None:
        tok = sandbox_app.SANDBOX_TOKEN
        # compute(inputs) + unicode
        resp1 = Response()
        out1 = await sandbox_app.execute(
            sandbox_app.ExecuteRequest(
                code='def compute(inp): return {"values": {"label": "π≈3.14", "v": inp["a"] * 2}}',
                inputs={"a": 21},
            ),
            resp1,
            x_sandbox_token=tok,
            x_request_id="req-test-1",
        )
        self.assertEqual(out1["status"], "computed")
        self.assertEqual(out1["values"]["v"], 42)
        self.assertEqual(out1["values"]["label"], "π≈3.14")
        self.assertEqual(resp1.headers["X-Request-Id"], "req-test-1")

        # stdout fallback
        out2 = await sandbox_app.execute(
            sandbox_app.ExecuteRequest(code='print("KE=100.0 J")'),
            Response(),
            x_sandbox_token=tok,
        )
        self.assertEqual(out2["status"], "computed")
        self.assertEqual(out2["values"]["stdout"], "KE=100.0 J")

        # secret env scrubbed from child
        out3 = await sandbox_app.execute(
            sandbox_app.ExecuteRequest(
                code='import os; result = {"values": {"has_token": "SANDBOX_TOKEN" in os.environ}}'
            ),
            Response(),
            x_sandbox_token=tok,
        )
        self.assertEqual(out3["status"], "computed")
        self.assertFalse(out3["values"]["has_token"])

    async def test_zero_cross_request_state_contamination(self) -> None:
        tok = sandbox_app.SANDBOX_TOKEN
        # Attempt to poison math & numpy globals
        poison = await sandbox_app.execute(
            sandbox_app.ExecuteRequest(
                code=(
                    "import math\n"
                    "import numpy as np\n"
                    "math.pi = 999.0\n"
                    "np.sin = lambda x: 999.0\n"
                    'result = {"values": {"poisoned": math.pi}}\n'
                )
            ),
            Response(),
            x_sandbox_token=tok,
        )
        self.assertEqual(poison["status"], "computed")
        self.assertEqual(poison["values"]["poisoned"], 999.0)

        # Next request must observe clean math & numpy
        clean = await sandbox_app.execute(
            sandbox_app.ExecuteRequest(
                code='import math, numpy as np\nresult = {"values": {"pi_ok": round(math.pi, 4), "sin0": float(np.sin(0.0))}}'
            ),
            Response(),
            x_sandbox_token=tok,
        )
        self.assertEqual(clean["status"], "computed")
        self.assertAlmostEqual(clean["values"]["pi_ok"], 3.1416, places=4)
        self.assertEqual(clean["values"]["sin0"], 0.0)

    async def test_nondeterministic_code_bypasses_cache(self) -> None:
        tok = sandbox_app.SANDBOX_TOKEN
        code = 'import random; result = {"values": {"r": random.random()}}'
        r1 = Response()
        r2 = Response()
        o1 = await sandbox_app.execute(sandbox_app.ExecuteRequest(code=code), r1, x_sandbox_token=tok)
        o2 = await sandbox_app.execute(sandbox_app.ExecuteRequest(code=code), r2, x_sandbox_token=tok)
        self.assertEqual(r1.headers["X-Sandbox-Cache"], "bypass_nondeterministic")
        self.assertEqual(r2.headers["X-Sandbox-Cache"], "bypass_nondeterministic")
        self.assertNotEqual(o1["values"]["r"], o2["values"]["r"])

    async def test_deterministic_cache_hit_and_singleflight_coalescing(self) -> None:
        tok = sandbox_app.SANDBOX_TOKEN
        code = 'result = {"values": {"sum": sum(range(5000)), "k": inputs["k"]}}'
        req = sandbox_app.ExecuteRequest(code=code, inputs={"k": 77})

        responses = [Response() for _ in range(6)]
        outs = await asyncio.gather(
            *[sandbox_app.execute(req, resp, x_sandbox_token=tok) for resp in responses]
        )
        for out in outs:
            self.assertEqual(out["status"], "computed")
            self.assertEqual(out["values"]["k"], 77)
        caches = [r.headers["X-Sandbox-Cache"] for r in responses]
        self.assertEqual(caches.count("miss"), 1)
        self.assertGreaterEqual(caches.count("coalesced") + caches.count("hit"), 5)

        # Follow-up should be an immediate cache hit
        resp_hit = Response()
        out_hit = await sandbox_app.execute(req, resp_hit, x_sandbox_token=tok)
        self.assertEqual(out_hit["values"]["k"], 77)
        self.assertEqual(resp_hit.headers["X-Sandbox-Cache"], "hit")
        self.assertEqual(resp_hit.headers["X-Sandbox-Engine"], "cache")

    async def test_bounded_concurrency_rejects_excess_burst_with_429(self) -> None:
        tok = sandbox_app.SANDBOX_TOKEN
        sandbox_app.runtime.max_concurrency = 1
        sandbox_app.runtime.max_queue = 1
        sandbox_app.runtime.queue_wait_seconds = 0.25
        sandbox_app.runtime._sem = None

        async def run_one(idx: int) -> tuple[int, str]:
            # Nondeterministic (time.sleep) so each hits execution without coalescing
            req = sandbox_app.ExecuteRequest(
                code=f'import time; time.sleep(0.8); result = {{"values": {{"i": {idx}}}}}',
                timeout_seconds=5,
            )
            try:
                out = await sandbox_app.execute(req, Response(), x_sandbox_token=tok)
                return (200, out["status"])
            except HTTPException as exc:
                return (exc.status_code, str(exc.headers.get("Retry-After", "")))

        results = await asyncio.gather(*[run_one(i) for i in range(5)])
        codes = [r[0] for r in results]
        self.assertIn(429, codes)
        self.assertIn(200, codes)

    async def test_cache_hit_skips_ast_parse_and_sigxcpu_maps_to_timeout(self) -> None:
        tok = sandbox_app.SANDBOX_TOKEN
        req = sandbox_app.ExecuteRequest(code='result = {"values": {"v": 123}}')
        first = await sandbox_app.execute(req, Response(), x_sandbox_token=tok)
        self.assertEqual(first["values"]["v"], 123)

        resp = Response()
        with patch.object(sandbox_app, "_is_cacheable_code", side_effect=AssertionError("AST check should be skipped on cache hit")):
            second = await sandbox_app.execute(req, resp, x_sandbox_token=tok)
        self.assertEqual(second["values"]["v"], 123)
        self.assertEqual(resp.headers["X-Sandbox-Cache"], "hit")

        sigxcpu = getattr(signal, "SIGXCPU", None)
        if sigxcpu is not None:
            parsed = sandbox_app._parse_worker_output("", -sigxcpu, "", 2000)
            self.assertEqual(parsed["status"], "timeout")
            self.assertIn("CPU time limit", parsed["error"])

    async def test_metrics_snapshot_is_low_cardinality(self) -> None:
        tok = sandbox_app.SANDBOX_TOKEN
        snap = await sandbox_app.metrics(x_sandbox_token=tok)
        self.assertIn("requests_total", snap)
        self.assertIn("cache_outcomes_total", snap)
        self.assertIn("engine_dispatches_total", snap)
        self.assertIn("duration_ms_histogram", snap)
        self.assertIn("gauges", snap)


if __name__ == "__main__":
    unittest.main()
