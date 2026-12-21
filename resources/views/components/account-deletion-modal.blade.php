@props(['show' => false])

<div
    x-data="{
        show: @js($show),
        trigger: null,
        destroy() {
            if (this.show) document.body.classList.remove('overflow-y-hidden');
        },
        open() {
            this.trigger = document.activeElement;
            this.show = true;
        },
        close() {
            this.show = false;
            this.$nextTick(() => this.trigger?.focus());
        },
        trapFocus(event) {
            const items = [...this.$refs.dialog.querySelectorAll('button:not(:disabled), input:not(:disabled), [tabindex=\'0\']')];
            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last?.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first?.focus();
            }
        }
    }"
    x-init="$watch('show', value => {
        document.body.classList.toggle('overflow-y-hidden', value);
        if (value) $nextTick(() => $refs.dialog.querySelector('input')?.focus());
    })"
    x-on:open-modal.window="if ($event.detail === 'confirm-user-deletion') open()"
    x-on:close-modal.window="if ($event.detail === 'confirm-user-deletion') close()"
>
    @teleport('body')
        <div
            x-show="show"
            x-cloak
            x-on:keydown.escape.window="if (show) close()"
            x-on:keydown.tab="trapFocus($event)"
            x-on:click.self="close()"
            class="fixed inset-0 z-[100] overflow-y-auto overscroll-contain bg-slate-950/60 p-4 sm:p-6"
            style="display: none;"
        >
            <div class="pointer-events-none flex min-h-full items-center justify-center">
                <div
                    x-ref="dialog"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="account-deletion-title"
                    aria-describedby="account-deletion-description"
                    x-on:close.stop="close()"
                    class="pointer-events-auto w-full max-w-lg rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-slate-700 dark:bg-slate-900"
                >
                    {{ $slot }}
                </div>
            </div>
        </div>
    @endteleport
</div>
