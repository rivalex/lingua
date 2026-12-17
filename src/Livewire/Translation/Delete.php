<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Livewire\Translation;

use Flux\Flux;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Rivalex\Lingua\Contracts\TranslationRepository;
use Rivalex\Lingua\Enums\LinguaType;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Support\LocaleAuthorizer;
use Rivalex\Lingua\Support\TranslationLine;
use Rivalex\Lingua\Traits\AuthorizesLingua;
use Rivalex\Lingua\Traits\ModalsConfirm;

final class Delete extends Component
{
    use AuthorizesLingua;
    use ModalsConfirm;

    #[Locked]
    public string $currentLocale;

    #[Locked]
    public string $localName;

    #[Locked]
    public string $translationIdentity = '';

    #[Locked]
    public string $deleteAction;

    #[Locked]
    public string $deleteHeader;

    #[Locked]
    public bool $isDefaultLocale;

    #[Computed]
    public function line(): TranslationLine
    {
        $parts = explode('|', $this->translationIdentity, 4);
        $isVendor = ($parts[2] ?? '0') === '1';
        $vendor = (($parts[3] ?? '') !== '') ? $parts[3] : null;

        $found = $this->translationIdentity === ''
            ? null
            : app(TranslationRepository::class)->find($parts[0], $parts[1] ?? '', $isVendor, $vendor);

        return $found
            ?? new TranslationLine(
                group: $parts[0],
                key: $parts[1] ?? '',
                groupKey: $parts[0].'.'.($parts[1] ?? ''),
                type: LinguaType::text,
                text: [],
                isVendor: $isVendor,
                vendor: $vendor,
            );
    }

    public function mount(): void
    {
        if ($this->translationIdentity === '') {
            // Page-level modal: the line is assigned later by open().
            $this->modalName = 'translation-delete-modal';
        }

        $this->isDefaultLocale = $this->currentLocale === linguaDefaultLocale();
        $this->localName = Language::where('code', $this->currentLocale)->first()?->name ?? $this->currentLocale;
        if ($this->isDefaultLocale) {
            $this->deleteHeader = __('lingua::lingua.translations.delete.header');
            $this->confirm = __('lingua::lingua.translations.delete.confirm');
            $this->deleteAction = __('lingua::lingua.translations.delete.action');
        } else {
            $this->deleteHeader = __('lingua::lingua.translations.delete.header_locale', ['locale' => e(Str::upper($this->localName))]);
            $this->confirm = __('lingua::lingua.translations.delete.confirm_locale', ['locale' => Str::upper($this->localName)]);
            $this->deleteAction = __('lingua::lingua.translations.delete.action_translation_locale', ['locale' => e($this->localName)]);
        }
    }

    /**
     * Open the page-level modal on the line named by a row. The identity is checked
     * before it is assigned and is never taken from the client state.
     */
    #[On('lingua-translation-delete')]
    public function open(string $identity): void
    {
        abort_unless(Language::where('code', $this->currentLocale)->exists(), 404);

        $parts = explode('|', $identity, 4);
        $vendor = (($parts[3] ?? '') !== '') ? $parts[3] : null;
        $line = app(TranslationRepository::class)->find($parts[0], $parts[1] ?? '', ($parts[2] ?? '0') === '1', $vendor);
        abort_if($line === null, 404);
        app(LocaleAuthorizer::class)->authorize($this->currentLocale);

        $this->reset('control');
        $this->resetValidation();

        if ($line->isVendor) {
            $this->dispatch('vendor_translation_protected');

            return;
        }

        $this->translationIdentity = $identity;
        unset($this->line);

        Flux::modal($this->modalName)->show();
    }

    public function deleteTranslation(): void
    {
        abort_unless(Language::where('code', $this->currentLocale)->exists(), 404);

        $parts = explode('|', $this->translationIdentity, 4);
        $vendor = (($parts[3] ?? '') !== '') ? $parts[3] : null;
        abort_if(
            app(TranslationRepository::class)->find($parts[0], $parts[1] ?? '', ($parts[2] ?? '0') === '1', $vendor) === null,
            404,
        );
        app(LocaleAuthorizer::class)->authorize($this->currentLocale);

        $isDefaultLocale = $this->currentLocale === linguaDefaultLocale();

        // The default language changed since the modal was mounted: the wording the user confirmed is stale.
        if ($isDefaultLocale !== $this->isDefaultLocale) {
            $this->closeModal();
            $this->dispatch('translation_delete_fail');
            $this->addError('deleteTranslationError', __('lingua::lingua.translations.delete.stale'));

            return;
        }

        if ($this->line->isVendor) {
            $this->closeModal();
            $this->dispatch('vendor_translation_protected');

            return;
        }

        $this->validateConfirmControl();

        try {
            $this->closeModal();
            $repo = app(TranslationRepository::class);
            if ($isDefaultLocale) {
                $repo->deleteKey($this->line);
                $this->dispatch('translation_deleted');
                $this->dispatch('refreshTranslationsTableDefaults');
            } else {
                $repo->forgetLocale($this->line, $this->currentLocale);
                $this->dispatch('translation_locale_deleted');
                $this->dispatch('refreshTranslationRow.'.$this->translationIdentity);
            }
        } catch (\Exception $e) {
            $this->closeModal();
            if ($isDefaultLocale) {
                $this->dispatch('translation_delete_fail');
            } else {
                $this->dispatch('translation_locale_delete_fail');
            }
            Log::error('Translation delete failed! {error}', ['error' => $e->getMessage()]);
        }
    }

    public function render()
    {
        return view('lingua::translation.delete');
    }
}
