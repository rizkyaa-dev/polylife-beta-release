<?php

use App\Models\User;
use App\Support\Security\EmailValidation;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';
    public string $middle_name = '';

    /**
     * Handle an incoming registration request.
     */
    public function register(): void
    {
        $limit = max(1, (int) config('security.rate_limit.attempt_limit', 1));
        $decay = max(1, (int) config('security.rate_limit.attempt_decay', 60));
        $throttleKey = Str::transliterate('register|'.request()->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, $limit)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'email' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }

        $userAgent = strtolower((string) request()->userAgent());
        $blockedAgents = array_filter(array_map('trim', (array) config('security.registration.blocked_agents', [])));
        foreach ($blockedAgents as $agent) {
            if ($agent !== '' && str_contains($userAgent, strtolower($agent))) {
                RateLimiter::hit($throttleKey, $decay);

                throw ValidationException::withMessages([
                    'email' => 'Permintaan pendaftaran tidak valid.',
                ]);
            }
        }

        if ($this->middle_name !== '') {
            RateLimiter::hit($throttleKey, $decay);

            throw ValidationException::withMessages([
                'email' => 'Permintaan pendaftaran tidak valid.',
            ]);
        }

        try {
            $validated = $this->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => EmailValidation::rules(lowercase: true, extraRules: ['unique:'.User::class]),
                'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
            ]);
        } catch (ValidationException $e) {
            RateLimiter::hit($throttleKey, $decay);

            throw $e;
        }

        RateLimiter::hit($throttleKey, $decay);

        $validated['password'] = Hash::make($validated['password']);
        
        // Map 'name' to the correct database fields
        $userData = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ];

        $user = User::create($userData);

        try {
            event(new Registered($user));
            Session::flash('status', 'Akun berhasil dibuat. Silakan cek email untuk verifikasi, lalu login kembali.');
        } catch (\Throwable $e) {
            report($e);
            Session::flash('status', 'Akun berhasil dibuat. Email verifikasi belum dapat dikirim. Silakan login dan kirim ulang verifikasi.');
        }

        $this->redirect(route('login', absolute: false), navigate: true);
    }
}; ?>

<div class="space-y-10">
    <div class="space-y-3">
        <div class="inline-flex items-center gap-2 rounded-[14px] border-2 border-[#2B2250]/20 bg-white px-4 py-1 text-xs font-semibold uppercase tracking-[0.35em] text-[#6D6797] dark:border-white/30 dark:bg-[#140F2B] dark:text-[#B6B0EC]">
            <span class="h-2 w-2 bg-[#F49CC8] dark:bg-[#B598FF]"></span>
            Daftar
        </div>
        <h2 class="text-3xl font-bold text-[#2D2D3C] dark:text-white">Bangun akun PolyLife kamu</h2>
        <p class="text-base text-[#6D6797] dark:text-[#C7C2EE]">
            Atur tugas, catatan, dan arus keuangan dalam satu ruang kerja yang terorganisir!!
        </p>
    </div>

    <form wire:submit="register" class="space-y-6">
        <div class="hidden" aria-hidden="true">
            <label for="middle_name">Middle Name</label>
            <input wire:model="middle_name" id="middle_name" type="text" name="middle_name" tabindex="-1" autocomplete="off" />
        </div>
        <div class="space-y-2">
            <label for="name" class="text-sm font-semibold text-[#4C4C63] dark:text-[#D7D3FF]">{{ __('Name') }}</label>
            <input
                wire:model="name"
                id="name"
                type="text"
                name="name"
                required
                autofocus
                autocomplete="name"
                placeholder="Nama lengkap"
                class="auth-input" />
            @error('name')
                <p class="text-sm text-rose-500">{{ $message }}</p>
            @enderror
        </div>

        <div class="space-y-2">
            <label for="email" class="text-sm font-semibold text-[#4C4C63] dark:text-[#D7D3FF]">{{ __('Email') }}</label>
            <input
                wire:model="email"
                id="email"
                type="email"
                name="email"
                required
                autocomplete="username"
                placeholder="nama@kampus.ac.id"
                class="auth-input" />
            @error('email')
                <p class="text-sm text-rose-500">{{ $message }}</p>
            @enderror
        </div>

        <div class="space-y-2">
            <label for="password" class="text-sm font-semibold text-[#4C4C63] dark:text-[#D7D3FF]">{{ __('Password') }}</label>
            <input
                wire:model="password"
                id="password"
                type="password"
                name="password"
                required
                autocomplete="new-password"
                placeholder="Minimal 8 karakter"
                class="auth-input" />
            @error('password')
                <p class="text-sm text-rose-500">{{ $message }}</p>
            @enderror
        </div>

        <div class="space-y-2">
            <label for="password_confirmation" class="text-sm font-semibold text-[#4C4C63] dark:text-[#D7D3FF]">{{ __('Confirm Password') }}</label>
            <input
                wire:model="password_confirmation"
                id="password_confirmation"
                type="password"
                name="password_confirmation"
                required
                autocomplete="new-password"
                placeholder="Ulangi password"
                class="auth-input" />
            @error('password_confirmation')
                <p class="text-sm text-rose-500">{{ $message }}</p>
            @enderror
        </div>

        <button
            type="submit"
            class="inline-flex w-full items-center justify-center rounded-[18px] border-2 border-[#2B2250] bg-[#8181FF] px-4 py-3 text-base font-semibold uppercase tracking-wide text-white shadow-[5px_5px_0_0_#2B2250] transition hover:-translate-y-0.5 hover:-translate-x-0.5 hover:shadow-[7px_7px_0_0_#2B2250] focus:outline-none focus:ring-2 focus:ring-[#F9A8D4] dark:border-[#0B0718] dark:bg-[#6A5BFF] dark:shadow-[5px_5px_0_0_rgba(5,3,12,0.9)] dark:focus:ring-[#F49CC8]/60">
            {{ __('Register') }}
        </button>
    </form>

    <p class="text-center text-sm text-[#6D6797] dark:text-[#C7C2EE]">
        {{ __('Already registered?') }}
        <a
            href="{{ route('login') }}"
            wire:navigate
            class="font-semibold text-[#8181FF] underline decoration-dashed underline-offset-4 hover:text-[#5A57C9] dark:text-[#B598FF] dark:hover:text-[#E1D6FF]">
            {{ __('Log in') }}
        </a>
    </p>
</div>
