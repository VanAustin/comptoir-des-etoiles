<?php

namespace App\Tests\Controller\Admin;

use App\Controller\Admin\LogbookController;
use App\Entity\AdminUser;
use App\Entity\AuditLog;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\Product;
use App\Enum\OrderStatus;
use App\Tests\FixturesTrait;
use App\Tests\OrderFixturesTrait;
use App\Tests\ResetDatabaseTrait;
use App\Tests\RevisionsTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class LogbookControllerTest extends WebTestCase
{
    use FixturesTrait;
    use OrderFixturesTrait;
    use ResetDatabaseTrait;
    use RevisionsTrait;

    private KernelBrowser $client;
    private Event $event;
    private Product $crepe;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        $this->event = self::createEvent('Loto de Noël');
        $this->crepe = self::createProduct($this->event, 'Crêpe sucre', kitchen: true);
    }

    public function testLogbookIsReservedToTheAdministration(): void
    {
        $this->client->request('GET', '/admin/carnet');

        self::assertResponseRedirects('/login');
    }

    public function testShowsFiguresTillsArticlesAndHistory(): void
    {
        $this->login();
        $order = self::createOrder($this->event, [[$this->crepe, 2]], OrderStatus::Served, letter: 'B');
        $this->setTotal($order, 400, received: 500);
        self::entityManager()->find(Product::class, $this->crepe->getId())->setInitialStock(30)->setPurchaseUnit('bol de pâte', 10);
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/admin/carnet');

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Loto de Noël', $content);
        self::assertStringContainsString('Caisse B', $content);
        self::assertStringContainsString('2 × Crêpe sucre', $content);
        self::assertCount(1, $crawler->filterXPath('//a[@href="/admin/carnet/commande/'.$order->getId().'/annuler"]'));
        self::assertCount(1, $crawler->filterXPath('//meter'));
        self::assertStringContainsString('= 3 bols de pâte', $content, 'stock de départ en unités d\'achat');
        self::assertStringContainsString('≈ 2,8 bols de pâte', $content, '28 portions restantes');
    }

    public function testSalesByQuarterOfAnHour(): void
    {
        $this->login();
        self::createOrder($this->event, [[$this->crepe, 2]], createdAt: '2026-12-18 17:20 UTC');
        self::createOrder($this->event, [[$this->crepe, 1]], createdAt: '2026-12-18 17:50 UTC');

        $crawler = $this->client->request('GET', '/admin/carnet');

        self::assertCount(2, $crawler->filterXPath('//*[local-name()="svg"]'), 'commandes, puis chiffre d\'affaires');
        self::assertCount(3, $crawler->filterXPath('//div[contains(@class, "quarters")]//tbody/tr'), 'quart d\'heure vide compris');
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('18/12/2026, de 18 h 15 à 19 h 00', $content, 'heure de Paris');
        self::assertStringNotContainsString('style="', $content, 'aucun style en ligne');
        self::assertCount(1, $crawler->filterXPath('//a[contains(@href, "/export/quarts-heure")]'));
    }

    public function testRevenueByCategoryWithCancelledOrdersExcluded(): void
    {
        $this->login();
        $carton = self::createProduct($this->event, 'Carton');
        $em = self::entityManager();
        $em->find(Product::class, $carton->getId())->setCategory('Cartons');
        $em->find(Product::class, $this->crepe->getId())->setCategory('Sucré');
        $em->flush();
        self::createOrder($this->event, [[$carton, 3]], OrderStatus::Served);
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        self::createOrder($this->event, [[$carton, 5]], OrderStatus::Cancelled);

        $crawler = $this->client->request('GET', '/admin/carnet');

        $rows = $crawler->filterXPath('//section[@aria-labelledby="categories-title"]//tbody/tr')->each(
            static fn ($tr) => array_map('trim', $tr->filterXPath('descendant::td')->each(static fn ($td) => $td->text())),
        );
        // Montants avec espace insécable avant « € », comme partout dans l'interface
        self::assertSame([['Sucré', '1', "2,00\u{a0}€"], ['Cartons', '3', "6,00\u{a0}€"]], $rows);
        self::assertCount(1, $crawler->filterXPath('//a[contains(@href, "/admin/carnet/export/categories")]'));
    }

    public function testTableServiceFiguresAndTableInHistory(): void
    {
        $this->login();
        $soda = self::createProduct($this->event, 'Soda');
        $atTable = self::createOrder($this->event, [[$this->crepe, 1], [$soda, 1]], OrderStatus::Served);
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        $cancelled = self::createOrder($this->event, [[$this->crepe, 3]], OrderStatus::Cancelled);
        foreach ([$atTable, $cancelled] as $order) {
            self::entityManager()->find(Order::class, $order->getId())->setTableNumber(304);
        }
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/admin/carnet');

        // Une commande à table (l'annulée ne compte pas) : crêpe et soda, 2,00 € chacun
        $kpi = $crawler->filterXPath('//div[contains(@class, "kpi")][span[.="Service à table"]]');
        self::assertSame(1, $kpi->count());
        self::assertStringContainsString('4,00', $kpi->text());
        self::assertStringContainsString('1 commande à table', $kpi->text());
        self::assertStringContainsString('Table 304', $crawler->filterXPath('//tr[td[contains(., "'.$atTable->getDisplayNumber().'")]]')->text());
    }

    public function testNoTableServiceFiguresForACounterOnlyEvent(): void
    {
        $this->login();
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);

        $crawler = $this->client->request('GET', '/admin/carnet');

        self::assertSame(0, $crawler->filterXPath('//div[contains(@class, "kpi")][span[.="Service à table"]]')->count());
    }

    public function testHistoryFilters(): void
    {
        $this->login();
        $a = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served, letter: 'A');
        $b = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Prep, letter: 'B');

        $crawler = $this->client->request('GET', '/admin/carnet?caisse=b');
        self::assertSame([$b->getDisplayNumber()], $this->historyNumbers($crawler));

        $crawler = $this->client->request('GET', '/admin/carnet?etat=served');
        self::assertSame([$a->getDisplayNumber()], $this->historyNumbers($crawler));

        $crawler = $this->client->request('GET', '/admin/carnet?numero='.strtolower($a->getDisplayNumber()));
        self::assertSame([$a->getDisplayNumber()], $this->historyNumbers($crawler));
    }

    public function testFilteringAndPagingComeBackToTheList(): void
    {
        $this->login();
        for ($i = 0; $i <= LogbookController::PER_PAGE; ++$i) {
            self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        }

        // Sans #historique, la page rechargée s'ouvre tout en haut, loin de la liste demandée
        $crawler = $this->client->request('GET', '/admin/carnet?etat=served');
        self::assertCount(1, $crawler->filterXPath('//section[@id="historique"]//table'));
        self::assertStringEndsWith('/admin/carnet#historique', $crawler->filterXPath('//form[contains(@class, "logbook-filters")]')->attr('action'));
        $older = $crawler->selectLink('Commandes plus anciennes')->attr('href');
        self::assertStringEndsWith('page=2#historique', $older);

        $crawler = $this->client->request('GET', $older);
        self::assertCount(1, $this->historyNumbers($crawler));
        self::assertStringEndsWith('page=1#historique', $crawler->selectLink('Commandes plus récentes')->attr('href'));
    }

    public function testHistoryUsesTheSameStepsAsEveryScreen(): void
    {
        $this->login();
        $kitchen = self::createOrder($this->event, [[$this->crepe, 1]], letter: 'A');
        // Ancienne étape « En préparation » : filtrée et affichée comme « À annoncer »
        $oldPrep = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Prep, letter: 'B');
        $ready = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced, letter: 'C');
        $counter = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served, letter: 'D');
        $atTable = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served, letter: 'E');
        $cancelled = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Cancelled, letter: 'F');
        self::entityManager()->find(Order::class, $atTable->getId())->setTableNumber(304);
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/admin/carnet');
        $pill = fn (Order $o): string => $crawler->filterXPath('//tr[td[contains(., "'.$o->getDisplayNumber().'")]]//td[@data-label="État"]/span')->attr('class').' '.
            $crawler->filterXPath('//tr[td[contains(., "'.$o->getDisplayNumber().'")]]//td[@data-label="État"]')->text();

        self::assertSame('pill st-new À annoncer', $pill($kitchen));
        self::assertSame('pill st-new À annoncer', $pill($oldPrep));
        self::assertSame('pill st-announced Annoncée', $pill($ready));
        self::assertSame('pill st-served Remise', $pill($counter));
        self::assertMatchesRegularExpression('/^pill st-served Partie · table 304 · \d{1,2} h \d{2}$/', $pill($atTable));
        self::assertSame('pill st-cancelled Annulée', $pill($cancelled));

        $crawler = $this->client->request('GET', '/admin/carnet?etat=new');
        self::assertEqualsCanonicalizing([$kitchen->getDisplayNumber(), $oldPrep->getDisplayNumber()], $this->historyNumbers($crawler));
        self::assertSame(['', 'new', 'announced', 'served', 'cancelled'], $crawler->filterXPath('//select[@id="etat"]/option')->each(fn ($o): string => (string) $o->attr('value')));
    }

    public function testPastEventCanBeShown(): void
    {
        $this->login();
        $past = self::createEvent('Carnaval', '-60 days', active: false);
        self::createOrder($past, [[self::createProduct($past, 'Beignet', kitchen: true), 3]], OrderStatus::Served);

        $this->client->request('GET', '/admin/carnet?evenement='.$past->getId());

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('« Carnaval »', $content);
        self::assertStringContainsString('3 × Beignet', $content);
        self::assertStringNotContainsString('Crêpe sucre</td>', $content);
    }

    public function testCancellationIsConfirmedTracedAndRemovesTheOrderFromTheKitchen(): void
    {
        $this->login();
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Prep);

        $crawler = $this->client->request('GET', '/admin/carnet/commande/'.$order->getId().'/annuler');
        self::assertStringContainsString('Annuler la commande '.$order->getDisplayNumber().' ?', (string) $this->client->getResponse()->getContent());
        self::assertSame(OrderStatus::Prep, $this->reload($order)->getStatus(), 'rien avant confirmation');

        $before = self::revisionsOf($this->event->getId());
        $this->client->submit($crawler->selectButton('Annuler la commande')->form());

        self::assertResponseRedirects('/admin/carnet?evenement='.$this->event->getId());
        self::assertSame(OrderStatus::Cancelled, $this->reload($order)->getStatus());
        self::assertRevisionsMoved($before, 1, 0, $this->event->getId(), 'la cuisine et les Arrivées voient l\'annulation');
        self::assertSame(1, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'order.cancel']));
        self::assertSame([], self::entityManager()->getRepository(Order::class)->findOpen($this->reload($order)->getEvent()));
    }

    public function testCancellationRequiresAValidCsrfToken(): void
    {
        $this->login();
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);

        $this->client->request('POST', '/admin/carnet/commande/'.$order->getId().'/annuler', ['_token' => 'faux']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(OrderStatus::New, $this->reload($order)->getStatus());
    }

    public function testCancelledOrderCannotBeCancelledAgain(): void
    {
        $this->login();
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Cancelled);

        $this->client->request('GET', '/admin/carnet/commande/'.$order->getId().'/annuler');

        self::assertResponseRedirects('/admin/carnet?evenement='.$this->event->getId());
        self::assertSame(0, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'order.cancel']));
    }

    public function testShortfallIsVisible(): void
    {
        $this->login();
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        $this->setTotal($order, 200, received: 150);

        $this->client->request('GET', '/admin/carnet');

        self::assertStringContainsString('Écart de caisse : '.$order->getDisplayNumber().' (il manque 0,50', (string) $this->client->getResponse()->getContent());
    }

    private function login(): void
    {
        $admin = (new AdminUser('camille'))->setPassword('inutile-ici');
        self::entityManager()->persist($admin);
        self::entityManager()->flush();
        $this->client->loginUser($admin);
    }

    private function setTotal(Order $order, int $total, int $received): void
    {
        $order = self::entityManager()->find(Order::class, $order->getId());
        $order->setTotalCents($total)->setAmountReceivedCents($received);
        self::entityManager()->flush();
    }

    private function reload(Order $order): Order
    {
        self::entityManager()->clear();

        return self::entityManager()->find(Order::class, $order->getId());
    }

    /** @return list<string> */
    private function historyNumbers(\Symfony\Component\DomCrawler\Crawler $crawler): array
    {
        return $crawler->filterXPath('//table[contains(@class, "history")]//tbody//td[contains(@class, "stack-title")]')->each(static fn ($td): string => trim($td->text()));
    }
}
