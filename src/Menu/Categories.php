<?php

namespace App\Menu;

use App\Entity\Event;
use App\Entity\Product;

/**
 * Catégories du menu : texte libre sur chaque article, plus un ordre et une couleur de fond
 * réglés par événement (Event::getMenuCategories). Une catégorie jamais réglée se range à la suite,
 * dans l'ordre du menu, avec la première couleur libre : rien n'est obligatoire.
 */
final class Categories
{
    public const DEFAULT = 'Divers';

    /** Catégorie réservée aux articles qui ne servent qu'aux formules : jamais affichée en caisse. */
    public const COMPONENTS = 'Composants';

    /**
     * Couleurs proposées : variables --cat-… de tokens.css, contrastes vérifiés en clair et en sombre
     * (CategoryColorsTest). Clé => nom affiché.
     */
    public const COLORS = [
        'sable' => 'Sable',
        'ciel' => 'Ciel',
        'rose' => 'Rose',
        'prairie' => 'Prairie',
        'lilas' => 'Lilas',
        'abricot' => 'Abricot',
        'lagon' => 'Lagon',
        'gris' => 'Gris',
    ];

    public static function isComponents(string $category): bool
    {
        return mb_strtolower(self::COMPONENTS) === mb_strtolower(trim($category));
    }

    /**
     * Billets, cartons du loto, jetons… : reconnus au nom de la catégorie, sans tenir compte des
     * majuscules ni des accents. Sert seulement à cocher d'avance les catégories d'un nouveau poste.
     */
    public static function isTicketing(string $category): bool
    {
        $plain = preg_replace('/\p{Mn}/u', '', \Normalizer::normalize(mb_strtolower($category), \Normalizer::FORM_D) ?: $category) ?? $category;

        return 1 === preg_match('/billet|carton|jeton|ticket|tombola|entree/', $plain);
    }

    /** « composants » s'écrit toujours « Composants » : une seule catégorie réservée. */
    public static function normalize(string $category): string
    {
        return self::isComponents($category) ? self::COMPONENTS : $category;
    }

    /**
     * Catégories utilisées par ces articles, dans l'ordre d'affichage, « Composants » en dernier.
     *
     * @param list<Product> $products
     *
     * @return list<array{name: string, color: string}>
     */
    public static function of(Event $event, array $products): array
    {
        $used = [];
        foreach ($products as $product) {
            $used[$product->getCategory()] = true;
        }

        $colors = [];
        foreach ($event->getMenuCategories() as $setting) {
            if (isset($used[$setting['name']])) {
                $colors[$setting['name']] = isset(self::COLORS[$setting['color']]) ? $setting['color'] : null;
            }
        }
        foreach (array_keys($used) as $name) {
            $colors[$name] ??= null;
        }

        $free = array_values(array_diff(array_keys(self::COLORS), $colors));
        $categories = [];
        $last = [];
        foreach ($colors as $name => $color) {
            // Une catégorie « 2027 » serait devenue un nombre en passant par une clé de tableau
            $name = (string) $name;
            if (self::isComponents($name)) {
                $last[] = ['name' => $name, 'color' => $color ?? 'gris'];
                continue;
            }
            // Plus de catégories que de couleurs : elles se répètent, le nom écrit fait foi
            $color ??= array_shift($free) ?? array_keys(self::COLORS)[\count($categories) % \count(self::COLORS)];
            $categories[] = ['name' => $name, 'color' => $color];
        }

        return [...$categories, ...$last];
    }

    /**
     * Articles rangés par catégorie, puis dans l'ordre du menu.
     *
     * @param list<Product> $products dans l'ordre du menu
     *
     * @return list<Product>
     */
    public static function sort(Event $event, array $products): array
    {
        $rank = array_flip(array_column(self::of($event, $products), 'name'));
        // usort garde l'ordre des articles d'une même catégorie
        usort($products, static fn (Product $a, Product $b): int => $rank[$a->getCategory()] <=> $rank[$b->getCategory()]);

        return $products;
    }
}
