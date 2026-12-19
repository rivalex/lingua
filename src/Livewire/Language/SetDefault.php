<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Livewire\Language;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Component;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Traits\AuthorizesLingua;
use Rivalex\Lingua\Traits\AuthorizesLinguaAdministration;
use Rivalex\Lingua\Traits\ModalsConfirm;

final class SetDefault extends Component
{
    use AuthorizesLingua;
    use AuthorizesLinguaAdministration;
    use ModalsConfirm;

    public Language $language;

    public function mount(): void
    {
        $this->modalName = 'language-set-default-modal-'.$this->language->code;
        $this->confirm = Str::of(__('lingua::lingua.languages.default.confirm',
            ['language' => $this->language->name]))
            ->upper()->squish()->trim()->toString();
    }

    public function setDefaultLanguage(): void
    {
        $this->validateConfirmControl();
        try {
            app(Language::class)->setDefault($this->language);
            $this->dispatch('refreshLanguageRows');
            $this->dispatch('language_default_set');
            $this->closeModal();
        } catch (\Throwable $e) {
            $this->closeModal();
            $this->dispatch('language_default_set_fail');
            // Deprecated: kept for listeners of the former name, removed in the next major release.
            $this->dispatch('language_default_fail');
            $this->addError('setDefaultLanguage', $e->getMessage());
            Log::error('Set default language failed! {error}', ['error' => $e->getMessage()]);
        }
    }

    public function render()
    {
        return view('lingua::language.set-default');
    }
}
