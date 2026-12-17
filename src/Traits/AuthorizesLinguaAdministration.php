<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Traits;

use Rivalex\Lingua\Support\LocaleAuthorizer;

/**
 * Adds to AuthorizesLingua for the components that affect every language (the
 * Languages and Settings pages and their parts): the per-locale ability must allow
 * every installed language. It is used together with AuthorizesLingua, never alone,
 * and checks on boot, every call, every update and every render, like it does.
 * When the per-locale ability is not defined, nothing changes.
 */
trait AuthorizesLinguaAdministration
{
    public function bootAuthorizesLinguaAdministration(): void
    {
        app(LocaleAuthorizer::class)->authorizeAll();
    }

    /**
     * Livewire passes the named arguments methodName, params, returnEarly and metadata.
     */
    public function callAuthorizesLinguaAdministration(mixed ...$arguments): void
    {
        app(LocaleAuthorizer::class)->authorizeAll();
    }

    /**
     * Livewire passes the property path and the new value.
     */
    public function updatingAuthorizesLinguaAdministration(mixed ...$arguments): void
    {
        app(LocaleAuthorizer::class)->authorizeAll();
    }

    /**
     * Livewire passes the named arguments view and data, before the component is rendered.
     */
    public function renderingAuthorizesLinguaAdministration(mixed ...$arguments): void
    {
        app(LocaleAuthorizer::class)->authorizeAll();
    }
}
