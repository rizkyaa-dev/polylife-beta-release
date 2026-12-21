<?php

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;

test('web profiles store only encrypted phone and month-day with a readable year', function (string $context) {
    $user = User::factory()->create([
        'is_admin' => $context === 'admin' ? User::ADMIN_LEVEL_ADMIN : User::ADMIN_LEVEL_USER,
    ]);
    $this->actingAs($user);

    Volt::test('profile.update-profile-details-form', compact('context'))
        ->set('phone', '081234567890')
        ->set('date_of_birth', '2000-02-29')
        ->call('updateProfileDetails')
        ->assertHasNoErrors();

    $row = DB::table('user_profiles')->where('user_id', $user->id)->first();
    expect($row->phone)->toBeNull()
        ->and($row->date_of_birth)->toBeNull()
        ->and($row->birth_year)->toBe(2000)
        ->and(Crypt::decryptString($row->phone_encrypted))->toBe('081234567890')
        ->and(Crypt::decryptString($row->birth_month_day_encrypted))->toBe('02-29');
    expect($user->fresh()->profile->toArray())->not->toHaveKeys([
        'phone', 'date_of_birth', 'phone_encrypted', 'birth_month_day_encrypted', 'birth_year',
    ]);

    $this->actingAs($user->fresh());
    Volt::test('profile.update-profile-details-form', compact('context'))
        ->assertSet('phone', '081234567890')
        ->assertSet('date_of_birth', '2000-02-29');
})->with(['workspace', 'admin']);

test('legacy profile fields survive conversion, retries, and rollback', function () {
    $user = User::factory()->create();
    DB::table('user_profiles')->insert([
        'user_id' => $user->id,
        'phone' => '00123456',
        'date_of_birth' => '1996-02-29 00:00:00',
    ]);
    $migration = require database_path('migrations/2026_12_21_160001_encrypt_existing_profile_fields.php');
    $query = DB::table('user_profiles')->where('user_id', $user->id);
    expect($user->fresh()->profile->phone)->toBe('00123456')
        ->and($user->fresh()->profile->date_of_birth->toDateString())->toBe('1996-02-29');

    $migration->up();
    $row = $query->first();
    expect($row->phone)->toBeNull()
        ->and($row->date_of_birth)->toBeNull()
        ->and($row->birth_year)->toBe(1996)
        ->and($user->fresh()->profile->phone)->toBe('00123456')
        ->and($user->fresh()->profile->date_of_birth->toDateString())->toBe('1996-02-29');
    $migration->up();
    expect($query->first())->toEqual($row);

    $user->fresh()->profile->update(['phone' => '+62899', 'date_of_birth' => '2001-12-09']);
    $migration->down();
    expect($query->first()->phone)->toBe('+62899')
        ->and($query->first()->date_of_birth)->toBe('2001-12-09');
    $migration->up();
    expect($user->fresh()->profile->date_of_birth->toDateString())->toBe('2001-12-09');
});

test('corrupt encrypted profile values never fall back to plaintext', function (string $column, string $field) {
    $user = User::factory()->create();
    $user->profile()->create(['phone' => '081234', 'date_of_birth' => '1998-01-02']);
    DB::table('user_profiles')->where('user_id', $user->id)->update([$column => 'invalid']);

    expect(fn () => $user->fresh()->profile->{$field})->toThrow(DecryptException::class);
})->with([['phone_encrypted', 'phone'], ['birth_month_day_encrypted', 'date_of_birth']]);
