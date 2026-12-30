<?php

namespace App\Tests\Service;

use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\Product;
use App\Enum\OrderStatus;
use App\Enum\PaymentMethod;
use App\Service\Logbook;
use App\Service\OrderPlacement;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Chiffres du Carnet de bord, sur des commandes passées par le vrai circuit de la caisse. */
class LogbookTest extends KernelTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;

    private Event $event;
    /** @var array<string, Device> caisse par lettre */
    private array $tills = [];
    /** @var array<string, int> */
    private array $ids = [];
    private int $number = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        self::resetDatabase();
        $this->event = self::createEvent();
        $this->event->setDepositCents(100);

        $em = self::entityManager();
        $crepe = (new Product($this->event, 'Crêpe'))->setPriceCents(200)->setInitialStock(50)->setGoesToKitchen(true);
        $soda = (new Product($this->event, 'Soda'))->setPriceCents(150)->setInitialStock(40)->setHasDeposit(true);
        $duo = (new Product($this->event, 'Duo'))->setPriceCents(450)->setGoesToKitchen(true);
        $duo->addComponent($crepe, 2);
        $this->event->setParticipationCents(500);
        foreach ([$crepe, $soda, $duo] as $product) {
            $em->persist($product);
        }
        $em->flush();
        $this->ids = ['Crêpe' => $crepe->getId(), 'Soda' => $soda->getId(), 'Duo' => $duo->getId()];

        // Deux caisses : A puis B
        [, $tokenA] = self::createPairedDevice($this->event, 'Caisse A');
        [, $tokenB] = self::createPairedDevice($this->event, 'Caisse B');
        foreach ($em->getRepository(Device::class)->findAll() as $device) {
            $this->tills[(string) $device->getTillLetter()] = $device->setPaymentMethods([...PaymentMethod::defaults(), PaymentMethod::Offered])->setTakesParticipations(true);
        }
        $em->flush();
    }

    public function testRevenueExcludesDepositsAndCancelledOrders(): void
    {
        $this->place('A', ['Crêpe' => 2, 'Soda' => 1], cash: 1000);   // 4,00 + 1,50 + 1,00 consigne
        $this->place('B', ['Duo' => 1], card: true);                     // 4,50
        $cancelled = $this->place('A', ['Crêpe' => 5], cash: 1000);      // annulée
        $cancelled->setStatus(OrderStatus::Cancelled);
        self::entityManager()->flush();

        $totals = $this->summary()['totals'];

        self::assertSame(1000, $totals['revenue'], '4,00 + 1,50 + 4,50, sans consigne ni commande annulée');
        self::assertSame(2, $totals['orders']);
        self::assertSame(1, $totals['cancelled']);
        self::assertSame(500, $totals['basket']);
        self::assertSame([1, 650, 1, 450], [$totals['cashCount'], $totals['cashAmount'], $totals['cardCount'], $totals['cardAmount']]);
    }

    public function testEventWithoutKitchenIsSummarizedTheSameWay(): void
    {
        $this->event->setWithKitchen(false);
        self::entityManager()->flush();

        $crepes = $this->place('A', ['Crêpe' => 2, 'Soda' => 1], cash: 1000);
        $this->place('B', ['Duo' => 1], card: true);

        self::assertSame(OrderStatus::Served, $crepes->getStatus());
        $totals = $this->summary()['totals'];
        self::assertSame(1000, $totals['revenue']);
        self::assertSame(2, $totals['orders']);
        self::assertSame([1, 650, 1, 450], [$totals['cashCount'], $totals['cashAmount'], $totals['cardCount'], $totals['cardAmount']]);
    }

    public function testBroughtGlassesAreCountedWithoutDeposit(): void
    {
        $this->place('A', ['Soda' => 3], cash: 1000, glasses: ['Soda' => 2]);   // 1 consigne encaissée
        $this->place('B', ['Soda' => 1], card: true, glasses: ['Soda' => 1]);

        $totals = $this->summary()['totals'];

        self::assertSame(3, $totals['glassesBrought']);
        self::assertSame(100, $totals['depositsIn']);
        self::assertSame(1, $totals['cupsNotReturned']);
        self::assertSame(600, $totals['revenue'], 'la boisson reste vendue');
    }

    public function testDepositsAreCountedApart(): void
    {
        $this->place('A', ['Soda' => 3], cash: 1000);   // 3 consignes encaissées
        $this->place('A', [], cash: 0, returns: 2);     // 2 gobelets rendus : 2,00 € rendus

        $totals = $this->summary()['totals'];

        self::assertSame(300, $totals['depositsIn']);
        self::assertSame(200, $totals['depositsOut']);
        self::assertSame(100, $totals['depositBalance']);
        self::assertSame(1, $totals['cupsNotReturned'], 'écocups encore dehors');
        self::assertSame(0, $totals['glassesBrought']);
        self::assertSame(450, $totals['revenue']);
        self::assertSame(450, $totals['basket'], 'le retour de consigne seul ne compte pas dans le panier moyen');
    }

    public function testCashAndCardIsSplitBetweenBothColumns(): void
    {
        $this->place('A', ['Duo' => 2], cash: 400, card: 500);    // 9,00 : 4,00 espèces + 5,00 carte
        $this->place('A', ['Crêpe' => 1], cash: 200);              // 2,00
        $this->place('A', ['Crêpe' => 1], card: true);             // 2,00

        $summary = $this->summary();
        $totals = $summary['totals'];

        self::assertSame([2, 600, 2, 700, 1], [$totals['cashCount'], $totals['cashAmount'], $totals['cardCount'], $totals['cardAmount'], $totals['mixedCount']]);
        self::assertSame($totals['revenue'], $totals['cashAmount'] + $totals['cardAmount'], 'chaque euro compté une fois');
        self::assertSame(['name' => 'Caisse A', 'orders' => 3, 'cashExpected' => 600, 'card' => 700, 'shortfall' => 0], $summary['tills']['A']);
    }

    public function testMemberParticipationsAndOfferedArticlesAreCountedApart(): void
    {
        $this->place('A', [], cash: 2000, participants: 4);         // une famille de 4 : 20,00
        $this->place('A', ['Crêpe' => 1], cash: 200);               // client : 2,00
        $this->place('B', ['Soda' => 2, 'Duo' => 1], offered: true); // offert : 3,00 + 4,50, sans consigne

        $summary = $this->summary();
        $totals = $summary['totals'];

        self::assertSame(2200, $totals['revenue'], 'participations comprises, offert exclu');
        self::assertSame([4, 2000], [$totals['participationPersons'], $totals['participationAmount']]);
        self::assertSame([1, 3, 750], [$totals['offeredOrders'], $totals['offeredArticles'], $totals['offeredValue']]);
        self::assertSame(1100, $totals['basket'], 'panier moyen sans les commandes offertes');
        self::assertSame(0, $totals['depositsIn'], 'pas de consigne sur une boisson offerte');
        self::assertSame([2, 2200, 0, 0], [$totals['cashCount'], $totals['cashAmount'], $totals['cardCount'], $totals['cardAmount']]);
        self::assertSame(['name' => 'Caisse B', 'orders' => 1, 'cashExpected' => 0, 'card' => 0, 'shortfall' => 0], $summary['tills']['B']);
        $sold = array_column($summary['articles'], null, 'name');
        self::assertSame([2, 0, 38], [$sold['Soda']['sold'], $sold['Soda']['revenue'], $sold['Soda']['remaining']], 'stock décompté, sans chiffre d\'affaires');
        // Par catégorie : la participation a sa ligne, la somme reste le chiffre d'affaires
        self::assertSame(['name' => 'Participation APE', 'sold' => 4, 'revenue' => 2000], end($summary['categories']));
        self::assertSame($totals['revenue'], array_sum(array_column($summary['categories'], 'revenue')));
    }

    public function testExpectedCashPerTillDeductsChangeAndRefunds(): void
    {
        $this->place('A', ['Crêpe' => 1], cash: 500);            // 2,00 gardés, 3,00 rendus
        $this->place('A', ['Soda' => 1], cash: 250);             // 1,50 + 1,00 consigne
        $this->place('A', [], cash: 0, returns: 1);              // 1,00 rendu
        $this->place('A', ['Crêpe' => 1], card: true);           // carte : pas dans la caisse
        $this->place('B', ['Duo' => 2], cash: 1000);             // 9,00

        $tills = $this->summary()['tills'];

        self::assertSame(['A', 'B'], array_keys($tills));
        self::assertSame(['name' => 'Caisse A', 'orders' => 4, 'cashExpected' => 350, 'card' => 200, 'shortfall' => 0], $tills['A']);
        self::assertSame(['name' => 'Caisse B', 'orders' => 1, 'cashExpected' => 900, 'card' => 0, 'shortfall' => 0], $tills['B']);
    }

    /** Loto : la caisse de l'entrée ne vend que les cartons, la buvette tout le reste. */
    public function testCartonsTillAndRefreshmentTillAreReadApart(): void
    {
        $em = self::entityManager();
        $carton = (new Product($em->find(Event::class, $this->event->getId()), 'Carton'))->setPriceCents(500)->setCategory('Cartons du loto');
        $em->persist($carton);
        $em->find(Product::class, $this->ids['Crêpe'])->setCategory('Restauration');
        $em->find(Product::class, $this->ids['Soda'])->setCategory('Restauration');
        $em->find(Product::class, $this->ids['Duo'])->setCategory('Restauration');
        $this->tills['A']->setName('Caisse Cartons')->setCategories(['Cartons du loto'])->setDirectSale(true);
        $this->tills['B']->setName('Caisse buvette')->setCategories(['Restauration']);
        $em->flush();
        $this->ids['Carton'] = $carton->getId();

        $this->place('A', ['Carton' => 3], cash: 2000);     // 15,00
        $this->place('A', ['Carton' => 2], card: true);     // 10,00
        $this->place('B', ['Crêpe' => 2], card: true);      // 4,00
        $this->place('B', ['Soda' => 1], cash: 300);        // 1,50 + 1,00 consigne

        $summary = $this->summary();

        self::assertSame(['name' => 'Caisse Cartons', 'orders' => 2, 'cashExpected' => 1500, 'card' => 1000, 'shortfall' => 0], $summary['tills']['A'], 'terminal des cartons : 10,00 €');
        self::assertSame(['name' => 'Caisse buvette', 'orders' => 2, 'cashExpected' => 250, 'card' => 400, 'shortfall' => 0], $summary['tills']['B'], 'terminal de la buvette : 4,00 €');
        $categories = array_column($summary['categories'], 'revenue', 'name');
        self::assertSame(2500, $categories['Cartons du loto']);
        self::assertSame(550, $categories['Restauration'], 'consigne exclue');
        self::assertSame($summary['totals']['revenue'], array_sum($categories));
    }

    public function testOfflineShortfallIsReported(): void
    {
        // Encaissée hors ligne à 1,50 € alors que la crêpe vaut 2,00 €
        $order = $this->place('B', ['Crêpe' => 1], cash: 150, offline: true);

        $summary = $this->summary();

        self::assertSame(150, $summary['tills']['B']['cashExpected'], 'la caisse ne contient que ce qui a été reçu');
        self::assertSame(50, $summary['tills']['B']['shortfall']);
        self::assertCount(1, $summary['shortfalls']);
        self::assertSame($order->getId(), $summary['shortfalls'][0]['order']->getId());
        self::assertSame(50, $summary['shortfalls'][0]['missing']);
    }

    public function testSalesByQuarterOfAnHourAddUpToTheTotals(): void
    {
        // Heures de Paris ; 18 h 00 et 18 h 14 dans le même quart d'heure, 18 h 15 dans le suivant
        $this->at('18:00', $this->place('A', ['Crêpe' => 1], cash: 1000));
        $this->at('18:14', $this->place('B', ['Soda' => 1], cash: 1000));                                   // consigne exclue
        $this->at('18:15', $this->place('A', [], card: true, participants: 2));                             // 10,00
        $this->at('19:05', $this->place('A', ['Crêpe' => 1], offered: true));                               // comptée, à 0 €
        $this->at('18:20', $this->place('A', ['Crêpe' => 5], cash: 1000))->setStatus(OrderStatus::Cancelled);
        $this->at('10:00', $this->place('A', ['Crêpe' => 1], cash: 1000));                                  // essai du matin
        self::entityManager()->flush();

        $summary = $this->summary();
        $periods = array_map(static fn (array $period): array => array_map(static fn (array $q): array => [$q['start']->format('H:i'), $q['orders'], $q['revenue']], $period), $summary['periods']);

        self::assertSame([
            [['10:00', 1, 200]],
            [['18:00', 2, 350], ['18:15', 1, 1000], ['18:30', 0, 0], ['18:45', 0, 0], ['19:00', 1, 0]],
        ], $periods);
        $quarters = array_merge(...$summary['periods']);
        self::assertSame($summary['totals']['revenue'], array_sum(array_column($quarters, 'revenue')));
        self::assertSame($summary['totals']['orders'], array_sum(array_column($quarters, 'orders')));
    }

    public function testNoOrderMeansNoPeriod(): void
    {
        self::assertSame([], $this->summary()['periods']);
    }

    public function testArticlesShowSalesAndStockIncludingFormulas(): void
    {
        $this->place('A', ['Crêpe' => 3, 'Duo' => 2], cash: 2000);  // 3 crêpes + 2 Duo (4 crêpes)

        $articles = array_column($this->summary()['articles'], null, 'name');

        self::assertSame(3, $articles['Crêpe']['sold']);
        self::assertSame(600, $articles['Crêpe']['revenue']);
        self::assertSame(43, $articles['Crêpe']['remaining'], '50 − 3 − 2 × 2');
        self::assertSame(2, $articles['Duo']['sold']);
        self::assertTrue($articles['Duo']['formula']);
        self::assertSame(21, $articles['Duo']['remaining'], '43 crêpes, 2 par Duo');
        self::assertSame(0, $articles['Soda']['sold']);
    }

    public function testRemovedProductKeepsItsSales(): void
    {
        $this->place('A', ['Soda' => 2], cash: 1000);
        $em = self::entityManager();
        $em->find(Product::class, $this->ids['Soda'])->archive();
        $em->flush();

        $articles = array_column($this->summary()['articles'], null, 'name');

        self::assertTrue($articles['Soda']['archived']);
        self::assertSame(2, $articles['Soda']['sold']);
    }

    private function at(string $time, Order $order): Order
    {
        return $order->setCreatedAt((new \DateTimeImmutable('2027-02-27 '.$time, new \DateTimeZone('Europe/Paris')))->setTimezone(new \DateTimeZone(date_default_timezone_get())));
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        return self::getContainer()->get(Logbook::class)->summarize(self::entityManager()->find(Event::class, $this->event->getId()));
    }

    /**
     * @param array<string, int> $items
     * @param array<string, int> $glasses verres rapportés par article
     * @param bool|int           $card    true : carte ; montant : espèces + carte
     */
    private function place(string $letter, array $items, ?int $cash = null, bool|int $card = false, int $returns = 0, bool $offline = false, array $glasses = [], bool $offered = false, int $participants = 0): Order
    {
        $payload = [
            'uuid' => \sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xFFFFFFFF), ++$this->number),
            'number' => $this->number,
            'paymentMethod' => $offered ? 'offered' : (\is_int($card) ? 'mixed' : ($card ? 'card' : 'cash')),
            'lines' => array_map(fn (string $name, int $q) => ['productId' => $this->ids[$name], 'quantity' => $q, 'glassesBrought' => $glasses[$name] ?? 0], array_keys($items), $items),
            'depositReturns' => $returns,
            'participants' => $participants,
            'offline' => $offline,
        ];
        if (true !== $card) {
            $payload['amountReceivedCents'] = $cash;
        }
        if (\is_int($card)) {
            $payload['cardCents'] = $card;
        }
        [$order] = self::getContainer()->get(OrderPlacement::class)->place($this->tills[$letter], $payload);

        return $order;
    }
}
