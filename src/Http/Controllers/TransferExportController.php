<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Rivalex\Lingua\Lingua;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Support\LocaleAuthorizer;
use Rivalex\Lingua\Transfer\Enums\TransferFilter;
use Rivalex\Lingua\Transfer\Enums\TransferScope;
use Rivalex\Lingua\Transfer\ExportService;
use Rivalex\Lingua\Transfer\Format\FormatRegistry;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Handles translation export file downloads.
 *
 * This is a plain Laravel controller (not Livewire) so that large streamed
 * exports work reliably outside the Livewire request cycle. The Livewire
 * Export component redirects here after validation.
 */
final class TransferExportController
{
    /**
     * Stream a translation export file for download.
     *
     * @throws HttpException on invalid params
     */
    public function download(Request $request): StreamedResponse
    {
        if (($gate = Lingua::gate()) !== null) {
            Gate::authorize($gate);
        }

        $scopeValue = $request->string('scope', 'bilingual')->toString();
        $filterValue = $request->string('filter', 'all')->toString();
        $format = $request->string('format', 'csv')->toString();
        $targetLocale = $request->string('targetLocale', '')->toString();
        $includeVendor = $request->boolean('includeVendor', false);

        $scope = TransferScope::tryFrom($scopeValue);
        $filter = TransferFilter::tryFrom($filterValue);

        abort_if($scope === null, 422, 'Invalid export scope.');
        abort_if($filter === null, 422, 'Invalid export filter.');

        // Validate format is available
        $available = app(FormatRegistry::class)->availableFormats();
        abort_unless(array_key_exists($format, $available), 422, 'Unavailable export format.');

        $authorizer = app(LocaleAuthorizer::class);

        if ($scope === TransferScope::jsonNative) {
            $authorizer->authorizeAll();

            // The native JSON scope writes nested values, which only the JSON writer can hold.
            abort_if($format !== 'json', 422, 'The native JSON scope needs the JSON format.');
        }

        // Target locale required for bilingual scope
        if ($scope === TransferScope::bilingual) {
            abort_if($targetLocale === '', 422, 'Target locale is required for bilingual export.');

            $installed = Language::pluck('code');
            abort_unless($installed->contains($targetLocale), 422, 'Unknown target locale.');
            $authorizer->authorize($targetLocale);
        }

        $defaultLocale = linguaDefaultLocale();

        $allLocaleCodes = array_values(array_filter(
            Language::orderBy('sort')->orderBy('name')->pluck('code')->all(),
            fn (string $code): bool => $code === $defaultLocale || $authorizer->allows($code),
        ));

        return app(ExportService::class)->export(
            scope: $scope,
            filter: $filter,
            format: $format,
            defaultLocale: $defaultLocale,
            targetLocale: $targetLocale !== '' ? $targetLocale : null,
            includeVendor: $includeVendor,
            allLocaleCodes: $allLocaleCodes,
        );
    }
}
