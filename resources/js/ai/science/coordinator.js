import { postJson } from '../transport.js';

/** A lost callback response retries the same submission, never repeats computation. */
export class ScienceCoordinator {
    constructor({
        post = postJson,
        clientId = globalThis.crypto?.randomUUID?.(),
        origin = globalThis.location?.origin,
        requestApproval = async () => false,
        tier1Enabled = false,
        autoExecute = false,
        clientRunnerFactory = async () => {
            const { ClientComputationRunner } = await import('./client/runner.js');
            return new ClientComputationRunner();
        },
        pyodideRunnerFactory = async () => {
            const { PyodideRunner } = await import('./pyodide/runner.js');
            return new PyodideRunner();
        },
    } = {}) {
        this.post = post;
        this.clientId = clientId;
        this.origin = origin;
        this.requestApproval = requestApproval;
        this.tier1Enabled = tier1Enabled;
        this.autoExecute = autoExecute;
        this.clientRunnerFactory = clientRunnerFactory;
        this.pyodideRunnerFactory = pyodideRunnerFactory;
        this.clientRunner = null;
        this.pyodideRunner = null;
        this.active = null;
        this.pendingSubmission = null;
        this.disposed = false;
        this.ignoredId = null;
    }

    observe(offer) {
        if (this.disposed || !offer || offer.id === this.ignoredId || !Number.isInteger(offer.id) || !this.clientId || this.active) return;
        const controller = new AbortController();
        const task = { id: offer.id, controller };
        this.active = task;
        void this.process(offer, controller.signal).catch(error => {
            if (error.httpStatus === 409) {
                this.ignoredId = offer.id;
                this.pendingSubmission = null;
            }
            // HTTP observation failures are not run failures. Lease expiry owns fallback.
        }).finally(() => { if (this.active === task) this.active = null; });
    }

    async process(offer, signal) {
        if (this.pendingSubmission?.id === offer.id) {
            await this.post(this.pendingSubmission.url, this.pendingSubmission.body);
            this.pendingSubmission = null;
            this.ignoredId = offer.id;
            return;
        }
        this.requireSameOrigin(offer.claim_url);
        const claim = await this.post(offer.claim_url, { client_id: this.clientId });
        if (signal.aborted) return;
        if (claim.id !== offer.id || !Number.isInteger(claim.attempt) || claim.attempt < 1 || typeof claim.token !== 'string' || claim.token.length !== 48
            || typeof claim.submit_url !== 'string') throw new Error('Invalid scientific execution claim.');
        this.requireSameOrigin(claim.submit_url);
        const body = { attempt: claim.attempt, token: claim.token };
        try {
            if (claim.execution_mode === 'client_script') {
                const { validateProgram } = await import('./client/contract.js');
                validateProgram(claim.program);
                const authorized = this.autoExecute && claim.auto_execute === true
                    ? true : await this.requestApproval(claim, signal);
                if (!authorized) {
                    body.failure = 'cancelled';
                } else {
                    if (signal.aborted) return;
                    this.clientRunner ??= await this.clientRunnerFactory();
                    if (signal.aborted) { this.clientRunner.dispose(); return; }
                    body.result = await this.clientRunner.run(claim.program, { signal });
                }
            } else if (claim.execution_mode === 'pyodide_script') {
                if (!this.tier1Enabled) {
                    body.failure = 'unavailable';
                } else {
                    const { validatePyodideProgram } = await import('./pyodide/contract.js');
                    validatePyodideProgram(claim.program);
                    const authorized = this.autoExecute && claim.auto_execute === true
                        ? true : await this.requestApproval(claim, signal);
                    if (!authorized) {
                        body.failure = 'cancelled';
                    } else {
                        if (signal.aborted) return;
                        this.pyodideRunner ??= await this.pyodideRunnerFactory();
                        if (signal.aborted) { this.pyodideRunner.dispose(); return; }
                        body.result = await this.pyodideRunner.run(claim.program, { signal });
                    }
                }
            } else {
                body.failure = 'unavailable';
            }
        } catch (error) {
            const allowed = ['timeout', 'unavailable', 'invalid_input', 'execution_failed', 'syntax_error', 'version_mismatch', 'cancelled'];
            body.failure = allowed.includes(error.code) ? error.code : 'unavailable';
        }
        if (signal.aborted) return;
        this.pendingSubmission = { id: offer.id, url: claim.submit_url, body };
        await this.post(claim.submit_url, body);
        this.pendingSubmission = null;
        this.ignoredId = offer.id;
    }

    requireSameOrigin(value) {
        if (typeof value !== 'string' || !this.origin) throw new Error('Invalid scientific callback URL.');
        const url = new URL(value, this.origin);
        if (url.origin !== this.origin || !['http:', 'https:'].includes(url.protocol) || url.username || url.password) {
            throw new Error('Scientific callbacks must stay on the application origin.');
        }
    }

    dispose() {
        this.disposed = true;
        this.active?.controller.abort();
        this.clientRunner?.dispose();
        this.pyodideRunner?.dispose();
        this.pendingSubmission = null;
    }
}
