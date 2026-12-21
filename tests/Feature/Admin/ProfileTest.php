<?php

use App\Models\AffiliationRequest;
use App\Models\User;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Volt\Volt;

test('admin profile page is displayed with adjusted profile features', function () {
    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'account_status' => 'active',
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Admin',
        'affiliation_status' => 'verified',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.profile'))
        ->assertOk()
        ->assertSee('Profil Admin')
        ->assertSeeInOrder(['id="admin_name"', 'id="display_name"'], false)
        ->assertSee('Kewenangan broadcast')
        ->assertSee('UNIVERSITY - Universitas Admin')
        ->assertSeeVolt('profile.update-profile-details-form')
        ->assertSeeVolt('profile.update-password-form')
        ->assertDontSeeVolt('profile.update-affiliation-request-form')
        ->assertDontSeeVolt('profile.delete-user-form')
        ->assertDontSee('Hari Libur Rutin')
        ->assertDontSee('Hari Libur Nasional Otomatis');
});

test('admin can edit only their own account name independently of the display name', function () {
    $admin = User::factory()->create(['is_admin' => User::ADMIN_LEVEL_ADMIN, 'name' => 'Nama Lama']);
    $other = User::factory()->create();
    $before = $admin->fresh()->getRawOriginal();
    $this->actingAs($admin);

    $form = Volt::test('profile.update-profile-details-form', ['context' => 'admin'])
        ->assertSet('name', 'Nama Lama')
        ->set('name', "  Dwi O'Neil  ")
        ->set('display_name', 'Dwi')
        ->call('updateProfileDetails')
        ->assertHasNoErrors()
        ->assertDispatched('profile-details-updated', displayName: 'Dwi');

    $updated = $admin->fresh();
    expect($updated->name)->toBe("Dwi O'Neil")
        ->and($updated->profile->display_name)->toBe('Dwi')
        ->and($other->fresh()->name)->toBe($other->name);
    foreach (['email', 'email_verified_at', 'password', 'is_admin', 'affiliation_status'] as $field) {
        expect($updated->getRawOriginal($field))->toBe($before[$field]);
    }

    $form->set('display_name', '')
        ->set('name', 'Rani')
        ->call('updateProfileDetails')
        ->assertHasNoErrors()
        ->assertDispatched('profile-details-updated', displayName: 'Rani', initial: 'R');
    expect($admin->fresh()->profile->display_name)->toBeNull();
    $this->get(route('admin.profile'))->assertOk()->assertSee('Rani');
});

test('invalid admin name prevents profile changes', function (string $name) {
    $admin = User::factory()->create(['is_admin' => User::ADMIN_LEVEL_ADMIN]);
    $this->actingAs($admin);

    Volt::test('profile.update-profile-details-form', ['context' => 'admin'])
        ->set('name', $name)
        ->set('display_name', 'Unsaved')
        ->call('updateProfileDetails')
        ->assertHasErrors('name');

    expect($admin->fresh()->name)->toBe($admin->name)
        ->and($admin->fresh()->profile?->display_name)->not->toBe('Unsaved');
})->with(['   ', str_repeat('a', 256), '<b>Nama</b>', "Nama\nBaru"]);

test('workspace form ignores injected account name and cannot switch to admin', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $form = Volt::test('profile.update-profile-details-form')
        ->assertDontSee('id="admin_name"', false)
        ->set('name', 'Ignored')
        ->set('display_name', 'Nickname')
        ->call('updateProfileDetails')
        ->assertHasNoErrors();

    expect($user->fresh()->name)->toBe($user->name)
        ->and($user->fresh()->profile->display_name)->toBe('Nickname');
    expect(fn () => $form->set('context', 'admin'))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('admin access is checked again when saving', function () {
    $admin = User::factory()->create(['is_admin' => User::ADMIN_LEVEL_ADMIN]);
    $this->actingAs($admin);
    $form = Volt::test('profile.update-profile-details-form', ['context' => 'admin'])
        ->set('name', 'Denied');
    $admin->is_admin = User::ADMIN_LEVEL_USER;
    $admin->save();

    $form->call('updateProfileDetails')->assertForbidden();
    expect($admin->fresh()->name)->toBe($admin->name);
});

test('invalid display name does not partially rename the account', function () {
    $admin = User::factory()->create(['is_admin' => User::ADMIN_LEVEL_ADMIN]);
    $this->actingAs($admin);
    Volt::test('profile.update-profile-details-form', ['context' => 'admin'])
        ->set('name', 'Unsaved')
        ->set('display_name', str_repeat('a', 101))
        ->call('updateProfileDetails')
        ->assertHasErrors(['display_name' => 'max']);

    expect($admin->fresh()->name)->toBe($admin->name);
});

test('admin profile is opened from sidebar avatar instead of dedicated menu item', function () {
    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'account_status' => 'active',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.broadcasts.index'))
        ->assertOk()
        ->assertSee('href="'.route('admin.profile').'"', false)
        ->assertSee('Buka profil admin')
        ->assertDontSee('sidebar-link-text">Profil', false);
});

test('admin profile does not expose broadcast target while affiliation is pending', function () {
    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'account_status' => 'active',
        'affiliation_type' => null,
        'affiliation_name' => null,
        'affiliation_status' => 'pending',
    ]);

    AffiliationRequest::query()->create([
        'user_id' => $admin->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Pending Admin',
        'student_id_type' => 'nim',
        'student_id_number' => 'PENDING001',
        'status' => AffiliationRequest::STATUS_PENDING,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.profile'))
        ->assertOk()
        ->assertSeeVolt('profile.update-affiliation-request-form')
        ->assertSee('Pengajuan sedang menunggu review')
        ->assertSee('PENDING001')
        ->assertSee('Akun admin ini belum memiliki afiliasi terverifikasi.')
        ->assertDontSee('UNIVERSITY - Universitas Pending Admin');
});

test('admin profile treats verified status without affiliation data as unverified', function () {
    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'account_status' => 'active',
        'affiliation_type' => null,
        'affiliation_name' => null,
        'affiliation_template_id' => null,
        'student_id_type' => null,
        'student_id_number' => null,
        'affiliation_status' => 'verified',
        'affiliation_verified_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.profile'))
        ->assertOk()
        ->assertSeeVolt('profile.update-affiliation-request-form')
        ->assertSee('Belum diisi')
        ->assertSee('Menunggu review')
        ->assertDontSee('Afiliasi sudah terverifikasi')
        ->assertDontSee('Diverifikasi');
});

test('admin without affiliation request can submit affiliation from profile', function () {
    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'account_status' => 'active',
        'affiliation_type' => null,
        'affiliation_name' => null,
        'affiliation_status' => 'pending',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.profile'))
        ->assertOk()
        ->assertSeeVolt('profile.update-affiliation-request-form')
        ->assertSee('Submit Pengajuan');
});
