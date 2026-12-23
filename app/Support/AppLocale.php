<?php

namespace App\Support;

use Illuminate\Http\Request;

final class AppLocale
{
    public const Russian = 'ru';

    public const Latvian = 'lv';

    public const SessionKey = 'locale';

    /**
     * Languages shown in the interface switcher.
     * Add a locale here, a native name, a flag in the language-flag component,
     * a translation file, and Accept-Language detection follows automatically.
     *
     * @return array<string, array{name: string}>
     */
    public static function languages(): array
    {
        return [
            self::Russian => ['name' => 'Русский'],
            self::Latvian => ['name' => 'Latviešu'],
        ];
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
            ?? self::languages()[self::Russian]['name'];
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
