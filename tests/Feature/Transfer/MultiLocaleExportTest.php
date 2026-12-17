<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Rivalex\Lingua\Enums\LinguaType;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Support\TranslationLine;
use Rivalex\Lingua\Transfer\Enums\TransferFilter;
use Rivalex\Lingua\Transfer\Enums\TransferScope;
use Rivalex\Lingua\Transfer\RowMapper;
use Rivalex\Lingua\Transfer\TransferSchema;

/**
 * Build a multi-locale row for a line holding the given text map.
 *
 * @param  array<string, string>  $text
 * @param  list<string>  $locales
 * @return array<string, string>
 */
function multiLocaleRow(array $text, array $locales): array
{
    $line = new TranslationLine(
        group: 'auth',
        key: 'login',
        groupKey: 'auth.login',
        type: LinguaType::text,
        text: $text,
        isVendor: false,
        vendor: null,
    );

    return (new RowMapper)->lineToRow($line, 'en', TransferScope::multiLocale, null, TransferFilter::all, 'en', $locales);
}

/**
 * Download the multi-locale CSV and return its parsed rows (header first).
 *
 * @return list<list<string|null>>
 */
function downloadMultiLocaleCsv(object $test): array
{
    $body = $test->get(route('lingua.transfer.export', [
        'scope' => 'multi_locale',
        'filter' => 'all',
        'format' => 'csv',
        'targetLocale' => '',
        'includeVendor' => '0',
    ]))->streamedContent();

    return array_map('str_getcsv', array_values(array_filter(explode("\n", $body), fn (string $line): bool => $line !== '')));
}

describe('row mapper', function (): void {
    it('builds the row with the columns of the header', function (): void {
        $locales = ['en', 'fr', 'it'];
        $row = multiLocaleRow(['en' => 'Login', 'it' => 'Accedi'], $locales);

        expect(array_keys($row))->toBe(TransferSchema::buildHeaders('en', null, $locales, TransferScope::multiLocale))
            ->and($row[TransferSchema::targetHeader('fr')])->toBe('')
            ->and($row[TransferSchema::targetHeader('it')])->toBe('Accedi');
    });

    it('follows the order of the locale list', function (): void {
        $locales = ['en', 'fr', 'it'];
        $row = multiLocaleRow(['it' => 'Accedi', 'en' => 'Login'], $locales);

        expect(array_keys($row))->toBe(TransferSchema::buildHeaders('en', null, $locales, TransferScope::multiLocale))
            ->and(array_values($row))->toBe(['auth.login', 'text', 'Login', '', 'Accedi', '']);
    });

    it('never writes a locale outside the list', function (): void {
        $row = multiLocaleRow(['en' => 'Login', 'it' => 'Accedi'], ['en', 'fr']);

        expect($row)->not->toHaveKey(TransferSchema::targetHeader('it'))
            ->and(array_values($row))->not->toContain('Accedi');
    });
});

describe('export download', function (): void {
    beforeEach(function (): void {
        Language::factory()->create(['code' => 'fr', 'is_default' => false]);
        Language::factory()->create(['code' => 'it', 'is_default' => false]);
        $this->actingAs(new GenericUser(['id' => 1]));
    });

    it('puts every value under its own header when a language has no value', function (): void {
        Translation::create([
            'group' => 'test',
            'key' => 'multi_locale_gap',
            'type' => 'text',
            'text' => ['en' => 'English gap value', 'it' => 'Valore italiano gap'],
            'is_vendor' => false,
            'vendor' => null,
        ]);

        $rows = downloadMultiLocaleCsv($this);
        $header = array_shift($rows);
        $itIndex = array_search(TransferSchema::targetHeader('it'), $header, true);
        $frIndex = array_search(TransferSchema::targetHeader('fr'), $header, true);
        $found = array_values(array_filter($rows, fn (array $row): bool => in_array('Valore italiano gap', $row, true)));

        expect($rows)->not->toBeEmpty()
            ->and($found)->toHaveCount(1);

        foreach ($rows as $row) {
            expect($row)->toHaveCount(count($header));
        }

        expect($found[0][$itIndex])->toBe('Valore italiano gap')
            ->and($found[0][$frIndex])->toBe('');
    });

    it('writes only the allowed languages and keeps the cells aligned', function (): void {
        Gate::define('manage-lingua-locale', fn (GenericUser $user, string $locale): bool => $locale === 'fr');
        Translation::create([
            'group' => 'test',
            'key' => 'multi_locale_restricted',
            'type' => 'text',
            'text' => ['en' => 'English restricted value', 'fr' => 'Valeur francaise restreinte', 'it' => 'Valore italiano riservato'],
            'is_vendor' => false,
            'vendor' => null,
        ]);

        $body = $this->get(route('lingua.transfer.export', [
            'scope' => 'multi_locale',
            'filter' => 'all',
            'format' => 'csv',
            'targetLocale' => '',
            'includeVendor' => '0',
        ]))->streamedContent();

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $body), fn (string $line): bool => $line !== '')));
        $header = array_shift($rows);
        $frIndex = array_search(TransferSchema::targetHeader('fr'), $header, true);
        $found = array_values(array_filter($rows, fn (array $row): bool => in_array('Valeur francaise restreinte', $row, true)));

        expect($body)->not->toContain('Valore italiano riservato')
            ->and($rows)->not->toBeEmpty()
            ->and($found)->toHaveCount(1);

        foreach ($rows as $row) {
            expect($row)->toHaveCount(count($header));
        }

        expect($found[0][$frIndex])->toBe('Valeur francaise restreinte');
    });
});
