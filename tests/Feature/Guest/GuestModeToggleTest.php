<?php

test('guest mode button is hidden and guest routes redirect to landing when disabled', function () {
    config(['app.guest_mode_enabled' => false]);

    $landing = $this->get(route('landing'));
    $landing->assertOk();
    $landing->assertDontSee(route('guest.home'), false);

    $guestRoutes = [
        'guest.home',
        'guest.keuangan.index',
        'guest.keuangan.statistik',
        'guest.keuangan.anggaran',
        'guest.jadwal.index',
        'guest.todolist.index',
        'guest.catatan.index',
        'guest.ipk.index',
        'guest.nilai-mutu.index',
    ];

    foreach ($guestRoutes as $routeName) {
        $this->get(route($routeName))->assertRedirect(route('landing'));
    }
});

test('guest mode button is shown and guest home responds ok when enabled', function () {
    config(['app.guest_mode_enabled' => true]);

    $landing = $this->get(route('landing'));
    $landing->assertOk();
    $landing->assertSee(route('guest.home'), false);

    $this->get(route('guest.home'))->assertOk();
});
