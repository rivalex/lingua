<?php

declare(strict_types=1);

use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Rivalex\Lingua\Contracts\TranslationRepository;
use Rivalex\Lingua\Livewire\Translation\Row;
use Rivalex\Lingua\Livewire\Translations;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;

beforeEach(function (): void {
    Translation::query()->delete();

    foreach (range(1, 30) as $i) {
        Translation::factory()->core()->create([
            'group' => $i % 2 === 0 ? 'alpha' : 'beta',
            'key' => 'key_'.$i,
            'text' => ['en' => 'value '.$i],
        ]);
    }
});

function listingPage(int $page, string $group = '', int $perPage = 10)
{
    Paginator::currentPageResolver(fn () => $page);

    return app(TranslationRepository::class)->paginate('en', '', $group, false, $perPage);
}

it('paginates the unfiltered listing in SQL with the same identities and order', function (int $page): void {
    $expected = Translation::orderBy('id')->get()->slice(($page - 1) * 10, 10)->pluck('group_key')->values()->all();

    $paginator = listingPage($page);

    expect(collect($paginator->items())->map(fn ($line) => $line->groupKey)->all())->toBe($expected)
        ->and($paginator->total())->toBe(30);
})->with([1, 3]);

it('paginates a group-scoped listing with the rows of that group only', function (int $page): void {
    $expected = Translation::where('group', 'alpha')->orderBy('id')->get()
        ->slice(($page - 1) * 10, 10)->pluck('group_key')->values()->all();

    $paginator = listingPage($page, 'alpha');

    expect(collect($paginator->items())->map(fn ($line) => $line->groupKey)->all())->toBe($expected)
        ->and($paginator->total())->toBe(15);
})->with([1, 2]);

it('hydrates at most one page of models for the unfiltered listing', function (): void {
    $hydrated = 0;
    Event::listen('eloquent.retrieved: '.Translation::class, function () use (&$hydrated): void {
        $hydrated++;
    });

    listingPage(1);

    expect($hydrated)->toBeLessThanOrEqual(10)->and($hydrated)->toBeGreaterThan(0);
});

it('runs the count query on language_lines once per Translations render', function (): void {
    $counts = 0;
    DB::listen(function ($query) use (&$counts): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'count(*)') && str_contains($sql, 'language_lines')) {
            $counts++;
        }
    });

    Livewire::test(Translations::class)->assertOk();

    expect($counts)->toBe(1);
});

it('renders one page-level update modal and one delete modal, none per row', function (): void {
    $html = Livewire::test(Translations::class)->html();

    expect(substr_count($html, 'data-modal="translation-update-modal"'))->toBe(1)
        ->and(substr_count($html, 'data-modal="translation-delete-modal"'))->toBe(1)
        ->and($html)->not->toContain('translation-update-modal-')
        ->and($html)->not->toContain('translation-delete-modal-');
});

it('runs no find() query on language_lines while rendering the Translations page', function (): void {
    $finds = 0;
    DB::listen(function ($query) use (&$finds): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'language_lines') && preg_match('/[`"]key[`"]\s*=\s*\?/', $sql) === 1) {
            $finds++;
        }
    });

    Livewire::test(Translations::class)->assertOk();

    expect($finds)->toBe(0);
});

it('renders one editor for a default-locale html row and none for a text row', function (): void {
    Translation::factory()->core()->create([
        'group' => 'editors', 'key' => 'default_html_row', 'type' => 'html', 'text' => ['en' => '<p>x</p>'],
    ]);
    Translation::factory()->core()->create([
        'group' => 'editors', 'key' => 'default_text_row', 'type' => 'text', 'text' => ['en' => 'x'],
    ]);

    $htmlRow = Livewire::test(Row::class, ['translationIdentity' => 'editors|default_html_row|0|', 'currentLocale' => 'en'])->html();
    $textRow = Livewire::test(Row::class, ['translationIdentity' => 'editors|default_text_row|0|', 'currentLocale' => 'en'])->html();

    expect(substr_count($htmlRow, 'x-data="tiptap('))->toBe(1)
        ->and(substr_count($textRow, 'x-data="tiptap('))->toBe(0);
});

it('renders one editor for an html row and none for a text row', function (): void {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);
    Translation::factory()->vendor('acme')->create([
        'group' => 'editors', 'key' => 'html_row', 'type' => 'html', 'text' => ['en' => '<p>x</p>'],
    ]);
    Translation::factory()->vendor('acme')->create([
        'group' => 'editors', 'key' => 'text_row', 'type' => 'text', 'text' => ['en' => 'x'],
    ]);

    $htmlComponent = Livewire::test(Row::class, ['translationIdentity' => 'editors|html_row|1|acme', 'currentLocale' => 'it']);
    $textComponent = Livewire::test(Row::class, ['translationIdentity' => 'editors|text_row|1|acme', 'currentLocale' => 'it']);
    $htmlRow = $htmlComponent->html();
    $textRow = $textComponent->html();

    expect(substr_count($htmlRow, 'x-data="tiptap('))->toBe(1)
        ->and(substr_count($textRow, 'x-data="tiptap('))->toBe(0)
        ->and($htmlRow)->not->toContain('update-translation-')
        ->and($htmlRow)->not->toContain('delete-translation-')
        ->and($textRow)->not->toContain('update-translation-')
        ->and($textRow)->not->toContain('delete-translation-');
});
