<?php

namespace App\Support;

use Illuminate\Http\Request;

final class AppLocale
{
    public const Russian = 'ru';

    public const Latvian = 'lv';

    public const SessionKey = 'locale';

    /**
     * @return list<string>
     */
    public static function supported(): array
    {
        return [self::Russian, self::Latvian];
    }

    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::supported(), true);
    }

    public static function nativeName(string $locale): string
    {
        return match ($locale) {
            self::Latvian => 'Latviešu',
            default => 'Русский',
        };
    }

    public static function detect(Request $request): string
    {
        $userLocale = $request->user()?->locale;

        if (self::isSupported($userLocale)) {
            return $userLocale;
        }

        if ($request->hasSession()) {
            $sessionLocale = $request->session()->get(self::SessionKey);

            if (self::isSupported($sessionLocale)) {
                return $sessionLocale;
            }
        }

        return self::fromAcceptLanguage((string) $request->header('Accept-Language', ''));
    }

    public static function fromAcceptLanguage(string $header): string
    {
        if ($header === '') {
            return self::Russian;
        }

        foreach (explode(',', $header) as $part) {
            $tag = strtolower(trim(explode(';', $part, 2)[0]));

            if ($tag === '' || $tag === '*') {
                continue;
            }

            $primary = explode('-', $tag, 2)[0];

            if ($primary === self::Latvian) {
                return self::Latvian;
            }

            if ($primary === self::Russian) {
                return self::Russian;
            }
        }

        return self::Russian;
    }
}
