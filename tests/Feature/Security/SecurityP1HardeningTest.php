<?php

use App\Models\AdminAssignment;
use App\Models\AffiliationRequest;
use App\Models\AffiliationTemplate;
use App\Models\User;
use App\Queries\Broadcast\BroadcastTargetOptionsQuery;

test('POL-SEC-05: approving an affiliation transfer for an admin revokes stale active assignments for the former affiliation', function () {
    $templateA = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Lama A',
        'is_active' => true,
    ]);
    $templateB = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Baru B',
        'is_active' => true,
    ]);

    $superAdmin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
        'role' => 'super_admin',
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'role' => 'admin',
        'account_status' => 'active',
        'email_verified_at' => now(),
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'affiliation_status' => 'verified',
        'affiliation_verified_at' => now(),
        'affiliation_verified_by' => $superAdmin->id,
    ]);

    AdminAssignment::query()->create([
        'user_id' => $admin->id,
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'status' => 'active',
        'assigned_by' => $superAdmin->id,
        'assigned_at' => now(),
    ]);

    $request = AffiliationRequest::query()->create([
        'user_id' => $admin->id,
        'affiliation_template_id' => $templateB->id,
        'affiliation_type' => $templateB->affiliation_type,
        'affiliation_name' => $templateB->affiliation_name,
        'student_id_type' => 'nim',
        'student_id_number' => 'MOVE001',
        'status' => AffiliationRequest::STATUS_PENDING,
    ]);

    $this->actingAs($superAdmin)
        ->patch(route('endmin.affiliations.requests.approve', $request), [
            'affiliation_template_id' => $templateB->id,
        ])
        ->assertRedirect(route('endmin.affiliations.index'));

    $oldAssignment = AdminAssignment::query()
        ->where('user_id', $admin->id)
        ->where('affiliation_name', $templateA->affiliation_name)
        ->first();
    $newAssignment = AdminAssignment::query()
        ->where('user_id', $admin->id)
        ->where('affiliation_name', $templateB->affiliation_name)
        ->first();

    expect($oldAssignment?->status)->toBe('revoked')
        ->and($newAssignment?->status)->toBe('active');

    $targetOptions = app(BroadcastTargetOptionsQuery::class)->forActor($admin->fresh());
    expect(collect($targetOptions['targetOptions'])->pluck('affiliation_name')->all())
        ->toBe([$templateB->affiliation_name]);
});

test('POL-SEC-05: endmin batch unverify revokes active admin assignments', function () {
    $templateA = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Batch Unverify',
        'is_active' => true,
    ]);

    $superAdmin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
        'role' => 'super_admin',
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'role' => 'admin',
        'account_status' => 'active',
        'email_verified_at' => now(),
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'affiliation_status' => 'verified',
        'affiliation_verified_at' => now(),
        'affiliation_verified_by' => $superAdmin->id,
    ]);

    AdminAssignment::query()->create([
        'user_id' => $admin->id,
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'status' => 'active',
        'assigned_by' => $superAdmin->id,
        'assigned_at' => now(),
    ]);

    $this->actingAs($superAdmin)
        ->post(route('endmin.affiliations.extend.batch', ['affiliationName' => $templateA->affiliation_name, 'type' => $templateA->affiliation_type]), [
            'action' => 'unverify',
            'user_ids' => [$admin->id],
        ])
        ->assertSessionHasNoErrors();

    expect(AdminAssignment::query()->where('user_id', $admin->id)->where('status', 'active')->count())->toBe(0);
    expect(app(BroadcastTargetOptionsQuery::class)->forActor($admin->fresh())['targetOptions'])->toBe([]);
});

test('POL-SEC-05: banning an admin via UpdateManagedUser without changing affiliation revokes active admin assignments', function () {
    $templateA = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Ban Admin',
        'is_active' => true,
    ]);

    $superAdmin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
        'role' => 'super_admin',
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'role' => 'admin',
        'account_status' => 'active',
        'email_verified_at' => now(),
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'affiliation_status' => 'verified',
        'affiliation_verified_at' => now(),
        'affiliation_verified_by' => $superAdmin->id,
    ]);

    AdminAssignment::query()->create([
        'user_id' => $admin->id,
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'status' => 'active',
        'assigned_by' => $superAdmin->id,
        'assigned_at' => now(),
    ]);

    $this->actingAs($superAdmin)
        ->put(route('endmin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'email_verified' => '1',
            'account_status' => 'banned',
            'ban_reason_code' => 'policy_violation',
            'ban_reason_text' => 'Pelanggaran aturan.',
            'affiliation_template_id' => $templateA->id,
            'affiliation_type' => $templateA->affiliation_type,
            'affiliation_name' => $templateA->affiliation_name,
            'affiliation_status' => 'verified',
        ])
        ->assertSessionHasNoErrors();

    expect(AdminAssignment::query()->where('user_id', $admin->id)->where('status', 'active')->count())->toBe(0);
    expect(app(BroadcastTargetOptionsQuery::class)->forActor($admin->fresh())['targetOptions'])->toBe([]);
});

test('POL-SEC-05: broadcast target options query enforces current verified affiliation even if a legacy stale active assignment exists', function () {
    $templateA = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Legacy A',
        'is_active' => true,
    ]);
    $templateB = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Aktif B',
        'is_active' => true,
    ]);

    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'role' => 'admin',
        'account_status' => 'active',
        'email_verified_at' => now(),
        'affiliation_template_id' => $templateB->id,
        'affiliation_type' => $templateB->affiliation_type,
        'affiliation_name' => $templateB->affiliation_name,
        'affiliation_status' => 'verified',
        'affiliation_verified_at' => now(),
    ]);

    AdminAssignment::query()->create([
        'user_id' => $admin->id,
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'status' => 'active',
        'assigned_at' => now()->subDays(10),
    ]);
    AdminAssignment::query()->create([
        'user_id' => $admin->id,
        'affiliation_template_id' => $templateB->id,
        'affiliation_type' => $templateB->affiliation_type,
        'affiliation_name' => $templateB->affiliation_name,
        'status' => 'active',
        'assigned_at' => now(),
    ]);

    $targetOptions = app(BroadcastTargetOptionsQuery::class)->forActor($admin);
    expect(collect($targetOptions['targetOptions'])->pluck('affiliation_name')->all())
        ->toBe([$templateB->affiliation_name]);
});
