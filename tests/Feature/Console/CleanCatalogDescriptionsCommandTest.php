<?php

use App\Models\TyreModel;

/**
 * `php artisan catalog:clean-descriptions [--dry-run]` — one-off clean-up of
 * descriptions imported before the importer learnt to handle the export's
 * literal `\n` line-break codes.
 */
it('cleans descriptions that carry line-break codes and leaves clean ones alone', function () {
    $dirty = TyreModel::factory()->create(['description' => 'Great grip.\n\nQuiet <b>ride</b>.']);
    $clean = TyreModel::factory()->create(['description' => 'Already fine.']);
    $none = TyreModel::factory()->create(['description' => null]);

    $this->artisan('catalog:clean-descriptions')
        ->expectsOutputToContain('Checked 2 description(s): 1 cleaned.')
        ->assertSuccessful();

    expect($dirty->fresh()->description)->toBe("Great grip.\n\nQuiet ride.")
        ->and($clean->fresh()->description)->toBe('Already fine.')
        ->and($none->fresh()->description)->toBeNull();
});

it('changes nothing with --dry-run', function () {
    $dirty = TyreModel::factory()->create(['description' => 'One.\nTwo.']);

    $this->artisan('catalog:clean-descriptions', ['--dry-run' => true])
        ->expectsOutputToContain('1 would be cleaned.')
        ->assertSuccessful();

    expect($dirty->fresh()->description)->toBe('One.\nTwo.');
});

it('is safe to run twice', function () {
    TyreModel::factory()->create(['description' => 'A.\nB.']);

    $this->artisan('catalog:clean-descriptions')->assertSuccessful();
    $this->artisan('catalog:clean-descriptions')
        ->expectsOutputToContain('0 cleaned.')
        ->assertSuccessful();
});
