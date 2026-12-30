<?php

namespace App\Tests\Frontend;

use App\Menu\Categories;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Couleurs de fond des catégories : la liste PHP, les variables de tokens.css et les classes de base.css
 * concordent, et le texte reste lisible (4,5:1 au moins) dans les deux thèmes.
 */
class CategoryColorsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function themes(): iterable
    {
        yield 'clair' => ['/^:root \\{(.*?)^\\}/ms'];
        yield 'sombre, réglage de l\'appareil' => ['/:root:not\\(\\[data-theme="light"\\]\\) \\{(.*?)^  \\}/ms'];
        yield 'sombre, forcé' => ['/^:root\\[data-theme="dark"\\] \\{(.*?)^\\}/ms'];
    }

    #[DataProvider('themes')]
    public function testTextIsReadableOnEveryCategoryColour(string $block): void
    {
        self::assertSame(1, preg_match($block, self::css('tokens.css'), $m));
        preg_match_all('/--([a-z0-9-]+): (#[0-9A-F]{6});/i', $m[1], $found);
        $values = array_combine($found[1], $found[2]);

        foreach (array_keys(Categories::COLORS) as $color) {
            self::assertArrayHasKey('cat-'.$color, $values);
            foreach (['encre', 'encre-douce', 'erreur'] as $text) {
                $ratio = self::contrast($values[$text], $values['cat-'.$color]);
                self::assertGreaterThanOrEqual(4.5, $ratio, \sprintf('--%s sur --cat-%s : %.2f:1', $text, $color, $ratio));
            }
        }
    }

    /** Barres « Par quart d'heure » : 3:1 au moins sur le fond de la carte et au survol ; textes à 4,5:1. */
    #[DataProvider('themes')]
    public function testChartBarsStandOut(string $block): void
    {
        self::assertSame(1, preg_match($block, self::css('tokens.css'), $m));
        preg_match_all('/--([a-z0-9-]+): (#[0-9A-F]{6});/i', $m[1], $found);
        $values = array_combine($found[1], $found[2]);

        foreach (['surface', 'nuage'] as $background) {
            foreach (['renard' => 3.0, 'encre' => 4.5, 'encre-douce' => 4.5] as $color => $minimum) {
                $ratio = self::contrast($values[$color], $values[$background]);
                self::assertGreaterThanOrEqual($minimum, $ratio, \sprintf('--%s sur --%s : %.2f:1', $color, $background, $ratio));
            }
        }
    }

    public function testEveryColourHasItsClass(): void
    {
        foreach (array_keys(Categories::COLORS) as $color) {
            self::assertStringContainsString(\sprintf('.cat-%1$s { background: var(--cat-%1$s); color: var(--encre); }', $color), self::css('base.css'));
        }
    }

    private static function css(string $file): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2).'/public/css/'.$file);
    }

    private static function contrast(string $a, string $b): float
    {
        $light = max(self::luminance($a), self::luminance($b));
        $dark = min(self::luminance($a), self::luminance($b));

        return ($light + 0.05) / ($dark + 0.05);
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(static function (string $part): float {
            $value = hexdec($part) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
