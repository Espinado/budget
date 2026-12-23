<?php

namespace App\Support;

use Illuminate\Http\Request;

final class AppLocale
{
    public const Russian = 'ru';

    public const Latvian = 'lv';

    public const English = 'en';

    public const SessionKey = 'locale';

    /**
     * Native names for locales the interface can show.
     * Russian is the source language of the UI strings.
     * Any other locale is offered only when lang/{locale}.json exists.
     *
     * @return array<string, array{name: string}>
     */
    public static function catalog(): array
    {
        return [
            self::Russian => ['name' => 'Русский'],
            self::Latvian => ['name' => 'Latviešu'],
            self::English => ['name' => 'English'],
        ];
    }

    /**
     * Locales that actually ship with the app: the Russian source strings,
     * plus every catalog locale that has a translation file.
     *
     * @return array<string, array{name: string}>
     */
    public static function languages(): array
    {
        $languages = [];

        foreach (self::catalog() as $locale => $meta) {
            if ($locale === self::Russian || is_file(lang_path($locale.'.json'))) {
                $languages[$locale] = $meta;
            }
        }

        return $languages;
    }

    /**
     * @return list<string>
     */
    public static function supported(): array
    {
        return array_keys(self::languages());
    }

    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::supported(), true);
    }

    public static function nativeName(string $locale): string
    {
        return self::languages()[$locale]['name']
            ?? self::catalog()[self::Russian]['name'];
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

            if (self::isSupported($primary)) {
                return $primary;
            }
        }

        return self::Russian;
    }
}
