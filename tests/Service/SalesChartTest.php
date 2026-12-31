<?php

namespace App\Tests\Service;

use App\Service\SalesChart;
use PHPUnit\Framework\TestCase;

class SalesChartTest extends TestCase
{
    public function testBarsAreProportionalFromZero(): void
    {
        [$period] = (new SalesChart())->draw([$this->quarters('18:15', [[4, 1000], [0, 0], [8, 2050]])]);
        $chart = $period['orders'];

        $height = static fn (array $bar): float => $chart['base'] - $bar['y'];
        self::assertSame(2 * $height($chart['bars'][0]), $height($chart['bars'][2]));
        self::assertNull($chart['bars'][1]['path'], 'quart d\'heure vide : pas de barre');
        self::assertSame((float) $chart['base'], $chart['ticks'][0]['y'], 'l\'axe part de zéro');
        self::assertSame(['0', '2', '4', '6', '8'], array_column($chart['ticks'], 'label'));
        self::assertSame([null, null, '8'], array_column($chart['bars'], 'label'), 'seule la plus haute est écrite');
        self::assertSame('18 h 45 à 19 h 00 : 8 commandes', $chart['bars'][2]['title']);
        self::assertSame("18 h 45 à 19 h 00 : 20,50\u{00A0}€", $period['revenue']['bars'][2]['title']);
        self::assertSame("20,50\u{00A0}€", $period['revenue']['bars'][2]['label'], 'montant exact, jamais tronqué');
        self::assertSame('27/02/2027, de 18 h 15 à 19 h 00', $period['title']);
        self::assertSame('Le plus chargé : 18 h 45 à 19 h 00, 8 commandes.', $period['peak']);
    }

    public function testPeriodsShareTheSameScale(): void
    {
        [$morning, $evening] = (new SalesChart())->draw([$this->quarters('10:00', [[1, 200]]), $this->quarters('18:00', [[30, 9000]])]);

        self::assertSame($morning['orders']['ticks'], $evening['orders']['ticks']);
        self::assertSame($morning['revenue']['ticks'], $evening['revenue']['ticks']);
    }

    public function testNothingSold(): void
    {
        self::assertSame([], (new SalesChart())->draw([]));
        // Une commande offerte : chiffre d'affaires nul, pas de division par zéro
        [$period] = (new SalesChart())->draw([$this->quarters('18:00', [[1, 0]])]);
        self::assertNull($period['revenue']['bars'][0]['path']);
    }

    /**
     * @param list<array{int, int}> $sales commandes et chiffre d'affaires
     *
     * @return list<array{start: \DateTimeImmutable, orders: int, revenue: int}>
     */
    private function quarters(string $from, array $sales): array
    {
        $start = new \DateTimeImmutable('2027-02-27 '.$from);

        return array_map(static fn (int $i, array $s): array => ['start' => $start->modify('+'.(15 * $i).' minutes'), 'orders' => $s[0], 'revenue' => $s[1]], array_keys($sales), $sales);
    }
}
