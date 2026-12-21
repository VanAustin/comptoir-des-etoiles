<?php

namespace App\Tests\Menu;

use App\Entity\Event;
use App\Entity\Product;
use App\Menu\Categories;
use PHPUnit\Framework\TestCase;

class CategoriesTest extends TestCase
{
    public function testWithoutSettingsTheMenuOrderAndAutomaticColoursAreUsed(): void
    {
        $event = self::event();
        $products = self::products($event, ['Salé', 'Composants', 'Boissons', 'Salé']);

        self::assertSame([
            ['name' => 'Salé', 'color' => 'sable'],
            ['name' => 'Boissons', 'color' => 'ciel'],
            ['name' => 'Composants', 'color' => 'gris'],
        ], Categories::of($event, $products), '« Composants » toujours en dernier');
    }

    public function testSettingsComeFirstAndNewCategoriesFollowWithAFreeColour(): void
    {
        $event = self::event()->setMenuCategories([
            ['name' => 'Boissons', 'color' => 'sable'],
            ['name' => 'Plus utilisée', 'color' => 'ciel'],
            ['name' => 'Salé', 'color' => 'couleur supprimée'],
        ]);

        self::assertSame([
            ['name' => 'Boissons', 'color' => 'sable'],
            ['name' => 'Salé', 'color' => 'ciel'],
            ['name' => 'Cartons', 'color' => 'rose'],
        ], Categories::of($event, self::products($event, ['Cartons', 'Salé', 'Boissons'])));
    }

    public function testMoreCategoriesThanColours(): void
    {
        $event = self::event();
        $names = array_map(static fn (int $i): string => (string) (2020 + $i), range(1, 10));

        $categories = Categories::of($event, self::products($event, $names));

        self::assertSame($names, array_column($categories, 'name'), 'un nom en chiffres reste un texte');
        foreach ($categories as $category) {
            self::assertArrayHasKey($category['color'], Categories::COLORS);
        }
    }

    public function testArticlesAreSortedByCategoryThenMenuOrder(): void
    {
        $event = self::event()->setMenuCategories([['name' => 'Sucré', 'color' => 'rose']]);
        $products = self::products($event, ['Salé', 'Sucré', 'Salé', 'Sucré']);

        self::assertSame(['Article 1', 'Article 3', 'Article 0', 'Article 2'], array_map(static fn (Product $p): string => $p->getName(), Categories::sort($event, $products)));
    }

    private static function event(): Event
    {
        return new Event('Carnaval', new \DateTimeImmutable('2099-02-27'));
    }

    /**
     * @param list<string> $categories
     *
     * @return list<Product>
     */
    private static function products(Event $event, array $categories): array
    {
        return array_map(static fn (string $c, int $i): Product => (new Product($event, 'Article '.$i))->setCategory($c), $categories, array_keys($categories));
    }
}
