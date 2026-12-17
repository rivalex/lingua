<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Transfer;

use Rivalex\Lingua\Support\TranslationLine;
use Rivalex\Lingua\Transfer\Enums\TransferFilter;
use Rivalex\Lingua\Transfer\Enums\TransferScope;

/**
 * Pure (no I/O) mapper between TranslationLine DTOs and tabular row arrays.
 *
 * Responsibilities:
 * - lineToRow()      - TranslationLine → one associative row array per scope
 * - parseRow()       - raw CSV/XLSX row → ParsedRow (pre-identity)
 * - resolveIdentity() - fill ParsedRow.group/key/isVendor/vendorName via existence index
 */
final class RowMapper
{
    /**
     * Convert a TranslationLine to an associative row array for export.
     *
     * Returns null when the onlyMissing filter applies and the target locale
     * already has a non-empty value.
     *
     * @param  list<string>|null  $locales  Locale codes of the multiLocale row: one cell per code, in this order.
     *                                      Null keeps the codes of the line's own text (direct callers only).
     * @return array<string, string>|null
     */
    public function lineToRow(
        TranslationLine $line,
        string $defaultLocale,
        TransferScope $scope,
        ?string $targetLocale,
        TransferFilter $filter,
        string $defaultLocaleCode,
        ?array $locales = null,
    ): ?array {
        // Apply only-missing filter for bilingual/multiLocale
        if ($filter === TransferFilter::onlyMissing && $scope !== TransferScope::jsonNative) {
            $checkLocale = $scope === TransferScope::bilingual ? $targetLocale : null;
            if ($checkLocale !== null) {
                $targetValue = $line->value($checkLocale);
                if (trim($targetValue) !== '') {
                    return null;
                }
            }
        }

        // Strip vendor:: prefix from groupKey to produce the _key column value
        $rawKey = $line->groupKey;
        if ($line->isVendor && $line->vendor !== null) {
            $prefix = $line->vendor.'::';
            if (str_starts_with($rawKey, $prefix)) {
                $rawKey = substr($rawKey, strlen($prefix));
            }
        }

        $vendorValue = $line->vendor ?? '';

        return match ($scope) {
            TransferScope::bilingual => [
                TransferSchema::KEY => $rawKey,
                TransferSchema::TYPE => $line->type->value,
                TransferSchema::sourceHeader($defaultLocale) => $line->value($defaultLocaleCode),
                TransferSchema::targetHeader($targetLocale ?? $defaultLocale) => $line->value($targetLocale ?? $defaultLocale),
                TransferSchema::VENDOR => $vendorValue,
            ],
            TransferScope::multiLocale => $this->buildMultiLocaleRow($line, $rawKey, $vendorValue, $filter, $locales),
            TransferScope::jsonNative => $this->buildJsonNativeRow($line),
        };
    }

    /**
     * Parse a combined headers+values row into a ParsedRow (pre-identity resolution).
     *
     * A row without a _key column but with groupKey and text columns is a JSON-native export row:
     * its key is the group key without the vendor prefix and its value is the target locale of the text map.
     *
     * @param  array<string, string>  $row  Associative row (header => value).
     * @param  list<string>  $headers  Ordered headers array.
     */
    public function parseRow(array $row, array $headers, string $targetLocale): ParsedRow
    {
        if (! array_key_exists(TransferSchema::KEY, $row) && isset($row['groupKey'], $row['text'])) {
            return $this->parseJsonNativeRow($row, $targetLocale);
        }

        $rawKey = $row[TransferSchema::KEY] ?? '';
        $vendor = $row[TransferSchema::VENDOR] ?? '';
        $typeRaw = isset($row[TransferSchema::TYPE]) ? $row[TransferSchema::TYPE] : null;

        // Find target locale column value - header may be "it - Italian" or just the locale code
        $targetValue = $this->findLocaleValue($row, $headers, $targetLocale);

        return new ParsedRow(
            rawKey: $rawKey,
            vendor: $vendor,
            typeRaw: $typeRaw !== '' ? $typeRaw : null,
            targetValue: $targetValue,
        );
    }

    /**
     * Resolve group/key/isVendor/vendorName on a ParsedRow using the existence index.
     *
     * The existence index is keyed by:
     * - "{vendor}::{group}.{key}" for vendor rows
     * - "{group}.{key}" for app rows
     *
     * @param  array<string, TranslationLine>  $existenceIndex
     */
    public function resolveIdentity(ParsedRow $parsed, array $existenceIndex): ParsedRow
    {
        $isVendor = $parsed->vendor !== '';
        $vendorName = $isVendor ? $parsed->vendor : null;

        // Build lookup key matching the existenceIndex format
        $lookupKey = $isVendor
            ? $parsed->vendor.'::'.$parsed->rawKey
            : $parsed->rawKey;

        if (isset($existenceIndex[$lookupKey])) {
            $line = $existenceIndex[$lookupKey];

            return new ParsedRow(
                rawKey: $parsed->rawKey,
                vendor: $parsed->vendor,
                typeRaw: $parsed->typeRaw,
                targetValue: $parsed->targetValue,
                group: $line->group,
                key: $line->key,
                isVendor: $line->isVendor,
                vendorName: $line->vendor,
            );
        }

        // New key: split on first dot only, unless the text before it contains whitespace:
        // then the whole value is a sentence of the single group ("Welcome back. Please log in.").
        $rawKey = $parsed->rawKey;
        $dotPos = strpos($rawKey, '.');
        if ($dotPos !== false && preg_match('/\s/', substr($rawKey, 0, $dotPos)) !== 1) {
            $group = substr($rawKey, 0, $dotPos);
            $key = substr($rawKey, $dotPos + 1);
        } else {
            $group = 'single';
            $key = $rawKey;
        }

        // Reject wildcard or null-byte segments: data_set() treats '*' as a
        // wildcard that fans a single write out across every existing sub-key.
        // Empty rawKey makes ImportCommitService skip the row.
        if (str_contains($key, '*') || str_contains($key, "\0")
            || str_contains($group, '*') || str_contains($group, "\0")) {
            return new ParsedRow(
                rawKey: '',
                vendor: $parsed->vendor,
                typeRaw: $parsed->typeRaw,
                targetValue: $parsed->targetValue,
                group: null,
                key: null,
                isVendor: false,
                vendorName: null,
                rejectedKey: $parsed->rawKey,
            );
        }

        return new ParsedRow(
            rawKey: $parsed->rawKey,
            vendor: $parsed->vendor,
            typeRaw: $parsed->typeRaw,
            targetValue: $parsed->targetValue,
            group: $group,
            key: $key,
            isVendor: $isVendor,
            vendorName: $vendorName,
        );
    }

    /**
     * Parse a JSON-native export row (group, key, groupKey, type, text, isVendor, vendor).
     *
     * @param  array<string, string>  $row
     */
    private function parseJsonNativeRow(array $row, string $targetLocale): ParsedRow
    {
        $vendor = $row['vendor'] ?? '';
        $rawKey = $row['groupKey'];

        if ($vendor !== '' && str_starts_with($rawKey, $vendor.'::')) {
            $rawKey = substr($rawKey, strlen($vendor) + 2);
        }

        $text = json_decode($row['text'], true);
        $value = is_array($text) ? ($text[$targetLocale] ?? '') : '';
        $typeRaw = $row['type'] ?? '';

        return new ParsedRow(
            rawKey: $rawKey,
            vendor: $vendor,
            typeRaw: $typeRaw !== '' ? $typeRaw : null,
            targetValue: is_string($value) ? $value : '',
        );
    }

    /**
     * Build a multiLocale row - one column per locale of the list.
     *
     * The writers write cells by position, so the row must have exactly the header's
     * columns in the header's order: a missing value is an empty cell and a locale
     * outside the list is never written.
     *
     * @param  list<string>|null  $locales
     * @return array<string, string>
     */
    private function buildMultiLocaleRow(
        TranslationLine $line,
        string $rawKey,
        string $vendorValue,
        TransferFilter $filter,
        ?array $locales,
    ): array {
        $row = [
            TransferSchema::KEY => $rawKey,
            TransferSchema::TYPE => $line->type->value,
        ];

        foreach ($locales ?? array_keys($line->text) as $locale) {
            $row[TransferSchema::targetHeader((string) $locale)] = $line->value((string) $locale);
        }

        $row[TransferSchema::VENDOR] = $vendorValue;

        return $row;
    }

    /**
     * Build a JSON-native row preserving all fields for lossless round-trip.
     *
     * @return array<string, mixed>
     */
    private function buildJsonNativeRow(TranslationLine $line): array
    {
        return [
            'group' => $line->group,
            'key' => $line->key,
            'groupKey' => $line->groupKey,
            'type' => $line->type->value,
            'text' => $line->text,
            'isVendor' => $line->isVendor,
            'vendor' => $line->vendor,
        ];
    }

    /**
     * Find the value for a given locale in a row, checking both
     * the full header label ("it - Italian") and the bare locale code.
     *
     * Handles the source==target locale edge case (bilingual en→en export):
     * the source column header is "{locale} - {Name} (source)" and must never
     * be used as the target value. We prefer the exact target header first,
     * then fall back to a prefix scan that skips any header ending with " (source)".
     *
     * @param  array<string, string>  $row
     * @param  list<string>  $headers
     */
    private function findLocaleValue(array $row, array $headers, string $targetLocale): string
    {
        // Direct match by bare locale code
        if (isset($row[$targetLocale])) {
            return $row[$targetLocale];
        }

        // Exact target header wins - avoids source-column collision when
        // source locale == target locale (e.g. "en - English" vs "en - English (source)")
        $exactTarget = TransferSchema::targetHeader($targetLocale);
        if (array_key_exists($exactTarget, $row)) {
            return $row[$exactTarget];
        }

        // Prefix scan fallback (headers from non-standard sources or older exports).
        // Skip the source column - it always ends with " (source)".
        foreach ($headers as $header) {
            if (TransferSchema::isMeta($header)) {
                continue;
            }
            if (str_ends_with($header, ' (source)')) {
                continue;
            }
            if (str_starts_with($header, $targetLocale.' - ') || $header === $targetLocale) {
                return $row[$header] ?? '';
            }
        }

        // Bilingual single-candidate fallback: a bilingual file has exactly one
        // non-meta, non-source column - the target data column. When the selected
        // target-locale string does not string-match its header (e.g. regional
        // variant "it_IT" for a column labelled "it - Italian"), use it anyway.
        // Multi-locale files with ≥2 candidates stay ambiguous and return '' (correct).
        $candidates = [];
        foreach ($headers as $header) {
            if (TransferSchema::isMeta($header)) {
                continue;
            }
            if (str_ends_with($header, ' (source)')) {
                continue;
            }
            $candidates[] = $header;
        }
        if (count($candidates) === 1) {
            return $row[$candidates[0]] ?? '';
        }

        return '';
    }
}
