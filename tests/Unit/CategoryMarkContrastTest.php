<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CategoryMarkContrastTest extends TestCase
{
    public function test_dark_category_and_account_marks_keep_icon_contrast_at_least_4_5(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');
        $this->assertNotFalse($css);

        $tones = array_values(array_unique(array_merge(
            $this->tonesFrom(dirname(__DIR__, 2).'/app/Support/CategoryIcons.php'),
            $this->tonesFrom(dirname(__DIR__, 2).'/app/Support/AccountIcons.php'),
        )));

        $this->assertNotEmpty($tones);

        foreach ($tones as $tone) {
            [$backgroundClass, $textClass] = explode(' ', $tone);
            $background = $this->darkColor($css, $backgroundClass, 'background-color');
            $foreground = $this->darkColor($css, $textClass, 'color');

            $this->assertGreaterThanOrEqual(
                4.5,
                $this->contrast($foreground, $background),
                $tone.' contrast is '.$this->contrast($foreground, $background).' ('.$foreground.' on '.$background.')',
            );
        }
    }

    /**
     * @return list<string>
     */
    private function tonesFrom(string $path): array
    {
        $source = file_get_contents($path);
        $this->assertNotFalse($source);
        preg_match_all("/'((?:bg|text)-[a-z0-9-]+(?: (?:bg|text)-[a-z0-9-]+)+)'/", $source, $matches);

        return $matches[1];
    }

    private function darkColor(string $css, string $class, string $property): string
    {
        $css = preg_replace('/\/\*.*?\*\//s', '', $css) ?? $css;
        $pattern = '/([^{}]+)\{([^{}]+)\}/';
        preg_match_all($pattern, $css, $blocks, PREG_SET_ORDER);

        $value = null;
        foreach ($blocks as $block) {
            $selectors = array_map('trim', explode(',', $block[1]));
            if (! in_array('html.dark .'.$class, $selectors, true)) {
                continue;
            }

            if (preg_match('/(?:^|;)\s*'.preg_quote($property, '/').'\s*:\s*([^;]+)/', $block[2], $match) === 1) {
                $value = trim($match[1]);
            }
        }

        $this->assertNotNull($value, 'Missing dark '.$property.' for '.$class);

        return $this->resolve($css, $value);
    }

    private function resolve(string $css, string $value): string
    {
        if (preg_match('/^#([0-9a-fA-F]{6})$/', $value) === 1) {
            return strtolower($value);
        }

        if (preg_match('/^var\((--[a-z0-9-]+)\)$/', $value, $match) === 1) {
            $token = $this->token($css, $match[1]);
            $this->assertNotNull($token, 'Missing token '.$match[1]);

            return $this->resolve($css, $token);
        }

        $this->fail('Dark color '.$value.' is not a hex token.');
    }

    private function token(string $css, string $name): ?string
    {
        $found = null;
        foreach ([':root', 'html.dark'] as $selector) {
            if (preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $css, $block) !== 1) {
                continue;
            }
            if (preg_match('/'.preg_quote($name, '/').'\s*:\s*([^;]+)/', $block[1], $match) === 1) {
                $found = trim($match[1]);
            }
        }

        return $found;
    }

    private function contrast(string $foreground, string $background): float
    {
        $lighter = max($this->luminance($foreground), $this->luminance($background));
        $darker = min($this->luminance($foreground), $this->luminance($background));

        return round(($lighter + 0.05) / ($darker + 0.05), 2);
    }

    private function luminance(string $hex): float
    {
        $channels = [
            hexdec(substr($hex, 1, 2)),
            hexdec(substr($hex, 3, 2)),
            hexdec(substr($hex, 5, 2)),
        ];

        $linear = array_map(function (int $channel): float {
            $value = $channel / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return (0.2126 * $linear[0]) + (0.7152 * $linear[1]) + (0.0722 * $linear[2]);
    }
}
