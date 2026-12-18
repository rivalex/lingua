<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Tests\Fixtures;

/**
 * Test-only controller for localized routes. A class-based action (never a closure)
 * lets the same routes be compiled for the route cache cases.
 */
final class LocalizedPageController
{
    public function show(): string
    {
        return app()->getLocale().'|'.url()->current();
    }

    public function store(): string
    {
        return app()->getLocale();
    }

    public function flavor(string $flavor): string
    {
        return app()->getLocale().'|'.$flavor;
    }

    public function item(string $item): string
    {
        return app()->getLocale().'|'.$item.'|'.route('items.show', ['item' => $item]);
    }
}
