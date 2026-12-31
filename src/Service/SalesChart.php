<?php

namespace App\Service;

/**
 * Géométrie des barres « Par quart d'heure » du Carnet de bord : le gabarit n'a plus qu'à écrire le SVG.
 * Taille fixe en pixels (les textes ne rétrécissent jamais) ; sur un téléphone, le graphique défile.
 *
 * @phpstan-type Quarter array{start: \DateTimeImmutable, orders: int, revenue: int}
 * @phpstan-type Chart array{width: int, height: int, left: int, right: int, top: int, base: int, slot: int, ticks: list<array{y: float, label: string}>, hours: list<array{x: int, label: string}>, bars: list<array{x: int, y: float, path: string|null, title: string, label: string|null}>}
 */
final class SalesChart
{
    private const LEFT = 64;
    private const TOP = 26;
    private const PLOT = 140;
    private const SLOT = 32;
    private const BAR = 22;
    private const RADIUS = 4;

    /**
     * Même échelle pour toutes les périodes d'un événement : elles se comparent.
     *
     * @param list<list<Quarter>> $periods
     *
     * @return list<array{title: string, peak: string, orders: Chart, revenue: Chart, rows: list<array{time: string, orders: int, revenue: int}>}>
     */
    public function draw(array $periods): array
    {
        $all = array_merge(...$periods);
        $maxOrders = max([1, ...array_column($all, 'orders')]);
        $maxRevenue = max([100, ...array_column($all, 'revenue')]);

        return array_map(static function (array $quarters) use ($maxOrders, $maxRevenue): array {
            $first = $quarters[0]['start'];
            $last = $quarters[array_key_last($quarters)]['start']->modify('+15 minutes');
            $peak = $quarters[array_search(max(array_column($quarters, 'orders')), array_column($quarters, 'orders'), true)];

            return [
                'title' => \sprintf('%s, de %s à %s', $first->format('d/m/Y'), self::time($first), self::time($last)),
                'peak' => \sprintf('Le plus chargé : %s, %s.', self::slot($peak['start']), self::orders($peak['orders'])),
                'orders' => self::chart($quarters, 'orders', $maxOrders, 1, static fn (int $n): string => (string) $n, self::orders(...)),
                'revenue' => self::chart($quarters, 'revenue', $maxRevenue, 100, static fn (int $cents): string => intdiv($cents, 100)."\u{00A0}€", static fn (int $cents): string => Money::formatEuros($cents)."\u{00A0}€"),
                'rows' => array_map(static fn (array $q): array => ['time' => self::slot($q['start']), 'orders' => $q['orders'], 'revenue' => $q['revenue']], $quarters),
            ];
        }, $periods);
    }

    /**
     * @param list<Quarter>         $quarters
     * @param 'orders'|'revenue'    $key
     * @param int                   $unit     plus petit écart entre deux graduations (1 commande, 1 €)
     * @param callable(int): string $tick
     * @param callable(int): string $value
     *
     * @return Chart
     */
    private static function chart(array $quarters, string $key, int $max, int $unit, callable $tick, callable $value): array
    {
        $step = self::step($max, $unit);
        $top = (int) ceil($max / $step) * $step;
        $base = self::TOP + self::PLOT;
        $y = static fn (int $v): float => round($base - $v / $top * self::PLOT, 1);
        $highest = max(array_column($quarters, $key));

        $ticks = [];
        for ($v = 0; $v <= $top; $v += $step) {
            $ticks[] = ['y' => $y($v), 'label' => $tick($v)];
        }

        $bars = $hours = [];
        $labelled = false;
        foreach ($quarters as $i => $quarter) {
            $x = self::LEFT + $i * self::SLOT;
            $amount = $quarter[$key];
            // Une seule valeur écrite, la plus haute ; les autres au survol et dans le tableau
            $isPeak = !$labelled && $amount > 0 && $amount === $highest;
            $labelled = $labelled || $isPeak;
            $bars[] = [
                'x' => $x,
                'y' => $y($amount),
                'path' => $amount > 0 ? self::bar($x, $y($amount), $base) : null,
                'title' => self::slot($quarter['start']).' : '.$value($amount),
                'label' => !$isPeak ? null : ('orders' === $key ? (string) $amount : $value($amount)),
            ];
            if ('00' === $quarter['start']->format('i')) {
                $hours[] = ['x' => $x, 'label' => $quarter['start']->format('G').' h'];
            }
        }
        // Le premier quart d'heure aussi, si l'heure pleine suivante est assez loin
        if ([] === $hours || $hours[0]['x'] - self::LEFT > 2 * self::SLOT) {
            array_unshift($hours, ['x' => self::LEFT, 'label' => self::time($quarters[0]['start'])]);
        }
        $right = self::LEFT + \count($quarters) * self::SLOT;

        return ['width' => $right + 24, 'height' => $base + 30, 'left' => self::LEFT, 'right' => $right, 'top' => self::TOP, 'base' => $base, 'slot' => self::SLOT, 'ticks' => $ticks, 'hours' => $hours, 'bars' => $bars];
    }

    /** Barre aux coins du haut arrondis, posée à plat sur l'axe. */
    private static function bar(int $x, float $y, int $base): string
    {
        $left = $x + (self::SLOT - self::BAR) / 2;
        $r = min(self::RADIUS, $base - $y);

        return \sprintf('M%s %sV%sQ%s %s %s %sH%sQ%s %s %s %sV%sZ', $left, $base, $y + $r, $left, $y, $left + $r, $y, $left + self::BAR - $r, $left + self::BAR, $y, $left + self::BAR, $y + $r, $base);
    }

    /** Écart rond entre deux graduations (1, 2, 5, 10, 20…), pour en avoir trois ou quatre au plus. */
    private static function step(int $max, int $unit): int
    {
        for ($power = $unit;; $power *= 10) {
            foreach ([1, 2, 5] as $factor) {
                if ($power * $factor * 4 >= $max) {
                    return $power * $factor;
                }
            }
        }
    }

    private static function orders(int $count): string
    {
        return $count.' commande'.($count > 1 ? 's' : '');
    }

    private static function slot(\DateTimeImmutable $start): string
    {
        return self::time($start).' à '.self::time($start->modify('+15 minutes'));
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->format('G \h i');
    }
}
