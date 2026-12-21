"""Isolated Python scientific computing sandbox service (Tier 2).

Runs user/LLM-generated scientific code inside a scrubbed child subprocess
with CPU/memory resource limits and strict JSON envelope validation.
Never executes untrusted code in the FastAPI parent process.
"""

from __future__ import annotations

import base64
import hmac
import importlib
import io
import json
import os
import subprocess
import sys
import tempfile
import time
from typing import Any

from fastapi import FastAPI, Header, HTTPException
from pydantic import BaseModel, Field

BACKEND_VERSION = "python-sandbox-1"
MAX_SOURCE_BYTES = int(os.getenv("SANDBOX_MAX_SOURCE_BYTES", "32000"))
MAX_INPUT_BYTES = int(os.getenv("SANDBOX_MAX_INPUT_BYTES", "65536"))
MAX_OUTPUT_BYTES = int(os.getenv("SANDBOX_MAX_OUTPUT_BYTES", "131072"))
MAX_TIMEOUT_SECONDS = int(os.getenv("SANDBOX_MAX_TIMEOUT_SECONDS", "30"))
MEMORY_LIMIT_MB = int(os.getenv("SANDBOX_MEMORY_LIMIT_MB", "512"))
SANDBOX_TOKEN = os.getenv("SANDBOX_TOKEN", "")

OPTIONAL_LIBRARIES = [
    "numpy",
    "scipy",
    "sympy",
    "pint",
    "cvxpy",
    "pandas",
    "statsmodels",
    "mpmath",
    "matplotlib",
    "networkx",
]

WORKER_BOOTSTRAP = r'''
import ast
import base64
import contextlib
import io
import json
import math
import os
import sys

try:
    import resource
except ImportError:
    resource = None

def _apply_limits(timeout_s: int, memory_mb: int) -> None:
    if resource is None:
        return
    try:
        resource.setrlimit(resource.RLIMIT_CPU, (timeout_s, timeout_s + 1))
    except (ValueError, OSError):
        pass
    mem_bytes = memory_mb * 1024 * 1024
    try:
        resource.setrlimit(resource.RLIMIT_AS, (mem_bytes, mem_bytes))
    except (ValueError, OSError):
        pass
    try:
        resource.setrlimit(resource.RLIMIT_NOFILE, (64, 64))
    except (ValueError, OSError):
        pass

def _sanitize_value(value):
    if value is None or isinstance(value, (bool, int, str)):
        return value
    if isinstance(value, float):
        if not math.isfinite(value):
            raise ValueError("Non-finite float in output.")
        return value
    if isinstance(value, complex):
        return {"real": _sanitize_value(value.real), "imag": _sanitize_value(value.imag)}
    if hasattr(value, "item"):
        return _sanitize_value(value.item())
    if hasattr(value, "tolist"):
        return _sanitize_value(value.tolist())
    if isinstance(value, (list, tuple)):
        return [_sanitize_value(v) for v in value]
    if isinstance(value, dict):
        return {str(k): _sanitize_value(v) for k, v in value.items()}
    return str(value)

_SCIENCE_IMPORTS = (
    ("numpy", ("np",)),
    ("scipy", ("scipy",)),
    ("sympy", ("sp", "sympy")),
    ("pint", ("pint", "ureg")),
    ("cvxpy", ("cp",)),
    ("pandas", ("pd",)),
    ("statsmodels.api", ("sm",)),
    ("mpmath", ("mp",)),
    ("networkx", ("nx",)),
)
_DYNAMIC_SCOPE_NAMES = frozenset({"eval", "exec", "globals", "locals", "vars"})

def _referenced_names(code: str) -> set[str] | None:
    try:
        tree = ast.parse(code)
    except SyntaxError:
        return None
    names = {node.id for node in ast.walk(tree) if isinstance(node, ast.Name)}
    if names & _DYNAMIC_SCOPE_NAMES:
        return {alias for _, aliases in _SCIENCE_IMPORTS for alias in aliases}
    return names

def _build_namespace(inputs: dict, code: str) -> dict:
    ns: dict = {"inputs": inputs, "math": math}
    needed = _referenced_names(code)
    if needed is None:
        return ns
    for mod_name, aliases in _SCIENCE_IMPORTS:
        if not any(alias in needed for alias in aliases):
            continue
        try:
            mod = __import__(mod_name, fromlist=["*"])
        except Exception:
            continue
        primary = aliases[0]
        ns[primary] = mod
        if primary == "sp" and "sympy" in needed:
            ns["sympy"] = mod
        elif primary == "pint" and "ureg" in needed:
            ns["ureg"] = mod.UnitRegistry()
    return ns

def main() -> None:
    payload = json.loads(sys.stdin.read())
    _apply_limits(int(payload["timeout_seconds"]), int(payload["memory_mb"]))

    stdout_buf = io.StringIO()
    stderr_buf = io.StringIO()
    ns = _build_namespace(payload["inputs"], payload["code"])

    if payload.get("generate_plots"):
        os.environ.setdefault("MPLBACKEND", "Agg")

    artifacts = []
    try:
        with contextlib.redirect_stdout(stdout_buf), contextlib.redirect_stderr(stderr_buf):
            exec(compile(payload["code"], "<polylife_sandbox>", "exec"), ns, ns)
            if "compute" in ns and callable(ns["compute"]):
                raw = ns["compute"](payload["inputs"])
                used_stdout_fallback = False
            elif "result" in ns:
                raw = ns["result"]
                used_stdout_fallback = False
            elif stdout_buf.getvalue().strip():
                raw = None
                used_stdout_fallback = True
            else:
                raise ValueError("Code must define compute(inputs) or assign result.")

            if payload.get("generate_plots") and "matplotlib.pyplot" in sys.modules:
                plt = sys.modules["matplotlib.pyplot"]
                for idx, fig_num in enumerate(plt.get_fignums()[:4]):
                    fig = plt.figure(fig_num)
                    buf = io.BytesIO()
                    fig.savefig(buf, format="png", dpi=110, bbox_inches="tight")
                    raw_bytes = buf.getvalue()
                    if len(raw_bytes) <= 48000:
                        artifacts.append({
                            "type": "image/png",
                            "name": f"plot_{idx + 1}.png",
                            "base64": base64.b64encode(raw_bytes).decode("ascii"),
                        })
                plt.close("all")

        if used_stdout_fallback:
            values = {"stdout": stdout_buf.getvalue().strip()[:16000]}
            units = {}
            checks = [{"name": "stdout_fallback", "passed": True, "residual": 0.0}]
        elif isinstance(raw, dict) and "values" in raw:
            values = _sanitize_value(raw.get("values", {}))
            units = _sanitize_value(raw.get("units", {}))
            checks = _sanitize_value(raw.get("checks", []))
        else:
            values = _sanitize_value(raw if isinstance(raw, dict) else {"value": raw})
            units = {}
            checks = [{"name": "sandbox_execution", "passed": True, "residual": 0.0}]

        out = {
            "status": "computed",
            "values": values if isinstance(values, dict) else {"value": values},
            "units": units if isinstance(units, dict) else {},
            "checks": checks if isinstance(checks, list) else [],
            "artifacts": artifacts,
            "stdout": stdout_buf.getvalue()[:16000],
            "stderr": stderr_buf.getvalue()[:16000],
        }
    except Exception as exc:
        out = {
            "status": "error",
            "error": f"{type(exc).__name__}: {exc}"[:1900],
            "stdout": stdout_buf.getvalue()[:16000],
            "stderr": stderr_buf.getvalue()[:16000],
        }

    sys.stdout.write(json.dumps(out, allow_nan=False))

if __name__ == "__main__":
    main()
'''

app = FastAPI(title="PolyLife Science Sandbox", version=BACKEND_VERSION)


class ExecuteRequest(BaseModel):
    version: str = Field(default=BACKEND_VERSION)
    code: str = Field(min_length=1)
    inputs: dict[str, Any] = Field(default_factory=dict)
    timeout_seconds: int = Field(default=MAX_TIMEOUT_SECONDS, ge=1, le=MAX_TIMEOUT_SECONDS)
    generate_plots: bool = Field(default=False)


def _verify_token(x_sandbox_token: str | None) -> None:
    if not SANDBOX_TOKEN:
        return
    if not x_sandbox_token or not hmac.compare_digest(x_sandbox_token, SANDBOX_TOKEN):
        raise HTTPException(status_code=401, detail="Invalid sandbox token.")


@app.get("/health")
def health() -> dict[str, Any]:
    versions: dict[str, str | None] = {}
    for pkg in OPTIONAL_LIBRARIES:
        try:
            mod = importlib.import_module(pkg)
            versions[pkg] = getattr(mod, "__version__", "installed")
        except Exception:
            versions[pkg] = None

    return {
        "status": "ok",
        "backend_version": BACKEND_VERSION,
        "python": sys.version.split()[0],
        "libraries": versions,
    }


@app.post("/execute")
def execute(
    request: ExecuteRequest,
    x_sandbox_token: str | None = Header(default=None),
) -> dict[str, Any]:
    _verify_token(x_sandbox_token)

    if len(request.code.encode("utf-8")) > MAX_SOURCE_BYTES:
        raise HTTPException(status_code=413, detail="Code exceeds byte limit.")
    if len(json.dumps(request.inputs).encode("utf-8")) > MAX_INPUT_BYTES:
        raise HTTPException(status_code=413, detail="Inputs exceed byte limit.")

    timeout_s = min(request.timeout_seconds, MAX_TIMEOUT_SECONDS)
    started = time.monotonic()

    worker_payload = json.dumps(
        {
            "code": request.code,
            "inputs": request.inputs,
            "timeout_seconds": timeout_s,
            "memory_mb": MEMORY_LIMIT_MB,
            "generate_plots": request.generate_plots,
        }
    )

    scrubbed_env = {
        "PATH": os.environ.get("PATH", "/usr/bin:/bin"),
        "MPLBACKEND": "Agg",
        "MPLCONFIGDIR": "/tmp/matplotlib",
        "OPENBLAS_NUM_THREADS": "1",
        "OMP_NUM_THREADS": "1",
        "MKL_NUM_THREADS": "1",
    }
    if os.name == "nt" and "SYSTEMROOT" in os.environ:
        scrubbed_env["SYSTEMROOT"] = os.environ["SYSTEMROOT"]

    with tempfile.TemporaryDirectory(prefix="polylife_sci_") as cwd:
        try:
            proc = subprocess.run(
                [sys.executable, "-I", "-c", WORKER_BOOTSTRAP],
                input=worker_payload,
                text=True,
                capture_output=True,
                timeout=timeout_s + 2,
                cwd=cwd,
                env=scrubbed_env,
                check=False,
            )
        except subprocess.TimeoutExpired:
            return {
                "status": "timeout",
                "error": f"Execution exceeded {timeout_s}s limit.",
                "duration_ms": int((time.monotonic() - started) * 1000),
                "backend_version": BACKEND_VERSION,
            }

    duration_ms = int((time.monotonic() - started) * 1000)
    if proc.returncode != 0 or not proc.stdout.strip():
        return {
            "status": "error",
            "error": (proc.stderr.strip() or f"Sandbox worker exited with code {proc.returncode}.")[:1900],
            "duration_ms": duration_ms,
            "backend_version": BACKEND_VERSION,
        }

    if len(proc.stdout.encode("utf-8")) > MAX_OUTPUT_BYTES:
        return {
            "status": "error",
            "error": "Sandbox output exceeds configured byte limit.",
            "duration_ms": duration_ms,
            "backend_version": BACKEND_VERSION,
        }

    try:
        result = json.loads(proc.stdout)
    except json.JSONDecodeError:
        return {
            "status": "error",
            "error": "Sandbox worker returned malformed JSON.",
            "duration_ms": duration_ms,
            "backend_version": BACKEND_VERSION,
        }

    result["duration_ms"] = duration_ms
    result["backend_version"] = BACKEND_VERSION
    return result
