<?php

declare(strict_types=1);

use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Rivalex\Lingua\Contracts\BaseTranslationSource;
use Rivalex\Lingua\Contracts\TranslationRepository;
use Rivalex\Lingua\Database\DatabaseRepository;
use Rivalex\Lingua\Models\Translation;

beforeEach(function (): void {
    Translation::query()->delete();

    Translation::factory()->core()->create(['group' => 'g', 'key' => 'plain', 'type' => 'text', 'text' => ['en' => 'Hello', 'it' => 'Ciao']]);
    Translation::factory()->core()->create(['group' => 'g', 'key' => 'rich', 'type' => 'html', 'text' => ['en' => '<b>Hi</b>', 'it' => '']]);
    Translation::factory()->core()->create(['group' => 'g', 'key' => 'md', 'type' => 'markdown', 'text' => ['en' => '# Hi', 'it' => '   ']]);
    Translation::factory()->vendor('acme')->create(['group' => 'pkg', 'key' => 'vend', 'type' => 'text', 'text' => ['en' => 'Vendor']]);
    Translation::factory()->core()->create(['group' => 'g', 'key' => 'nothing', 'type' => 'text', 'text' => null]);
    Translation::factory()->core()->create(['group' => 'g', 'key' => 'accent', 'type' => 'text', 'text' => ['en' => 'È stato', 'it' => 'È stato']]);

    $spaced = Translation::factory()->core()->create(['group' => 'g', 'key' => 'spaced', 'type' => 'text', 'text' => ['en' => 'Spaced', 'it' => 'Spaziato']]);
    DB::table($spaced->getTable())->where('id', $spaced->getKey())->update(['group_key' => 'g.  spaced   key']);

    Paginator::currentPageResolver(fn () => 1);
});

it('returns from all() the same lines as the model conversion', function (): void {
    $repository = new DatabaseRepository(app(BaseTranslationSource::class));

    $expected = Translation::orderBy('id')->get()->map(fn (Translation $m) => $repository->toLine($m))->all();

    expect($repository->all()->all())->toEqual($expected);
});

it('finds a non-ASCII value through the filtered listing', function (): void {
    $paginator = app(TranslationRepository::class)->paginate('en', 'è', '', false, 50);

    expect(collect($paginator->items())->map(fn ($line) => $line->key)->all())->toBe(['accent']);
});

it('returns the rows whose value is absent, empty or blank with onlyMissing', function (): void {
    $paginator = app(TranslationRepository::class)->paginate('it', '', '', true, 50);

    expect(collect($paginator->items())->map(fn ($line) => $line->key)->sort()->values()->all())
        ->toBe(['md', 'nothing', 'rich', 'vend']);
});

it('computes counts equal to the value derived from the models', function (): void {
    $byLocale = [];
    $total = 0;

    foreach (Translation::orderBy('id')->get() as $model) {
        $total++;
        foreach (array_keys($model->text ?? []) as $locale) {
            $byLocale[$locale] = ($byLocale[$locale] ?? 0) + 1;
        }
    }

    expect(app(TranslationRepository::class)->counts())->toEqual(['total' => $total, 'byLocale' => $byLocale]);
});
