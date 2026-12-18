{{--
    Alternate-language links for a page served by a Route::lingua() route.
    One link per installed locale plus x-default; renders nothing on any other page.
--}}
@if (app(\Rivalex\Lingua\Routing\LocalizedRequest::class)->isLocalized())
@foreach (\Rivalex\Lingua\Lingua::supportedLocales() as $code => $info)
<link rel="alternate" hreflang="{{ str_replace('_', '-', $code) }}" href="{{ \Rivalex\Lingua\Lingua::localizedUrl($code) }}">
@endforeach
<link rel="alternate" hreflang="x-default" href="{{ \Rivalex\Lingua\Lingua::localizedUrl(\Rivalex\Lingua\Lingua::getDefaultLocale()) }}">
@endif
