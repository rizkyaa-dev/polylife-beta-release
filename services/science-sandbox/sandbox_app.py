"""Isolated Python scientific computing sandbox service (Tier 2).

Runs user/LLM-generated scientific code inside a disposable, scrubbed child
process with CPU/memory resource limits, bounded concurrency backpressure,
deterministic LRU+TTL caching with singleflight coalescing, and low-cardinality
observability. Never executes untrusted code in the FastAPI parent process and
never reuses a mutable execution process across requests.
"""

from __future__ import annotations

import ast
import asyncio
from collections import OrderedDict, deque
from contextlib import asynccontextmanager
import hashlib
import hmac
import importlib.metadata
import importlib.util
import json
import logging
import os
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import time
from typing import Any

from fastapi import FastAPI, Header, HTTPException, Response
from pydantic import BaseModel, Field

BACKEND_VERSION = "python-sandbox-1"
MAX_SOURCE_BYTES = int(os.getenv("SANDBOX_MAX_SOURCE_BYTES", "32000"))
MAX_INPUT_BYTES = int(os.getenv("SANDBOX_MAX_INPUT_BYTES", "65536"))
MAX_OUTPUT_BYTES = int(os.getenv("SANDBOX_MAX_OUTPUT_BYTES", "131072"))
MAX_TIMEOUT_SECONDS = int(os.getenv("SANDBOX_MAX_TIMEOUT_SECONDS", "30"))
MEMORY_LIMIT_MB = int(os.getenv("SANDBOX_MEMORY_LIMIT_MB", "512"))
SANDBOX_TOKEN = os.getenv("SANDBOX_TOKEN", "")

# Bounded concurrency, queue backpressure, cache, and fast-launch settings.
MAX_CONCURRENCY = max(1, int(os.getenv("SANDBOX_MAX_CONCURRENCY", "2")))
MAX_QUEUE = max(0, int(os.getenv("SANDBOX_MAX_QUEUE", "16")))
QUEUE_WAIT_SECONDS = max(0.2, float(os.getenv("SANDBOX_QUEUE_WAIT_SECONDS", "10")))
EXECUTION_MODE_CONFIG = os.getenv("SANDBOX_EXECUTION_MODE", "auto").strip().lower()
ZYGOTE_MAX_RSS_MB = max(64, int(os.getenv("SANDBOX_ZYGOTE_MAX_RSS_MB", "240")))
WARM_STANDBY_CONFIG = os.getenv("SANDBOX_WARM_STANDBY", "").strip()
STANDBY_PRELOAD_LIBS = [
    item.strip()
    for item in os.getenv("SANDBOX_STANDBY_PRELOAD", "numpy,sympy").split(",")
    if item.strip()
]

CACHE_MAX_ENTRIES = max(0, int(os.getenv("SANDBOX_CACHE_MAX_ENTRIES", "256")))
CACHE_MAX_BYTES = max(0, int(os.getenv("SANDBOX_CACHE_MAX_BYTES", str(8 * 1024 * 1024))))
CACHE_TTL_SECONDS = max(0, int(os.getenv("SANDBOX_CACHE_TTL_SECONDS", "300")))
CACHE_MAX_ITEM_BYTES = min(32768, max(4096, MAX_OUTPUT_BYTES // 4))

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

_SAFE_REQUEST_ID_RE = re.compile(r"^[A-Za-z0-9._:-]{1,128}$")

_NONDETERMINISTIC_NAMES = frozenset(
    {
        "random",
        "randint",
        "randrange",
        "rand",
        "randn",
        "random_sample",
        "default_rng",
        "Generator",
        "RandomState",
        "rvs",
        "normal",
        "uniform",
        "choice",
        "shuffle",
        "sample",
        "permutation",
        "seed",
        "time",
        "monotonic",
        "perf_counter",
        "datetime",
        "date",
        "today",
        "now",
        "uuid",
        "uuid4",
        "urandom",
        "secrets",
        "os",
        "sys",
        "subprocess",
        "tempfile",
        "pathlib",
        "shutil",
        "socket",
        "urllib",
        "http",
        "eval",
        "exec",
        "compile",
        "__import__",
        "open",
        "input",
        "globals",
        "locals",
        "vars",
        "getattr",
        "setattr",
        "delattr",
        "environ",
        "getcwd",
        "getpid",
    }
)

_DURATION_BUCKETS_MS = (50, 100, 250, 500, 1000, 2500, 5000, 15000, 30000)

logger = logging.getLogger("polylife.science_sandbox")
if not logger.handlers:
    _handler = logging.StreamHandler(sys.stderr)
    _handler.setFormatter(logging.Formatter("%(message)s"))
    logger.addHandler(_handler)
    logger.setLevel(os.getenv("SANDBOX_LOG_LEVEL", "INFO").upper())
    logger.propagate = False


def _probe_library_versions() -> dict[str, str | None]:
    """Read installed library versions via package metadata without importing modules."""
    versions: dict[str, str | None] = {}
    for pkg in OPTIONAL_LIBRARIES:
        try:
            versions[pkg] = importlib.metadata.version(pkg)
        except importlib.metadata.PackageNotFoundError:
            versions[pkg] = "installed" if importlib.util.find_spec(pkg) is not None else None
        except Exception:
            versions[pkg] = None
    return versions


_LIBRARY_VERSIONS = _probe_library_versions()


def _scrubbed_env() -> dict[str, str]:
    env = {
        "PATH": os.environ.get("PATH", "/usr/bin:/bin"),
        "PYTHONUTF8": "1",
        "MPLBACKEND": "Agg",
        "MPLCONFIGDIR": "/tmp/matplotlib" if os.name != "nt" else os.path.join(tempfile.gettempdir(), "polylife_mpl"),
        "OPENBLAS_NUM_THREADS": "1",
        "OMP_NUM_THREADS": "1",
        "MKL_NUM_THREADS": "1",
        "NUMEXPR_NUM_THREADS": "1",
        "VECLIB_MAXIMUM_THREADS": "1",
        "GOTO_NUM_THREADS": "1",
    }
    if os.name == "nt":
        for key in ("SYSTEMROOT", "TEMP", "TMP", "USERPROFILE", "LOCALAPPDATA"):
            if key in os.environ:
                env[key] = os.environ[key]
    return env


def _is_cacheable_code(code: str) -> bool:
    """Return True only when AST analysis confirms deterministic, pure computation."""
    try:
        tree = ast.parse(code)
    except SyntaxError:
        return False
    for node in ast.walk(tree):
        if isinstance(node, ast.Name) and node.id in _NONDETERMINISTIC_NAMES:
            return False
        if isinstance(node, ast.Attribute) and node.attr in _NONDETERMINISTIC_NAMES:
            return False
        if isinstance(node, ast.Import):
            for alias in node.names:
                root = alias.name.split(".", 1)[0]
                if root in _NONDETERMINISTIC_NAMES or "random" in alias.name:
                    return False
        if isinstance(node, ast.ImportFrom):
            mod = node.module or ""
            root = mod.split(".", 1)[0]
            if root in _NONDETERMINISTIC_NAMES or "random" in mod:
                return False
            for alias in node.names:
                if alias.name in _NONDETERMINISTIC_NAMES:
                    return False
    return True


def _cache_key(code: str, inputs: dict[str, Any], generate_plots: bool) -> str:
    canonical = json.dumps(
        {
            "v": BACKEND_VERSION,
            "code": code,
            "inputs": inputs,
            "plots": generate_plots,
        },
        sort_keys=True,
        separators=(",", ":"),
        ensure_ascii=False,
    )
    return hashlib.sha256(canonical.encode("utf-8")).hexdigest()


# --- Shared worker execution core embedded into isolated child scripts ---
_CORE_WORKER_HELPERS = r'''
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

def _build_namespace(inputs: dict, code: str, preloaded_ureg=None) -> dict:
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
            ns["ureg"] = preloaded_ureg if preloaded_ureg is not None else mod.UnitRegistry()
    return ns

def _execute_payload(payload: dict, preloaded_ureg=None) -> dict:
    stdout_buf = io.StringIO()
    stderr_buf = io.StringIO()
    ns = _build_namespace(payload["inputs"], payload["code"], preloaded_ureg=preloaded_ureg)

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

        return {
            "status": "computed",
            "values": values if isinstance(values, dict) else {"value": values},
            "units": units if isinstance(units, dict) else {},
            "checks": checks if isinstance(checks, list) else [],
            "artifacts": artifacts,
            "stdout": stdout_buf.getvalue()[:16000],
            "stderr": stderr_buf.getvalue()[:16000],
        }
    except Exception as exc:
        return {
            "status": "error",
            "error": f"{type(exc).__name__}: {exc}"[:1900],
            "stdout": stdout_buf.getvalue()[:16000],
            "stderr": stderr_buf.getvalue()[:16000],
        }
'''

# Direct one-shot subprocess bootstrap (kept compatible with existing imports).
WORKER_BOOTSTRAP = _CORE_WORKER_HELPERS + r'''
def main() -> None:
    proto_fd = os.dup(1)
    devnull_fd = os.open(os.devnull, os.O_RDWR)
    try:
        os.dup2(devnull_fd, 1)
    finally:
        os.close(devnull_fd)
    proto_out = os.fdopen(proto_fd, "w", encoding="utf-8")

    payload = json.loads(sys.stdin.buffer.read().decode("utf-8"))
    _apply_limits(int(payload["timeout_seconds"]), int(payload["memory_mb"]))
    out = _execute_payload(payload)
    proto_out.write(json.dumps(out, allow_nan=False))
    proto_out.flush()

if __name__ == "__main__":
    main()
'''

# One-shot standby worker (boots & preloads selected libs in background, serves EXACTLY 1 request, exits).
STANDBY_BOOTSTRAP = _CORE_WORKER_HELPERS + r'''
def main() -> None:
    proto_fd = os.dup(1)
    devnull_fd = os.open(os.devnull, os.O_RDWR)
    try:
        os.dup2(devnull_fd, 1)
    finally:
        os.close(devnull_fd)
    proto_out = os.fdopen(proto_fd, "w", encoding="utf-8")

    preload_csv = sys.argv[1] if len(sys.argv) > 1 else ""
    preloaded_ureg = None
    for mod_name in [m.strip() for m in preload_csv.split(",") if m.strip()]:
        try:
            mod = __import__(mod_name, fromlist=["*"])
            if mod_name == "pint":
                preloaded_ureg = mod.UnitRegistry()
        except Exception:
            pass

    proto_out.write("READY\n")
    proto_out.flush()

    raw_line = sys.stdin.buffer.readline()
    if not raw_line:
        return
    payload = json.loads(raw_line.decode("utf-8"))
    cwd = payload.get("cwd")
    if cwd:
        os.chdir(cwd)
    _apply_limits(int(payload["timeout_seconds"]), int(payload["memory_mb"]))
    out = _execute_payload(payload, preloaded_ureg=preloaded_ureg)
    proto_out.write(json.dumps(out, allow_nan=False) + "\n")
    proto_out.flush()

if __name__ == "__main__":
    main()
'''

# Linux Copy-on-Write Zygote fork server:
# Dedicated scrubbed child process (no SANDBOX_TOKEN) that lazily pre-imports
# single-threaded libraries under strict VmRSS + VmSize budgets, then os.fork()s
# a disposable child per request so every execution gets a fresh isolated OS process.
ZYGOTE_BOOTSTRAP = _CORE_WORKER_HELPERS + r'''
import selectors
import signal
import time

def _linux_proc_metrics() -> tuple[int, float, float]:
    """Return (threads, vm_rss_mb, vm_size_mb) from /proc/self/status."""
    threads = 1
    rss_kb = 0.0
    size_kb = 0.0
    try:
        with open("/proc/self/status", "r", encoding="utf-8") as fh:
            for raw in fh:
                if raw.startswith("Threads:"):
                    threads = int(raw.split()[1])
                elif raw.startswith("VmRSS:"):
                    rss_kb = float(raw.split()[1])
                elif raw.startswith("VmSize:"):
                    size_kb = float(raw.split()[1])
    except Exception:
        pass
    return (threads, rss_kb / 1024.0, size_kb / 1024.0)

def _write_all(fd: int, data: bytes) -> None:
    view = memoryview(data)
    written = 0
    while written < len(view):
        written += os.write(fd, view[written:])

def main() -> None:
    max_rss_mb = float(sys.argv[1]) if len(sys.argv) > 1 else 240.0
    max_output_bytes = int(sys.argv[2]) if len(sys.argv) > 2 else 131072
    initial_unsafe = {m.strip() for m in (sys.argv[3] if len(sys.argv) > 3 else "").split(",") if m.strip()}
    child_cap_bytes = max_output_bytes + 16384

    proto_fd = os.dup(1)
    devnull_fd = os.open(os.devnull, os.O_RDWR)
    try:
        os.dup2(devnull_fd, 1)
    finally:
        os.close(devnull_fd)
    proto_out = os.fdopen(proto_fd, "w", encoding="utf-8", buffering=1)

    def send_msg(obj: dict) -> None:
        proto_out.write(json.dumps(obj, allow_nan=False) + "\n")
        proto_out.flush()

    sel = selectors.DefaultSelector()
    stdin_fd = sys.stdin.fileno()
    os.set_blocking(stdin_fd, False)
    sel.register(stdin_fd, selectors.EVENT_READ, data=("stdin", None))

    stdin_buf = bytearray()
    stdin_eof = False
    draining_unsafe = False
    fork_unsafe_libs: set[str] = set(initial_unsafe)
    preloaded_ureg = None
    active: dict[int, dict] = {}  # r_fd -> state

    def cleanup_child(r_fd: int, kill: bool = False) -> tuple[dict, int]:
        st = active.pop(r_fd)
        try:
            sel.unregister(r_fd)
        except Exception:
            pass
        try:
            os.close(r_fd)
        except OSError:
            pass
        pid = st["pid"]
        if kill:
            try:
                os.killpg(pid, signal.SIGKILL)
            except OSError:
                try:
                    os.kill(pid, signal.SIGKILL)
                except OSError:
                    pass
        rc = -1
        try:
            _, status = os.waitpid(pid, 0)
            if os.WIFEXITED(status):
                rc = os.WEXITSTATUS(status)
            elif os.WIFSIGNALED(status):
                rc = -os.WTERMSIG(status)
        except ChildProcessError:
            rc = 0
        return st, rc

    def handle_request(req: dict) -> None:
        nonlocal preloaded_ureg, draining_unsafe
        req_id = req["req_id"]
        if draining_unsafe:
            send_msg({"req_id": req_id, "fallback": "unsafe_threads"})
            return

        code = req["code"]
        memory_mb = int(req["memory_mb"])
        timeout_s = int(req["timeout_seconds"])
        cwd = req["cwd"]

        # Only pre-import libraries into Zygote while single-threaded and well inside VmRSS & VmSize budgets.
        needed = _referenced_names(code) or set()
        vmsize_budget_mb = max(128.0, memory_mb * 0.65)
        for mod_name, aliases in _SCIENCE_IMPORTS:
            if not any(alias in needed for alias in aliases):
                continue
            if mod_name in sys.modules or mod_name in fork_unsafe_libs:
                continue
            threads, rss_mb, vmsize_mb = _linux_proc_metrics()
            if threads > 1:
                draining_unsafe = True
                send_msg({"req_id": req_id, "fallback": "unsafe_threads"})
                return
            if rss_mb >= max_rss_mb or vmsize_mb >= vmsize_budget_mb:
                continue
            try:
                mod = __import__(mod_name, fromlist=["*"])
                if mod_name == "pint" and preloaded_ureg is None:
                    preloaded_ureg = mod.UnitRegistry()
            except Exception:
                continue
            threads_after, _, _ = _linux_proc_metrics()
            if threads_after > 1:
                fork_unsafe_libs.add(mod_name)
                draining_unsafe = True
                send_msg({"req_id": req_id, "fallback": "unsafe_threads", "unsafe_lib": mod_name})
                return

        threads_now, _, vmsize_now = _linux_proc_metrics()
        if threads_now > 1:
            draining_unsafe = True
            send_msg({"req_id": req_id, "fallback": "unsafe_threads"})
            return
        if vmsize_now >= max(128.0, memory_mb * 0.80):
            send_msg({"req_id": req_id, "fallback": "vmsize_tight"})
            return

        r_fd, w_fd = os.pipe()
        pid = os.fork()
        if pid == 0:
            # --- Disposable isolated child process ---
            try:
                os.setsid()
                os.close(r_fd)
                for other_fd in list(active.keys()):
                    try:
                        os.close(other_fd)
                    except OSError:
                        pass
                try:
                    os.close(proto_fd)
                except OSError:
                    pass
                dn = os.open(os.devnull, os.O_RDWR)
                try:
                    os.dup2(dn, 0)
                    os.dup2(dn, 1)
                    os.dup2(dn, 2)
                finally:
                    os.close(dn)
                os.chdir(cwd)
                _apply_limits(timeout_s, memory_mb)
                out = _execute_payload(req, preloaded_ureg=preloaded_ureg)
                _write_all(w_fd, json.dumps(out, allow_nan=False).encode("utf-8"))
            except BaseException as exc:
                try:
                    err = {"status": "error", "error": f"{type(exc).__name__}: {exc}"[:1900], "stdout": "", "stderr": ""}
                    _write_all(w_fd, json.dumps(err, allow_nan=False).encode("utf-8"))
                except Exception:
                    pass
            finally:
                try:
                    os.close(w_fd)
                except OSError:
                    pass
                os._exit(0)
        else:
            os.close(w_fd)
            os.set_blocking(r_fd, False)
            state = {
                "req_id": req_id,
                "pid": pid,
                "buf": bytearray(),
                "deadline": time.monotonic() + timeout_s + 2.0,
                "started": time.monotonic(),
            }
            active[r_fd] = state
            sel.register(r_fd, selectors.EVENT_READ, data=("child", r_fd))

    send_msg({"event": "ready"})

    while True:
        if (stdin_eof or draining_unsafe) and not active:
            break
        wait_s = 0.05 if active else 1.0
        events = sel.select(timeout=wait_s)
        for key, _ in events:
            kind, ref = key.data
            if kind == "stdin":
                try:
                    chunk = os.read(stdin_fd, 65536)
                except BlockingIOError:
                    continue
                if not chunk:
                    stdin_eof = True
                    try:
                        sel.unregister(stdin_fd)
                    except Exception:
                        pass
                    continue
                stdin_buf.extend(chunk)
                while True:
                    nl = stdin_buf.find(b"\n")
                    if nl < 0:
                        break
                    raw_line = bytes(stdin_buf[:nl])
                    del stdin_buf[: nl + 1]
                    if raw_line.strip():
                        handle_request(json.loads(raw_line.decode("utf-8")))
            elif kind == "child" and ref in active:
                st = active[ref]
                try:
                    chunk = os.read(ref, 65536)
                except BlockingIOError:
                    continue
                if chunk:
                    st["buf"].extend(chunk)
                    if len(st["buf"]) > child_cap_bytes:
                        st_done, _ = cleanup_child(ref, kill=True)
                        send_msg({
                            "req_id": st_done["req_id"],
                            "oversized": True,
                            "duration_ms": int((time.monotonic() - st_done["started"]) * 1000),
                        })
                else:
                    st_done, rc = cleanup_child(ref, kill=False)
                    send_msg({
                        "req_id": st_done["req_id"],
                        "raw_stdout": st_done["buf"].decode("utf-8", errors="replace"),
                        "returncode": rc,
                        "duration_ms": int((time.monotonic() - st_done["started"]) * 1000),
                    })

        now = time.monotonic()
        for r_fd in list(active.keys()):
            if now > active[r_fd]["deadline"]:
                st_done, _ = cleanup_child(r_fd, kill=True)
                send_msg({
                    "req_id": st_done["req_id"],
                    "timeout": True,
                    "duration_ms": int((time.monotonic() - st_done["started"]) * 1000),
                })

    for r_fd in list(active.keys()):
        cleanup_child(r_fd, kill=True)

if __name__ == "__main__":
    main()
'''


class BoundedResultCache:
    """Bounded LRU + TTL cache with deterministic per-key expiry jitter."""

    def __init__(self, max_entries: int, max_bytes: int, ttl_seconds: int) -> None:
        self.max_entries = max_entries
        self.max_bytes = max_bytes
        self.ttl_seconds = ttl_seconds
        self._items: OrderedDict[str, tuple[float, int, dict[str, Any]]] = OrderedDict()
        self._total_bytes = 0
        self._lock = threading.Lock()

    @property
    def enabled(self) -> bool:
        return self.max_entries > 0 and self.max_bytes > 0 and self.ttl_seconds > 0

    def _jittered_ttl(self, key: str) -> float:
        # Spread expirations +/-10% across keys to prevent synchronized stampedes.
        frac = int(key[:4], 16) / 65535.0
        return self.ttl_seconds * (0.9 + 0.2 * frac)

    def get(self, key: str) -> dict[str, Any] | None:
        if not self.enabled:
            return None
        now = time.monotonic()
        with self._lock:
            entry = self._items.get(key)
            if entry is None:
                return None
            expires_at, size_bytes, payload = entry
            if now >= expires_at:
                del self._items[key]
                self._total_bytes = max(0, self._total_bytes - size_bytes)
                return None
            self._items.move_to_end(key)
            return dict(payload)

    def put(self, key: str, payload: dict[str, Any]) -> None:
        if not self.enabled:
            return
        encoded_size = len(json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8"))
        if encoded_size > CACHE_MAX_ITEM_BYTES or encoded_size > self.max_bytes:
            return
        expires_at = time.monotonic() + self._jittered_ttl(key)
        stored = dict(payload)
        with self._lock:
            old = self._items.pop(key, None)
            if old is not None:
                self._total_bytes = max(0, self._total_bytes - old[1])
            while self._items and (
                len(self._items) >= self.max_entries or self._total_bytes + encoded_size > self.max_bytes
            ):
                _, (_, ev_bytes, _) = self._items.popitem(last=False)
                self._total_bytes = max(0, self._total_bytes - ev_bytes)
            self._items[key] = (expires_at, encoded_size, stored)
            self._total_bytes += encoded_size

    def stats(self) -> dict[str, int]:
        with self._lock:
            return {"entries": len(self._items), "bytes": self._total_bytes}

    def clear(self) -> None:
        with self._lock:
            self._items.clear()
            self._total_bytes = 0


class MetricsRegistry:
    """Strictly low-cardinality runtime metrics for /metrics and /health."""

    def __init__(self) -> None:
        self._lock = threading.Lock()
        self.requests_total: dict[str, int] = {
            "computed": 0,
            "error": 0,
            "timeout": 0,
            "rejected_429": 0,
            "rejected_413": 0,
        }
        self.cache_outcomes_total: dict[str, int] = {
            "hit": 0,
            "coalesced": 0,
            "miss": 0,
            "bypass_nondeterministic": 0,
        }
        self.engine_dispatches_total: dict[str, int] = {
            "zygote": 0,
            "standby_hit": 0,
            "standby_miss_subprocess": 0,
            "direct_subprocess": 0,
            "cache": 0,
        }
        self.duration_ms_histogram: dict[str, int] = {f"le_{b}": 0 for b in _DURATION_BUCKETS_MS}
        self.duration_ms_histogram["gt_30000"] = 0
        self.zygote_restarts_total = 0

    def observe_request(self, status_class: str, duration_ms: int, engine: str, cache_outcome: str) -> None:
        bucket = "gt_30000"
        for bound in _DURATION_BUCKETS_MS:
            if duration_ms <= bound:
                bucket = f"le_{bound}"
                break
        with self._lock:
            if status_class in self.requests_total:
                self.requests_total[status_class] += 1
            if cache_outcome in self.cache_outcomes_total:
                self.cache_outcomes_total[cache_outcome] += 1
            if engine in self.engine_dispatches_total:
                self.engine_dispatches_total[engine] += 1
            self.duration_ms_histogram[bucket] += 1

    def inc_rejected(self, code: int) -> None:
        key = "rejected_429" if code == 429 else "rejected_413"
        with self._lock:
            self.requests_total[key] += 1

    def inc_zygote_restart(self) -> None:
        with self._lock:
            self.zygote_restarts_total += 1

    def snapshot(self, gauges: dict[str, Any]) -> dict[str, Any]:
        with self._lock:
            return {
                "requests_total": dict(self.requests_total),
                "cache_outcomes_total": dict(self.cache_outcomes_total),
                "engine_dispatches_total": dict(self.engine_dispatches_total),
                "duration_ms_histogram": dict(self.duration_ms_histogram),
                "zygote_restarts_total": self.zygote_restarts_total,
                "gauges": gauges,
            }


def _parse_worker_output(raw_stdout: str, returncode: int, raw_stderr: str, duration_ms: int) -> dict[str, Any]:
    if returncode != 0 or not raw_stdout.strip():
        sigxcpu = getattr(signal, "SIGXCPU", None)
        if sigxcpu is not None and returncode == -sigxcpu:
            return {
                "status": "timeout",
                "error": "Sandbox worker exceeded CPU time limit.",
                "duration_ms": duration_ms,
                "backend_version": BACKEND_VERSION,
            }
        return {
            "status": "error",
            "error": (raw_stderr.strip() or f"Sandbox worker exited with code {returncode}.")[:1900],
            "duration_ms": duration_ms,
            "backend_version": BACKEND_VERSION,
        }

    if len(raw_stdout.encode("utf-8")) > MAX_OUTPUT_BYTES:
        return {
            "status": "error",
            "error": "Sandbox output exceeds configured byte limit.",
            "duration_ms": duration_ms,
            "backend_version": BACKEND_VERSION,
        }

    try:
        result = json.loads(raw_stdout)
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


def _run_direct_subprocess_sync(worker_payload: dict[str, Any], timeout_s: int, cwd: str) -> dict[str, Any]:
    started = time.monotonic()
    encoded = json.dumps(worker_payload)
    try:
        proc = subprocess.run(
            [sys.executable, "-I", "-c", WORKER_BOOTSTRAP],
            input=encoded,
            text=True,
            encoding="utf-8",
            errors="replace",
            capture_output=True,
            timeout=timeout_s + 2,
            cwd=cwd,
            env=_scrubbed_env(),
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
    return _parse_worker_output(proc.stdout, proc.returncode, proc.stderr, duration_ms)


class StandbyWorkerPool:
    """One-shot pre-warmed disposable subprocess pool (cross-platform; default on Windows)."""

    def __init__(self, max_standby: int, preload_libs: list[str], is_busy_fn) -> None:
        self.max_standby = max(0, max_standby)
        self.preload_csv = ",".join(preload_libs)
        self._is_busy = is_busy_fn
        self._ready: deque[tuple[subprocess.Popen[str], str]] = deque()
        self._lock = threading.Lock()
        self._spawning = 0
        self._closed = False

    def start(self) -> None:
        self._closed = False
        self.trigger_replenish()

    def ready_count(self) -> int:
        with self._lock:
            return len(self._ready)

    def trigger_replenish(self) -> None:
        if self.max_standby <= 0 or self._closed:
            return
        with self._lock:
            if self._is_busy():
                return
            needed = self.max_standby - (len(self._ready) + self._spawning)
            if needed <= 0:
                return
            self._spawning += needed
        for _ in range(needed):
            th = threading.Thread(target=self._spawn_one, daemon=True)
            th.start()

    def _spawn_one(self) -> None:
        idle_dir = tempfile.mkdtemp(prefix="polylife_idle_")
        proc: subprocess.Popen[str] | None = None
        added = False
        try:
            proc = subprocess.Popen(
                [sys.executable, "-I", "-c", STANDBY_BOOTSTRAP, self.preload_csv],
                stdin=subprocess.PIPE,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                text=True,
                encoding="utf-8",
                cwd=idle_dir,
                env=_scrubbed_env(),
            )
            assert proc.stdout is not None
            ready_line = proc.stdout.readline()
            if ready_line.strip() == "READY" and proc.poll() is None:
                with self._lock:
                    if not self._closed and len(self._ready) < self.max_standby:
                        self._ready.append((proc, idle_dir))
                        added = True
        except Exception:
            pass
        finally:
            if not added:
                if proc is not None:
                    try:
                        proc.kill()
                        proc.wait(timeout=2)
                    except Exception:
                        pass
                shutil.rmtree(idle_dir, ignore_errors=True)
            with self._lock:
                self._spawning = max(0, self._spawning - 1)

    def pop_ready(self) -> tuple[subprocess.Popen[str], str] | None:
        while True:
            with self._lock:
                if not self._ready:
                    return None
                proc, idle_dir = self._ready.popleft()
            if proc.poll() is None:
                return (proc, idle_dir)
            shutil.rmtree(idle_dir, ignore_errors=True)

    def execute_sync(self, worker_payload: dict[str, Any], timeout_s: int, cwd: str) -> tuple[dict[str, Any], str]:
        item = self.pop_ready()
        if item is None:
            return (_run_direct_subprocess_sync(worker_payload, timeout_s, cwd), "standby_miss_subprocess")

        proc, idle_dir = item
        started = time.monotonic()
        payload_with_cwd = dict(worker_payload)
        payload_with_cwd["cwd"] = cwd
        try:
            stdout, stderr = proc.communicate(
                input=json.dumps(payload_with_cwd) + "\n",
                timeout=timeout_s + 2,
            )
            duration_ms = int((time.monotonic() - started) * 1000)
            return (_parse_worker_output(stdout, proc.returncode, stderr, duration_ms), "standby_hit")
        except subprocess.TimeoutExpired:
            try:
                proc.kill()
                proc.communicate(timeout=2)
            except Exception:
                pass
            return (
                {
                    "status": "timeout",
                    "error": f"Execution exceeded {timeout_s}s limit.",
                    "duration_ms": int((time.monotonic() - started) * 1000),
                    "backend_version": BACKEND_VERSION,
                },
                "standby_hit",
            )
        finally:
            shutil.rmtree(idle_dir, ignore_errors=True)

    def close(self) -> None:
        self._closed = True
        with self._lock:
            items = list(self._ready)
            self._ready.clear()
        for proc, idle_dir in items:
            try:
                proc.kill()
                proc.wait(timeout=2)
            except Exception:
                pass
            shutil.rmtree(idle_dir, ignore_errors=True)


class LinuxZygoteClient:
    """Async client for the scrubbed Linux Copy-on-Write Zygote fork server."""

    def __init__(self, max_rss_mb: int, metrics: MetricsRegistry) -> None:
        self.max_rss_mb = max_rss_mb
        self.metrics = metrics
        self._proc: subprocess.Popen[str] | None = None
        self._idle_dir: str | None = None
        self._write_lock = threading.Lock()
        self._state_lock = threading.Lock()
        self._pending: dict[int, tuple[asyncio.AbstractEventLoop, asyncio.Future[dict[str, Any]]]] = {}
        self._next_id = 1
        self._reader_thread: threading.Thread | None = None
        self._unsafe_libs: set[str] = set()
        self._closed = False

    @property
    def alive(self) -> bool:
        with self._state_lock:
            return self._proc is not None and self._proc.poll() is None

    def _ensure_started_sync(self) -> bool:
        with self._state_lock:
            if self._closed:
                return False
            if self._proc is not None and self._proc.poll() is None:
                return True
            if self._idle_dir:
                shutil.rmtree(self._idle_dir, ignore_errors=True)
            self._idle_dir = tempfile.mkdtemp(prefix="polylife_zygote_")
            unsafe_csv = ",".join(sorted(self._unsafe_libs))
            proc = subprocess.Popen(
                [sys.executable, "-I", "-c", ZYGOTE_BOOTSTRAP, str(self.max_rss_mb), str(MAX_OUTPUT_BYTES), unsafe_csv],
                stdin=subprocess.PIPE,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                text=True,
                encoding="utf-8",
                cwd=self._idle_dir,
                env=_scrubbed_env(),
            )
            assert proc.stdout is not None
            ready = proc.stdout.readline()
            try:
                msg = json.loads(ready) if ready.strip() else {}
            except json.JSONDecodeError:
                msg = {}
            if msg.get("event") != "ready" or proc.poll() is not None:
                try:
                    proc.kill()
                    proc.wait(timeout=2)
                except Exception:
                    pass
                return False
            self._proc = proc
            self._reader_thread = threading.Thread(target=self._reader_loop, args=(proc,), daemon=True)
            self._reader_thread.start()
            return True

    def _reader_loop(self, proc: subprocess.Popen[str]) -> None:
        assert proc.stdout is not None
        try:
            for line in proc.stdout:
                if not line.strip():
                    continue
                try:
                    msg = json.loads(line)
                except json.JSONDecodeError:
                    continue
                req_id = msg.get("req_id")
                if req_id is None:
                    continue
                with self._state_lock:
                    waiter = self._pending.pop(int(req_id), None)
                if waiter is not None:
                    loop, fut = waiter
                    if not fut.done():
                        loop.call_soon_threadsafe(fut.set_result, msg)
        finally:
            with self._state_lock:
                if self._proc is proc:
                    self._proc = None
                    if not self._closed:
                        self.metrics.inc_zygote_restart()
                orphans = list(self._pending.values())
                self._pending.clear()
            for loop, fut in orphans:
                if not fut.done():
                    loop.call_soon_threadsafe(fut.set_result, {"fallback": "zygote_exited"})

    async def execute(self, worker_payload: dict[str, Any], timeout_s: int, cwd: str) -> tuple[dict[str, Any], str]:
        started = time.monotonic()
        ok = await asyncio.to_thread(self._ensure_started_sync)
        if not ok:
            res = await asyncio.to_thread(_run_direct_subprocess_sync, worker_payload, timeout_s, cwd)
            return (res, "direct_subprocess")

        loop = asyncio.get_running_loop()
        fut: asyncio.Future[dict[str, Any]] = loop.create_future()
        with self._state_lock:
            proc = self._proc
            if proc is None or proc.poll() is not None or proc.stdin is None:
                res = await asyncio.to_thread(_run_direct_subprocess_sync, worker_payload, timeout_s, cwd)
                return (res, "direct_subprocess")
            req_id = self._next_id
            self._next_id += 1
            self._pending[req_id] = (loop, fut)

        req_msg = dict(worker_payload)
        req_msg["req_id"] = req_id
        req_msg["cwd"] = cwd

        try:
            def _send() -> None:
                with self._write_lock:
                    assert proc.stdin is not None
                    proc.stdin.write(json.dumps(req_msg) + "\n")
                    proc.stdin.flush()

            await asyncio.to_thread(_send)
            reply = await asyncio.wait_for(fut, timeout=timeout_s + 5.0)
        except Exception:
            with self._state_lock:
                self._pending.pop(req_id, None)
            res = await asyncio.to_thread(_run_direct_subprocess_sync, worker_payload, timeout_s, cwd)
            return (res, "direct_subprocess")

        if reply.get("fallback"):
            unsafe_lib = reply.get("unsafe_lib")
            if isinstance(unsafe_lib, str) and unsafe_lib:
                with self._state_lock:
                    self._unsafe_libs.add(unsafe_lib)
            res = await asyncio.to_thread(_run_direct_subprocess_sync, worker_payload, timeout_s, cwd)
            return (res, "direct_subprocess")

        duration_ms = int((time.monotonic() - started) * 1000)
        if reply.get("timeout"):
            return (
                {
                    "status": "timeout",
                    "error": f"Execution exceeded {timeout_s}s limit.",
                    "duration_ms": duration_ms,
                    "backend_version": BACKEND_VERSION,
                },
                "zygote",
            )
        if reply.get("oversized"):
            return (
                {
                    "status": "error",
                    "error": "Sandbox output exceeds configured byte limit.",
                    "duration_ms": duration_ms,
                    "backend_version": BACKEND_VERSION,
                },
                "zygote",
            )
        return (
            _parse_worker_output(
                str(reply.get("raw_stdout", "")),
                int(reply.get("returncode", -1)),
                "",
                duration_ms,
            ),
            "zygote",
        )

    def close(self) -> None:
        self._closed = True
        with self._state_lock:
            proc = self._proc
            self._proc = None
            idle_dir = self._idle_dir
            self._idle_dir = None
        if proc is not None:
            try:
                if proc.stdin:
                    proc.stdin.close()
                proc.wait(timeout=2)
            except Exception:
                try:
                    proc.kill()
                    proc.wait(timeout=2)
                except Exception:
                    pass
        if idle_dir:
            shutil.rmtree(idle_dir, ignore_errors=True)


class SandboxRuntime:
    """Coordinates admission control, caching, singleflight, and isolated process engines."""

    def __init__(self) -> None:
        self.metrics = MetricsRegistry()
        self.cache = BoundedResultCache(CACHE_MAX_ENTRIES, CACHE_MAX_BYTES, CACHE_TTL_SECONDS)
        self.mode = self._resolve_mode()
        self.max_concurrency = MAX_CONCURRENCY
        self.max_queue = MAX_QUEUE
        self.queue_wait_seconds = QUEUE_WAIT_SECONDS

        self._active = 0
        self._queued = 0
        self._sem: asyncio.Semaphore | None = None
        self._sem_loop: asyncio.AbstractEventLoop | None = None
        self._in_flight: dict[str, asyncio.Task[tuple[dict[str, Any], str, int]]] = {}

        if WARM_STANDBY_CONFIG != "":
            standby_count = max(0, int(WARM_STANDBY_CONFIG))
        else:
            standby_count = min(2, self.max_concurrency) if self.mode == "standby_pool" else 0

        self.standby_pool = StandbyWorkerPool(
            max_standby=standby_count,
            preload_libs=STANDBY_PRELOAD_LIBS,
            is_busy_fn=lambda: self._active >= self.max_concurrency,
        )
        self.zygote = LinuxZygoteClient(ZYGOTE_MAX_RSS_MB, self.metrics) if self.mode == "zygote" else None

    @staticmethod
    def _resolve_mode() -> str:
        if EXECUTION_MODE_CONFIG in ("zygote", "standby_pool", "subprocess"):
            if EXECUTION_MODE_CONFIG == "zygote" and not hasattr(os, "fork"):
                return "standby_pool"
            return EXECUTION_MODE_CONFIG
        return "zygote" if hasattr(os, "fork") else "standby_pool"

    def _get_semaphore(self) -> asyncio.Semaphore:
        loop = asyncio.get_running_loop()
        if self._sem is None or self._sem_loop is not loop:
            self._sem = asyncio.Semaphore(self.max_concurrency)
            self._sem_loop = loop
        return self._sem

    def start(self) -> None:
        if self.mode == "standby_pool":
            self.standby_pool.start()

    def close(self) -> None:
        self.standby_pool.close()
        if self.zygote is not None:
            self.zygote.close()

    def gauges(self) -> dict[str, Any]:
        cstats = self.cache.stats()
        return {
            "execution_mode": self.mode,
            "active_executions": self._active,
            "queued_executions": self._queued,
            "max_concurrency": self.max_concurrency,
            "max_queue": self.max_queue,
            "standby_ready": self.standby_pool.ready_count(),
            "zygote_alive": self.zygote.alive if self.zygote is not None else False,
            "cache_entries": cstats["entries"],
            "cache_bytes": cstats["bytes"],
            "in_flight_coalesced_keys": len(self._in_flight),
        }

    async def run(self, request: ExecuteRequest) -> tuple[dict[str, Any], str, str, int]:
        """Return (response_dict, engine_label, cache_outcome, queue_wait_ms)."""
        started = time.monotonic()
        # Only deterministic keys are ever inserted into cache / _in_flight, so checking
        # the SHA-256 key first avoids running ast.parse() on hot cache hits and coalesced waiters.
        key = _cache_key(request.code, request.inputs, request.generate_plots) if self.cache.enabled else None

        if key is not None:
            cached = self.cache.get(key)
            if cached is not None:
                cached["duration_ms"] = int((time.monotonic() - started) * 1000)
                return (cached, "cache", "hit", 0)

            existing = self._in_flight.get(key)
            if existing is not None:
                result, _, _ = await asyncio.shield(existing)
                out = dict(result)
                out["duration_ms"] = int((time.monotonic() - started) * 1000)
                return (out, "cache", "coalesced", 0)

        cacheable = key is not None and _is_cacheable_code(request.code)
        cache_outcome = "miss" if cacheable else "bypass_nondeterministic"
        if cacheable and key is not None:
            task = asyncio.create_task(self._admit_and_execute(request, key))
            self._in_flight[key] = task

            def _cleanup(_t: asyncio.Task[Any]) -> None:
                if self._in_flight.get(key) is task:
                    self._in_flight.pop(key, None)
                if not _t.cancelled():
                    _t.exception()

            task.add_done_callback(_cleanup)
            result, engine, queue_wait_ms = await asyncio.shield(task)
            return (dict(result), engine, cache_outcome, queue_wait_ms)

        result, engine, queue_wait_ms = await self._admit_and_execute(request, None)
        return (result, engine, cache_outcome, queue_wait_ms)

    async def _admit_and_execute(
        self, request: ExecuteRequest, cache_key: str | None
    ) -> tuple[dict[str, Any], str, int]:
        if self._active + self._queued >= self.max_concurrency + self.max_queue:
            self.metrics.inc_rejected(429)
            raise HTTPException(
                status_code=429,
                detail="Sandbox is busy; retry shortly.",
                headers={"Retry-After": "2"},
            )

        sem = self._get_semaphore()
        q_start = time.monotonic()
        self._queued += 1
        acquired = False
        try:
            try:
                await asyncio.wait_for(sem.acquire(), timeout=self.queue_wait_seconds)
                acquired = True
            except asyncio.TimeoutError:
                self.metrics.inc_rejected(429)
                raise HTTPException(
                    status_code=429,
                    detail="Sandbox queue wait exceeded; retry shortly.",
                    headers={"Retry-After": "2"},
                ) from None
        finally:
            self._queued = max(0, self._queued - 1)

        queue_wait_ms = int((time.monotonic() - q_start) * 1000)
        self._active += 1
        try:
            timeout_s = min(request.timeout_seconds, MAX_TIMEOUT_SECONDS)
            worker_payload = {
                "code": request.code,
                "inputs": request.inputs,
                "timeout_seconds": timeout_s,
                "memory_mb": MEMORY_LIMIT_MB,
                "generate_plots": request.generate_plots,
            }
            with tempfile.TemporaryDirectory(prefix="polylife_sci_") as cwd:
                if self.zygote is not None:
                    result, engine = await self.zygote.execute(worker_payload, timeout_s, cwd)
                elif self.mode == "standby_pool":
                    result, engine = await asyncio.to_thread(
                        self.standby_pool.execute_sync, worker_payload, timeout_s, cwd
                    )
                else:
                    result = await asyncio.to_thread(_run_direct_subprocess_sync, worker_payload, timeout_s, cwd)
                    engine = "direct_subprocess"

            if cache_key is not None and result.get("status") == "computed":
                self.cache.put(cache_key, result)

            return (result, engine, queue_wait_ms)
        finally:
            self._active = max(0, self._active - 1)
            if acquired:
                sem.release()
            if self.mode == "standby_pool":
                self.standby_pool.trigger_replenish()


runtime = SandboxRuntime()


@asynccontextmanager
async def _lifespan(_app: FastAPI):
    runtime.start()
    try:
        yield
    finally:
        runtime.close()


app = FastAPI(title="PolyLife Science Sandbox", version=BACKEND_VERSION, lifespan=_lifespan)


class ExecuteRequest(BaseModel):
    version: str = Field(default=BACKEND_VERSION)
    code: str = Field(min_length=1)
    inputs: dict[str, Any] = Field(default_factory=dict)
    timeout_seconds: int = Field(default=MAX_TIMEOUT_SECONDS, ge=1, le=MAX_TIMEOUT_SECONDS)
    generate_plots: bool = Field(default=False)


def _verify_token(x_sandbox_token: str | None) -> None:
    if not SANDBOX_TOKEN:
        return
    if not isinstance(x_sandbox_token, str) or not x_sandbox_token or not hmac.compare_digest(x_sandbox_token, SANDBOX_TOKEN):
        raise HTTPException(status_code=401, detail="Invalid sandbox token.")


def _sanitize_request_id(value: str | None) -> str | None:
    if not isinstance(value, str) or not value:
        return None
    trimmed = value.strip()
    return trimmed if _SAFE_REQUEST_ID_RE.match(trimmed) else None


@app.get("/health")
async def health() -> dict[str, Any]:
    g = runtime.gauges()
    return {
        "status": "ok",
        "backend_version": BACKEND_VERSION,
        "python": sys.version.split()[0],
        "libraries": dict(_LIBRARY_VERSIONS),
        "execution_mode": g["execution_mode"],
        "concurrency": {
            "active": g["active_executions"],
            "queued": g["queued_executions"],
            "max_concurrency": g["max_concurrency"],
            "max_queue": g["max_queue"],
        },
    }


@app.get("/metrics")
async def metrics(x_sandbox_token: str | None = Header(default=None)) -> dict[str, Any]:
    _verify_token(x_sandbox_token)
    return runtime.metrics.snapshot(runtime.gauges())


@app.post("/execute")
async def execute(
    request: ExecuteRequest,
    response: Response,
    x_sandbox_token: str | None = Header(default=None),
    x_request_id: str | None = Header(default=None),
) -> dict[str, Any]:
    _verify_token(x_sandbox_token)

    if len(request.code.encode("utf-8")) > MAX_SOURCE_BYTES:
        runtime.metrics.inc_rejected(413)
        raise HTTPException(status_code=413, detail="Code exceeds byte limit.")
    if request.inputs and len(json.dumps(request.inputs).encode("utf-8")) > MAX_INPUT_BYTES:
        runtime.metrics.inc_rejected(413)
        raise HTTPException(status_code=413, detail="Inputs exceed byte limit.")

    started = time.monotonic()
    req_id = _sanitize_request_id(x_request_id)
    result, engine, cache_outcome, queue_wait_ms = await runtime.run(request)
    total_ms = int((time.monotonic() - started) * 1000)

    status_class = str(result.get("status", "error"))
    if status_class not in ("computed", "error", "timeout"):
        status_class = "error"

    runtime.metrics.observe_request(status_class, total_ms, engine, cache_outcome)

    response.headers["X-Sandbox-Engine"] = engine
    response.headers["X-Sandbox-Cache"] = cache_outcome
    if req_id:
        response.headers["X-Request-Id"] = req_id

    logger.info(
        json.dumps(
            {
                "event": "sandbox_execute",
                "request_id": req_id,
                "status": status_class,
                "engine": engine,
                "cache": cache_outcome,
                "duration_ms": total_ms,
                "queue_wait_ms": queue_wait_ms,
            },
            separators=(",", ":"),
        )
    )
    return result
