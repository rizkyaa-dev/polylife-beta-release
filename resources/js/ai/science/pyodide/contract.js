export const PYODIDE_CONTRACT_VERSION = 'pyodide-1';

export const ALLOWED_PYODIDE_PACKAGES = Object.freeze([
    'numpy',
    'scipy',
    'sympy',
    'pint',
    'mpmath',
    'pandas',
]);

export const PYODIDE_LIMITS = Object.freeze({
    sourceBytes: 24000,
    inputBytes: 16384,
    outputBytes: 65536,
    maxOutputs: 64,
    maxChecks: 8,
    maxArtifacts: 4,
    wallMs: 30000,
});

export function validatePyodideProgram(program) {
    if (!program || typeof program !== 'object' || Array.isArray(program)) {
        throw new Error('Invalid Pyodide program envelope.');
    }
    if (program.version !== PYODIDE_CONTRACT_VERSION) {
        throw new Error('Unsupported Pyodide contract version.');
    }
    if (typeof program.source !== 'string' || program.source.trim() === '' || new TextEncoder().encode(program.source).length > PYODIDE_LIMITS.sourceBytes) {
        throw new Error('Invalid or oversized Pyodide source.');
    }
    if (!program.inputs || typeof program.inputs !== 'object' || Array.isArray(program.inputs)) {
        throw new Error('Pyodide inputs must be a JSON object.');
    }
    if (new TextEncoder().encode(JSON.stringify(program.inputs)).length > PYODIDE_LIMITS.inputBytes) {
        throw new Error('Pyodide inputs exceed byte limit.');
    }
    if (program.packages !== undefined) {
        if (!Array.isArray(program.packages) || program.packages.length > 8) {
            throw new Error('Invalid Pyodide package list.');
        }
        for (const pkg of program.packages) {
            if (!ALLOWED_PYODIDE_PACKAGES.includes(pkg)) {
                throw new Error(`Disallowed Pyodide package: ${String(pkg)}`);
            }
        }
    }
    if (typeof program.index_url !== 'string' || program.index_url.trim() === '') {
        throw new Error('Missing Pyodide index_url.');
    }
    return program;
}

export function validatePyodideResult(result, outputNames) {
    if (!result || typeof result !== 'object' || Array.isArray(result)) {
        throw new Error('Invalid Pyodide result payload.');
    }
    if (!result.values || typeof result.values !== 'object' || Array.isArray(result.values)) {
        throw new Error('Pyodide result.values must be an object.');
    }
    const keys = Object.keys(result.values);
    if (keys.length === 0 || keys.length > PYODIDE_LIMITS.maxOutputs) {
        throw new Error('Pyodide result.values count out of bounds.');
    }
    if (Array.isArray(outputNames) && outputNames.length > 0) {
        const expected = [...outputNames].sort();
        const actual = [...keys].sort();
        if (JSON.stringify(expected) !== JSON.stringify(actual)) {
            throw new Error('Pyodide output names do not match contract.');
        }
    }
    if (!Array.isArray(result.checks) || result.checks.length > PYODIDE_LIMITS.maxChecks) {
        throw new Error('Invalid Pyodide checks array.');
    }
    if (new TextEncoder().encode(JSON.stringify(result)).length > PYODIDE_LIMITS.outputBytes) {
        throw new Error('Pyodide result exceeds byte limit.');
    }
    return result;
}
