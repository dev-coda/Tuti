<?php

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('defaults the FV minimum purchase amount to 100000', function () {
    expect(Setting::fvMinimumPurchaseAmount())->toBe(100000.0);
});

it('reads the configured FV minimum purchase amount', function () {
    Setting::updateOrCreate(
        ['key' => 'fv_min_amount'],
        ['name' => 'Mínimo FV', 'value' => '250000', 'show' => false]
    );

    expect(Setting::fvMinimumPurchaseAmount())->toBe(250000.0);
});
