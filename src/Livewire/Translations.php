<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Livewire;

use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Rivalex\Lingua\Contracts\TranslationRepository;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Support\LocaleAuthorizer;
use Rivalex\Lingua\Traits\AuthorizesLingua;

#[Title('Translations Manager')]
final class Translations extends Component
{
    use AuthorizesLingua;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'p', except: 10)]
    public int $perPage = 10;

    #[Url(as: 'g', except: '')]
    public string $group = '';

    #[Url(as: 'm', except: false)]
    public bool $showOnlyMissing = false;

    #[Locked]
    public ?Language $language = null;

    #[Locked]
    public array $availableLocale = [];

    public string $currentLocale;

    #[Locked]
    public array $availableGroups = [];

    public function mount(?string $locale = null): void
    {
        // q/p/g/m are bound by the #[Url] attributes - no manual request()
        // re-reading. The previous request('m', false) assigned a string to a
        // typed bool property, a fatal TypeError under strict_types with ?m=1.
        $this->setDefaults();

        $requested = $locale !== null ? Language::where('code', $locale)->first() : null;

        if ($requested !== null) {
            app(LocaleAuthorizer::class)->authorize($requested->code);
            $this->language = $requested;
        } else {
            // No locale, or a code that does not exist: use the default language when the
            // user may manage it, else the first language the user may manage.
            $code = array_key_exists(linguaDefaultLocale(), $this->availableLocale)
                ? linguaDefaultLocale()
                : array_key_first($this->availableLocale);

            if ($code === null) {
                throw new AuthorizationException;
            }

            $this->language = Language::where('code', (string) $code)->first();
        }

        $this->currentLocale = $this->language?->code ?? linguaDefaultLocale();
    }

    protected function setDefaults(): void
    {
        $active = Language::query()->active()->pluck('native', 'code')->toArray();
        $allowed = app(LocaleAuthorizer::class)->filter(array_map('strval', array_keys($active)));
        $this->availableLocale = array_intersect_key($active, array_flip($allowed));
        $this->availableGroups = app(TranslationRepository::class)->groups();
    }

    #[On('refreshTranslationsTableDefaults')]
    public function refreshTranslationsTableDefaults(): void
    {
        $this->setDefaults();
        $this->forceRender();
    }

    public function updatedCurrentLocale(): void
    {
        if (! Language::query()->active()->where('code', $this->currentLocale)->exists()
            || ! app(LocaleAuthorizer::class)->allows($this->currentLocale)) {
            $this->currentLocale = $this->language?->code ?? linguaDefaultLocale();

            return;
        }

        $this->reset('showOnlyMissing');
        $params = array_filter([
            'locale' => $this->currentLocale,
            'q' => $this->search ?: null,
            'g' => $this->group ?: null,
        ]);
        $route = config('lingua.links.translations.route', 'lingua.translations');
        $this->redirect(route($route, $params), (bool) config('lingua.navigate', false));
    }

    public function updatedGroup(): void
    {
        $this->resetPage();
        $this->dispatch('updateTranslationGroup', $this->group);
    }

    /**
     * Creating a key changes the default language's entry, so it needs the ability on it.
     */
    #[Computed]
    public function canCreateKeys(): bool
    {
        return app(LocaleAuthorizer::class)->allows(linguaDefaultLocale());
    }

    #[Computed]
    public function translations()
    {
        return app(TranslationRepository::class)->paginate(
            locale: $this->currentLocale,
            search: $this->search,
            group: $this->group,
            onlyMissing: $this->showOnlyMissing,
            // Clamp here so every entry point (URL, wire:model) is bounded.
            perPage: max(1, min($this->perPage, 100)),
        );
    }

    public function render()
    {
        $view = view('lingua::translations');
        $layout = config('lingua.layout');

        return $layout ? $view->layout($layout) : $view;
    }
}
