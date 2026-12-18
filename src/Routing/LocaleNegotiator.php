<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Routing;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Rivalex\Lingua\Support\InstalledLocales;

/**
 * Picks the locale for a request that carries none in its URL.
 *
 * Order: the session value when that locale is installed, the browser
 * Accept-Language header (when enabled), the default locale.
 */
final class LocaleNegotiator
{
    public function __construct(
        private readonly InstalledLocales $installed,
        private readonly ConfigRepository $config,
    ) {}

    public function negotiate(Request $request): string
    {
        $session = $this->fromSession($request);

        if ($session !== null) {
            return $session;
        }

        if ($this->config->get('lingua.routes.localized.accept_language', true)) {
            $header = $this->fromHeader($request);

            if ($header !== null) {
                return $header;
            }
        }

        return $this->installed->default() ?? (string) $this->config->get('lingua.default_locale', 'en');
    }

    private function fromSession(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $value = $request->session()->get((string) $this->config->get('lingua.session_variable', 'locale'));

        return is_string($value) ? $this->installed->info($value)?->code : null;
    }

    /**
     * First entry of Accept-Language that matches an installed code or regional
     * code, then the first whose language part matches an installed code.
     *
     * Not Request::getPreferredLanguage(): it returns the first available locale
     * when nothing matches, which would hide the default locale.
     */
    private function fromHeader(Request $request): ?string
    {
        $languages = array_map(
            static fn (string $language): string => mb_strtolower(str_replace('-', '_', $language)),
            $request->getLanguages(),
        );

        foreach ($languages as $language) {
            $info = $this->installed->info($language);

            if ($info !== null) {
                return $info->code;
            }
        }

        foreach ($languages as $language) {
            $info = $this->installed->info(explode('_', $language)[0]);

            if ($info !== null) {
                return $info->code;
            }
        }

        return null;
    }
}
