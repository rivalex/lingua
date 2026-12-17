<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Livewire\Translation;

use Closure;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Rivalex\Lingua\Contracts\TranslationRepository;
use Rivalex\Lingua\Enums\LinguaType;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Support\HtmlSanitizer;
use Rivalex\Lingua\Support\LocaleAuthorizer;
use Rivalex\Lingua\Support\TranslationLine;
use Rivalex\Lingua\Support\TranslationValuePolicy;
use Rivalex\Lingua\Traits\AuthorizesLingua;

final class Row extends Component
{
    use AuthorizesLingua;

    #[Locked]
    public string $currentLocale;

    #[Locked]
    public string $translationIdentity;

    #[Locked]
    public string $key;

    #[Validate]
    public string $value = '';

    #[Locked]
    public string $defaultValue = '';

    #[Locked]
    public string $translationType = '';

    #[Locked]
    public bool $fileMode = false;

    /**
     * The line handed over by the page for this request only. Private, so it is never
     * sent to the client: later requests re-read the line from the repository.
     */
    private ?TranslationLine $mountedLine = null;

    /**
     * Re-fetch the TranslationLine from the repository using the stable identity.
     * Falls back to a stub when the key has just been deleted (between dispatches).
     */
    #[Computed]
    public function line(): TranslationLine
    {
        $parts = explode('|', $this->translationIdentity, 4);
        $isVendor = ($parts[2] ?? '0') === '1';
        $vendor = (($parts[3] ?? '') !== '') ? $parts[3] : null;

        return app(TranslationRepository::class)->find($parts[0], $parts[1], $isVendor, $vendor)
            ?? new TranslationLine(
                group: $parts[0],
                key: $parts[1],
                groupKey: $parts[0].'.'.$parts[1],
                type: LinguaType::text,
                text: [],
                isVendor: $isVendor,
                vendor: $vendor,
            );
    }

    protected function rules(): array
    {
        return [
            'currentLocale' => 'sometimes|string',
            'value' => [
                'required_if:currentLocale,'.linguaDefaultLocale(),
                'string',
                'min:1',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $line = $this->line;
                    $error = TranslationValuePolicy::assertAcceptable(
                        $this->fileMode ? LinguaType::text : $line->type,
                        $line->group,
                        $line->key,
                        (string) $value,
                    );
                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
        ];
    }

    public function validationAttributes(): array
    {
        return [
            'value' => $this->fileMode
                ? __('lingua::lingua.translations.attributes.text_value')
                : match ($this->line->type->value) {
                    'text' => __('lingua::lingua.translations.attributes.text_value'),
                    'html' => __('lingua::lingua.translations.attributes.html_value'),
                    'markdown' => __('lingua::lingua.translations.attributes.md_value'),
                },
        ];
    }

    /**
     * $line is untyped on purpose: on Laravel 12 the container resolves a class-typed mount
     * parameter that is not passed instead of using its default, and TranslationLine cannot
     * be built from the container.
     */
    public function mount(mixed $line = null): void
    {
        if ($line instanceof TranslationLine && $line->identity() === $this->translationIdentity) {
            $this->mountedLine = $line;
        }

        $this->fileMode = linguaIsFileMode();
        $this->setDefaults();
    }

    protected function setDefaults(): void
    {
        unset($this->line);
        $line = $this->mountedLine ?? $this->line;
        $this->value = $line->value($this->currentLocale);
        $rawDefault = $line->value(linguaDefaultLocale());
        // SECURITY: the html preview is rendered with {!! !!} in the view.
        // strip_tags() kept attributes (onerror, javascript: URIs) on allowed
        // tags - a stored XSS vector. HtmlSanitizer whitelists tags AND attributes.
        $this->defaultValue = (! $this->fileMode && $line->type->value === 'html')
            ? HtmlSanitizer::sanitize($rawDefault)
            : $rawDefault;
        $this->translationType = $this->fileMode ? LinguaType::text->value : $line->type->value;
    }

    #[On('refreshTranslationRow.{translationIdentity}')]
    public function refreshTranslationRow(): void
    {
        $this->setDefaults();
        $this->forceRender();
    }

    public function updatedValue(): void
    {
        $this->abortUnlessKnown();
        $this->validate();
        if (empty($this->value)) {
            return;
        }
        $testValue = trim(preg_replace('%<p(.*?)>|</p>%s', '', $this->value));
        $repo = app(TranslationRepository::class);
        if (empty($testValue)) {
            $this->reset('value');
            $this->validateOnly('value');
            if ($this->currentLocale !== linguaDefaultLocale() && ! $this->line->isVendor) {
                $repo->forgetLocale($this->line, $this->currentLocale);
                unset($this->line);
            }
        } else {
            $repo->setValue($this->line, $this->currentLocale, $this->value);
            unset($this->line);
        }
        $this->setDefaults();
        $this->dispatch('updateTranslationModal.'.$this->translationIdentity);
        $this->dispatch($this->line->groupKey.'_updated');
    }

    public function syncFromDefault(): void
    {
        $this->abortUnlessKnown();
        $this->value = $this->defaultValue;
        $this->updatedValue();
    }

    /**
     * Abort with a 404 when the locale or the translation identity does not exist.
     * The synthetic line built by line() is for rendering only, never for writes.
     * Every write path goes through it, so the per-locale check on the language also
     * covers replayed snapshots; identity and type change only on the default language,
     * so they need the ability on it.
     */
    protected function abortUnlessKnown(): void
    {
        abort_unless(Language::where('code', $this->currentLocale)->exists(), 404);

        $parts = explode('|', $this->translationIdentity, 4);
        $vendor = (($parts[3] ?? '') !== '') ? $parts[3] : null;
        abort_if(
            app(TranslationRepository::class)->find($parts[0], $parts[1] ?? '', ($parts[2] ?? '0') === '1', $vendor) === null,
            404,
        );

        app(LocaleAuthorizer::class)->authorize($this->currentLocale);
    }

    public function placeholder()
    {
        return <<<'HTML'
        <flux:table.row>
            <flux:table.cell>
                <flux:skeleton animate="shimmer">
                    <flux:skeleton.line/>
                </flux:skeleton>
            </flux:table.cell>
            <flux:table.cell>
                <flux:skeleton animate="shimmer">
                    <flux:skeleton.line/>
                </flux:skeleton>
            </flux:table.cell>
            <flux:table.cell>
                <flux:skeleton animate="shimmer">
                    <flux:skeleton.line/>
                </flux:skeleton>
            </flux:table.cell>
            <flux:table.cell align="center">
                <flux:skeleton animate="shimmer">
                    <flux:skeleton.line/>
                </flux:skeleton>
            </flux:table.cell>
        </flux:table.row>
        HTML;
    }

    public function render()
    {
        return view('lingua::translation.row', [
            'translation' => $this->mountedLine ?? $this->line,
        ]);
    }
}
