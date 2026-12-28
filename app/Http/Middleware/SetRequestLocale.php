<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class SetRequestLocale
{
    private const SUPPORTED = ['en', 'si', 'ta'];

    public function handle(Request $request, Closure $next): Response
    {
        $previousLocale = App::currentLocale();
        $locale = $this->normalize($request->header('X-Locale'))
            ?? $this->fromAcceptLanguage($request->header('Accept-Language'))
            ?? 'en';

        App::setLocale($locale);

        try {
            $response = $next($request);

            if ($response instanceof JsonResponse) {
                $catalog = Lang::get('responses');
                $response->setData($this->localizeMessages(
                    $response->getData(true),
                    is_array($catalog) ? $catalog : [],
                ));
            }

            return $response;
        } finally {
            App::setLocale($previousLocale);
        }
    }

    private function fromAcceptLanguage(?string $header): ?string
    {
        if (! $header) {
            return null;
        }

        $ranges = [];
        foreach (explode(',', $header) as $position => $item) {
            [$tag, $parameters] = array_pad(explode(';', trim($item), 2), 2, '');
            $quality = 1.0;
            if (preg_match('/(?:^|;)\s*q\s*=\s*(0(?:\.\d+)?|1(?:\.0+)?)\s*/i', ';'.$parameters, $match)) {
                $quality = (float) $match[1];
            }
            if ($quality > 0 && $locale = $this->normalize($tag)) {
                $ranges[] = [$locale, $quality, $position];
            }
        }

        usort($ranges, fn (array $a, array $b) => ($b[1] <=> $a[1]) ?: ($a[2] <=> $b[2]));

        return $ranges[0][0] ?? null;
    }

    private function normalize(?string $locale): ?string
    {
        if (! is_string($locale) || ! preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/i', trim($locale))) {
            return null;
        }

        $base = strtolower(explode('-', trim($locale), 2)[0]);

        return in_array($base, self::SUPPORTED, true) ? $base : null;
    }

    /** @param array<string, mixed> $catalog */
    private function localizeMessages(mixed $value, array $catalog, ?string $key = null): mixed
    {
        if (is_string($value) && ($key === 'message' || $key === 'errors')) {
            return $catalog[$value] ?? $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $childKey => $child) {
            $context = $key === 'errors' ? 'errors' : (string) $childKey;
            $value[$childKey] = $this->localizeMessages($child, $catalog, $context);
        }

        return $value;
    }
}
