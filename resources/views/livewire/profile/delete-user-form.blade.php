<?php

use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

new class extends Component
{
    public string $password = '';

    /**
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout): void
    {
        $this->validate([
            'password' => ['required', 'string', 'current_password'],
        ]);

        tap(Auth::user(), $logout(...))->delete();

        $this->redirect('/', navigate: true);
    }
}; ?>

<section class="space-y-6">
    <header class="space-y-1">
        <p class="text-xs font-semibold uppercase tracking-wide text-rose-500 dark:text-rose-300">Area berbahaya</p>
        <h2 class="text-xl font-semibold text-gray-900 dark:text-slate-100">
            Hapus akun
        </h2>

        <p class="text-sm text-gray-500 dark:text-slate-400">
            Setelah dihapus, akun dan data workspace terkait akan ikut terhapus permanen.
        </p>
    </header>

    <button type="button"
        class="inline-flex items-center justify-center rounded-xl bg-rose-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-rose-500"
        x-data=""
        x-on:click.prevent="$dispatch('open-modal', 'confirm-user-deletion')"
    >Hapus akun</button>

    <x-account-deletion-modal :show="$errors->isNotEmpty()">
        <form wire:submit="deleteUser" class="p-5 sm:p-6">

            <h2 id="account-deletion-title" class="text-lg font-semibold text-gray-900 dark:text-slate-100">
                Yakin ingin menghapus akun?
            </h2>

            <p id="account-deletion-description" class="mt-2 text-sm leading-6 text-gray-500 dark:text-slate-400">
                Masukkan password untuk mengonfirmasi penghapusan akun secara permanen.
            </p>

            <div class="mt-6">
                <x-input-label for="delete-account-password" value="Password saat ini" />

                <x-text-input
                    wire:model="password"
                    id="delete-account-password"
                    name="password"
                    type="password"
                    autocomplete="current-password"
                    class="mt-2 block w-full"
                    placeholder="Password"
                />

                <x-input-error :messages="$errors->get('password')" class="mt-2" />
            </div>

            <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <button type="button" x-on:click="$dispatch('close')" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">
                    Batal
                </button>

                <button type="submit" wire:loading.attr="disabled" wire:target="deleteUser" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-500 focus:outline-none focus:ring-2 focus:ring-rose-500 disabled:opacity-50">
                    Hapus akun
                </button>
            </div>
        </form>
    </x-account-deletion-modal>
</section>
