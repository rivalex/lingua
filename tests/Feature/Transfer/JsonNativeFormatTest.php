<?php

declare(strict_types=1);

use Livewire\Livewire;
use Rivalex\Lingua\Livewire\Export;

/*
 * The native JSON scope writes nested values (the whole text map of a line), which
 * only the JSON writer can hold. Any other format used to answer a 500.
 */

test('the native JSON scope with a non JSON format answers 422, not 500', function (): void {
    $response = $this->withoutMiddleware()->get(route('lingua.transfer.export', [
        'scope' => 'json_native',
        'filter' => 'all',
        'format' => 'csv',
        'includeVendor' => '0',
    ]));

    $response->assertStatus(422);
});

test('the native JSON scope with the JSON format is downloaded', function (): void {
    $response = $this->withoutMiddleware()->get(route('lingua.transfer.export', [
        'scope' => 'json_native',
        'filter' => 'all',
        'format' => 'json',
        'includeVendor' => '0',
    ]));

    $response->assertStatus(200);
    expect($response->streamedContent())->toBeJson();
});

test('choosing the native JSON scope selects JSON and offers only JSON', function (): void {
    $component = Livewire::test(Export::class)
        ->set('format', 'csv')
        ->set('scope', 'json_native')
        ->assertSet('format', 'json');

    expect(array_keys($component->instance()->availableFormats()))->toBe(['json']);
});

test('the other scopes keep every available format', function (): void {
    $component = Livewire::test(Export::class)->set('scope', 'multi_locale');

    expect($component->instance()->availableFormats())->toHaveKeys(['csv', 'json']);
});

test('the export refuses a non JSON format for the native JSON scope', function (): void {
    Livewire::test(Export::class)
        ->set('scope', 'json_native')
        ->set('format', 'csv')
        ->call('export')
        ->assertSet('errorMessage', 'Invalid or unavailable format selected.')
        ->assertNoRedirect();
});
