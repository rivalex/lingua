<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Tests\Fixtures;

use Livewire\Component;

/**
 * Test-only component: renders the locale of the request that renders it.
 */
final class LocaleProbeComponent extends Component
{
    public function ping(): void {}

    public function render(): string
    {
        return '<div>locale:{{ app()->getLocale() }}</div>';
    }
}
