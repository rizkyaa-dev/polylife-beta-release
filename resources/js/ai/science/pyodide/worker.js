import { ALLOWED_PYODIDE_PACKAGES, validatePyodideProgram, validatePyodideResult } from './contract.js';

let cachedPyodide = null;
let cachedIndexUrl = null;

async function ensurePyodide(indexUrl, packages = []) {
    const normalized = indexUrl.endsWith('/') ? indexUrl : `${indexUrl}/`;
    if (!cachedPyodide || cachedIndexUrl !== normalized) {
        const loaderModule = await import(/* @vite-ignore */ `${normalized}pyodide.mjs`);
        cachedPyodide = await loaderModule.loadPyodide({ indexURL: normalized });
        cachedIndexUrl = normalized;
    }

    const safePackages = (packages ?? []).filter(pkg => ALLOWED_PYODIDE_PACKAGES.includes(pkg));
    if (safePackages.length > 0) {
        await cachedPyodide.loadPackage(safePackages);
    }

    return cachedPyodide;
}

self.onmessage = async ({ data }) => {
    try {
        const program = validatePyodideProgram(data?.program);
        const pyodide = await ensurePyodide(program.index_url, program.packages);

        pyodide.globals.set('_polylife_inputs_json', JSON.stringify(program.inputs));
        pyodide.globals.set('_polylife_source', program.source);

        const rawOutput = await pyodide.runPythonAsync(`
import json
_inputs = json.loads(_polylife_inputs_json)
_ns = {"inputs": _inputs}
exec(compile(_polylife_source, "<polylife_tier1>", "exec"), _ns, _ns)
if "compute" not in _ns or not callable(_ns["compute"]):
    raise ValueError("Source must define compute(inputs).")
_result = _ns["compute"](_inputs)
json.dumps(_result, allow_nan=False)
        `);

        const parsed = validatePyodideResult(JSON.parse(rawOutput), program.output_names);
        self.postMessage({ result: parsed });
    } catch (error) {
        const message = String(error?.message ?? error);
        const failure = /loadPyodide|import|fetch|Module/i.test(message) ? 'unavailable' : 'execution_failed';
        self.postMessage({ failure, message });
    }
};
