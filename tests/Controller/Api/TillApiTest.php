<?php

namespace App\Tests\Controller\Api;

use App\Entity\AuditLog;
use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\Product;
use App\Enum\DeviceRole;
use App\Enum\OrderStatus;
use App\Enum\PaymentMethod;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use App\Tests\RevisionsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class TillApiTest extends WebTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;
    use RevisionsTrait;

    private KernelBrowser $client;
    private Event $event;
    private string $token;
    /** @var array<string, int> identifiant d'article par nom */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $this->event = self::createEvent();
        $this->event->setDepositCents(100);
        $em = self::entityManager();
        $hotdog = $this->product('Hot-dog', 300, stock: 40, kitchen: true);
        $soda = $this->product('Soda', 150, stock: 60, deposit: true);
        $this->product('Café', 100);
        $crepe = $this->product('Crêpe sucre', 200, stock: 30, kitchen: true);
        $menu = $this->product('Menu Loto', 550, deposit: true);
        $menu->addComponent($hotdog)->addComponent($soda)->addComponent($crepe);
        $em->flush();
        foreach ($em->getRepository(Product::class)->findAll() as $p) {
            $this->ids[$p->getName()] = $p->getId();
        }

        [, $this->token] = self::createPairedDevice($this->event);
    }

    // --- Droits des rôles ---

    /** @return iterable<string, array{DeviceRole}> */
    public static function otherRoles(): iterable
    {
        yield 'cuisine' => [DeviceRole::Kitchen];
        yield 'affichage' => [DeviceRole::Display];
    }

    #[DataProvider('otherRoles')]
    public function testOnlyTillsCanReadTheMenuAndCreateOrders(DeviceRole $role): void
    {
        [, $token] = self::createPairedDevice($this->event, 'Autre tablette', $role);

        $this->client->request('GET', '/api/menu', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(403);

        $this->post($this->order(), $token);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->orderCount());
    }

    public function testWithoutTokenOrdersAreRefused(): void
    {
        $this->client->jsonRequest('POST', '/api/orders', $this->order());

        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->orderCount());
    }

    // --- Menu ---

    public function testMenuListsProductsWithRemainingStock(): void
    {
        $this->post($this->order(['Menu Loto' => 2, 'Soda' => 3]));
        self::assertResponseStatusCodeSame(201);

        $menu = $this->getMenu();

        self::assertSame('Loto de Noël', $menu['event']['name']);
        self::assertSame(100, $menu['event']['depositCents']);
        self::assertSame('A', $menu['tillLetter']);
        self::assertSame(1, $menu['lastNumber']);
        $byName = array_column($menu['products'], null, 'name');
        self::assertSame(38, $byName['Hot-dog']['remainingStock']);
        self::assertSame(55, $byName['Soda']['remainingStock']);
        self::assertNull($byName['Café']['remainingStock']);
        self::assertSame(28, $byName['Menu Loto']['remainingStock'], 'formule : plus petit stock de ses composants');
        self::assertSame([
            ['productId' => $this->ids['Hot-dog'], 'quantity' => 1],
            ['productId' => $this->ids['Soda'], 'quantity' => 1],
            ['productId' => $this->ids['Crêpe sucre'], 'quantity' => 1],
        ], $byName['Menu Loto']['components']);
        self::assertTrue($byName['Soda']['hasDeposit']);
        self::assertSame(150, $byName['Soda']['priceCents']);
    }

    public function testMenuFollowsTheCategoryOrderAndHidesComponents(): void
    {
        $em = self::entityManager();
        $em->find(Product::class, $this->ids['Hot-dog'])->setCategory('Composants');
        $em->find(Product::class, $this->ids['Soda'])->setCategory('Boissons');
        $em->find(Product::class, $this->ids['Café'])->setCategory('Boissons');
        $em->find(Product::class, $this->ids['Menu Loto'])->getEvent()->setMenuCategories([['name' => 'Boissons', 'color' => 'lagon']]);
        $em->flush();

        $menu = $this->getMenu();

        self::assertSame(['name' => 'Boissons', 'color' => 'lagon'], $menu['categories'][0]);
        self::assertNotContains('Composants', array_column($menu['categories'], 'name'));
        self::assertSame(['Boissons', 'Boissons'], \array_slice(array_column($menu['products'], 'category'), 0, 2), 'articles rangés dans l\'ordre des catégories');
        $byName = array_column($menu['products'], null, 'name');
        self::assertFalse($byName['Hot-dog']['soldAlone'], 'gardé pour décrire les formules, jamais dans la grille');
        self::assertNotNull($byName['Hot-dog']['remainingStock']);
    }

    public function testMenuOnlyShowsTheDeviceEvent(): void
    {
        $other = self::createEvent('Carnaval', active: false);
        self::entityManager()->persist(new Product($other, 'Beignet'));
        self::entityManager()->flush();

        self::assertNotContains('Beignet', array_column($this->getMenu()['products'], 'name'));
    }

    // --- Recalcul par le serveur ---

    public function testServerRecomputesTotalAndIgnoresTabletPrices(): void
    {
        $order = $this->order(['Hot-dog' => 2, 'Café' => 1], amount: 1000);
        $order['totalCents'] = 1;
        $order['lines'][0]['unitPriceCents'] = 1;
        $before = self::revisionsOf($this->event->getId());

        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertRevisionsMoved($before, 1, 0, $this->event->getId(), 'la cuisine voit la nouvelle commande');
        $this->post($order);
        self::assertRevisionsMoved($before, 1, 0, $this->event->getId(), 'commande rejouée : rien de nouveau');
        self::assertSame(700, $data['totalCents']);
        self::assertSame(1000, $data['amountReceivedCents']);
        self::assertSame(300, $data['changeCents']);
        self::assertSame('A1', $data['displayNumber']);
        self::assertSame(700, self::entityManager()->getRepository(Order::class)->findOneBy([])->getTotalCents());
    }

    public function testCashChangeComesWithItsBreakdown(): void
    {
        // 2 hot-dogs (6,00 €) + 1 crêpe (2,00 €) = 8,00 € ; 20 € reçus : 12,00 € à rendre
        $data = $this->post($this->order(['Hot-dog' => 2, 'Crêpe sucre' => 1], amount: 2000));

        self::assertSame(1200, $data['changeCents']);
        self::assertSame(['parts' => [['cents' => 1000, 'count' => 1], ['cents' => 200, 'count' => 1]], 'rest' => 0], $data['changeBreakdown']);
    }

    public function testNoBreakdownWithoutChange(): void
    {
        $data = $this->post($this->order(['Hot-dog' => 1], amount: 300));

        self::assertSame(0, $data['changeCents']);
        self::assertNull($data['changeBreakdown']);
    }

    public function testCardPaymentHasNoChange(): void
    {
        $data = $this->post($this->order(['Hot-dog' => 1], method: 'card', amount: 5000));

        self::assertResponseStatusCodeSame(201);
        self::assertSame('card', $data['paymentMethod']);
        self::assertNull($data['amountReceivedCents']);
        self::assertNull($data['changeCents']);
        self::assertSame(300, $data['cardCents']);
    }

    public function testCashAndCardMustAddUpToTheServerTotal(): void
    {
        // Hot-dog 3,00 + Café 1,00 = 4,00 : 1,50 en espèces, 2,50 au terminal
        $order = $this->order(['Hot-dog' => 1, 'Café' => 1], method: 'mixed', amount: 150);
        $order['cardCents'] = 250;
        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('mixed', $data['paymentMethod']);
        self::assertSame([150, 250, 0], [$data['amountReceivedCents'], $data['cardCents'], $data['changeCents']]);

        foreach ([[150, 200, 'exactement le total'], [400, 1, 'exactement le total'], [0, 400, 'exactement le total'], [150, 0, 'terminal'], [150, null, 'terminal'], [null, 250, 'espèces']] as $i => [$cash, $card, $message]) {
            $order = $this->order(['Hot-dog' => 1, 'Café' => 1], number: 10 + $i, method: 'mixed', amount: $cash);
            if (null !== $card) {
                $order['cardCents'] = $card;
            }
            $this->post($order);
            self::assertResponseStatusCodeSame(422, \sprintf('%s + %s', $cash ?? '—', $card ?? '—'));
            self::assertStringContainsString($message, $this->error());
        }
        self::assertSame(1, $this->orderCount());
    }

    public function testCashAndCardSentOfflineIsKeptWithItsShortfall(): void
    {
        // Prix changé depuis l'encaissement hors ligne : 4,00 au lieu de 3,50
        $order = $this->order(['Hot-dog' => 1, 'Café' => 1], method: 'mixed', amount: 100);
        $order['cardCents'] = 250;
        $order['offline'] = true;

        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(-50, $data['changeCents'], 'écart de caisse : il manque 0,50 en espèces');
    }

    public function testRefundCannotBePaidWithCashAndCard(): void
    {
        $order = $this->order([], method: 'mixed', returns: 1, amount: 0);
        $order['cardCents'] = 100;
        $this->post($order);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('espèces', $this->error());
    }

    public function testExactCashGivesNoChange(): void
    {
        $data = $this->post($this->order(['Hot-dog' => 1], amount: 300));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(0, $data['changeCents']);
    }

    public function testInsufficientCashIsRefused(): void
    {
        $this->post($this->order(['Hot-dog' => 1], amount: 299));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('inférieur au total', $this->error());
        self::assertSame(0, $this->orderCount());
    }

    public function testLabelsAndPricesAreFrozen(): void
    {
        $this->post($this->order(['Hot-dog' => 1]));
        $hotdog = self::entityManager()->find(Product::class, $this->ids['Hot-dog']);
        $hotdog->setName('Hot-dog XL')->setPriceCents(400);
        self::entityManager()->flush();
        self::entityManager()->clear();

        $line = self::entityManager()->getRepository(Order::class)->findOneBy([])->getLines()->first();
        self::assertSame('Hot-dog', $line->getLabel());
        self::assertSame(300, $line->getUnitPriceCents());
    }

    // --- Consigne ---

    public function testDepositIsAddedAutomatically(): void
    {
        $data = $this->post($this->order(['Soda' => 2, 'Menu Loto' => 1, 'Café' => 1], amount: 2000));

        self::assertResponseStatusCodeSame(201);
        $deposit = $this->line($data, 'consigne');
        self::assertSame('Consigne', $deposit['label']);
        self::assertSame(3, $deposit['quantity'], '2 sodas + 1 formule avec consigne');
        self::assertSame(100, $deposit['unitPriceCents']);
        self::assertSame(300 + 550 + 100 + 300, $data['totalCents']);
    }

    public function testBroughtGlassesAreNotCharged(): void
    {
        $order = $this->order(['Soda' => 3, 'Menu Loto' => 1, 'Café' => 1], amount: 2000);
        $order['lines'][0]['glassesBrought'] = 2;
        $order['lines'][1]['glassesBrought'] = 1;

        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->line($data, 'consigne')['quantity'], '3 sodas + 1 formule, 3 verres rapportés');
        self::assertSame(450 + 550 + 100 + 100, $data['totalCents']);
        self::assertSame(3, $data['glassesBrought']);

        // Tous rapportés : plus de ligne de consigne
        $order = $this->order(['Soda' => 1], number: 2);
        $order['lines'][0]['glassesBrought'] = 1;
        $data = $this->post($order);
        self::assertNull($this->line($data, 'consigne'));
        self::assertSame(150, $data['totalCents']);
    }

    public function testBroughtGlassesAreIgnoredWithoutDeposit(): void
    {
        $order = $this->order(['Café' => 1]);
        $order['lines'][0]['glassesBrought'] = 1;
        $data = $this->post($order);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(0, $data['glassesBrought'], 'article sans consigne : rien à déduire');

        $this->setDeposit(0);
        $order = $this->order(['Soda' => 1], number: 2);
        $order['lines'][0]['glassesBrought'] = 1;
        $data = $this->post($order);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(0, $data['glassesBrought']);
    }

    public function testTooManyBroughtGlassesAreClampedWhenSentOffline(): void
    {
        $order = $this->order(['Soda' => 2], amount: 300);
        $order['lines'][0]['glassesBrought'] = 5;
        $order['offline'] = true;

        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201, 'encaissée hors ligne : jamais perdue');
        self::assertSame(2, $data['glassesBrought']);
        self::assertNull($this->line($data, 'consigne'));
    }

    public function testNoDepositLineWhenEventHasNoDeposit(): void
    {
        $this->setDeposit(0);

        $data = $this->post($this->order(['Soda' => 2]));

        self::assertNull($this->line($data, 'consigne'));
        self::assertSame(300, $data['totalCents']);
    }

    public function testDepositReturnCombinedWithPurchase(): void
    {
        $data = $this->post($this->order(['Hot-dog' => 1], returns: 2, method: 'card'));

        self::assertResponseStatusCodeSame(201);
        $return = $this->line($data, 'retour_consigne');
        self::assertSame(-100, $return['unitPriceCents']);
        self::assertSame(-200, $return['totalCents']);
        self::assertSame(100, $data['totalCents']);
    }

    public function testDepositReturnAloneGivesCashBack(): void
    {
        $data = $this->post($this->order([], returns: 3, amount: null));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(-300, $data['totalCents']);
        self::assertSame(0, $data['amountReceivedCents']);
        self::assertSame(300, $data['changeCents'], 'somme à rendre au client');
        self::assertSame('served', $data['status']);
    }

    public function testNegativeTotalCannotBePaidByCard(): void
    {
        $this->post($this->order([], returns: 1, method: 'card'));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('espèces', $this->error());
    }

    public function testDepositReturnWithoutDepositIsRefused(): void
    {
        $this->setDeposit(0);

        $this->post($this->order(['Café' => 1], returns: 1));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('pas de consigne', $this->error());
    }

    // --- État ---

    public function testOrderWithKitchenItemStartsAsNew(): void
    {
        self::assertSame('new', $this->post($this->order(['Hot-dog' => 1, 'Café' => 1]))['status']);
    }

    public function testOrderWithoutKitchenItemIsServedImmediately(): void
    {
        self::assertSame('served', $this->post($this->order(['Café' => 2]))['status']);
    }

    public function testWithoutKitchenEveryOrderIsServedAndKeepsNoNote(): void
    {
        $this->setKitchen(false);
        $order = $this->order(['Hot-dog' => 1, 'Menu Loto' => 1]);
        $order['note'] = 'Sans moutarde';

        $data = $this->post($order);

        self::assertSame('served', $data['status']);
        self::assertNull($data['note']);
        self::assertSame(38, array_column($this->getMenu()['products'], null, 'name')['Hot-dog']['remainingStock'], 'le stock compte toujours');
    }

    public function testArticleSoldOnlyInFormulasStaysCountedAndAccepted(): void
    {
        $hotdog = self::entityManager()->find(Product::class, $this->ids['Hot-dog'])->setSoldAlone(false);
        self::entityManager()->flush();

        $byName = array_column($this->getMenu()['products'], null, 'name');
        self::assertFalse($byName['Hot-dog']['soldAlone']);
        self::assertTrue($byName['Menu Loto']['soldAlone']);
        self::assertTrue($byName['Café']['soldAlone']);

        // Vendu dans la formule : stock décompté ; seul (commande hors ligne d'avant le réglage) : accepté
        $this->post($this->order(['Menu Loto' => 1], number: 1));
        self::assertResponseStatusCodeSame(201);
        $this->post($this->order(['Hot-dog' => 1], number: 2) + ['offline' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(38, $this->stockOf('Hot-dog'));
        self::assertNotNull($hotdog->getId());
    }

    public function testTillSellsOnlyItsCategories(): void
    {
        $em = self::entityManager();
        $em->find(Product::class, $this->ids['Café'])->setCategory('Loto');
        $em->getRepository(Device::class)->findOneBy(['name' => 'Caisse buvette'])->setCategories(['Loto'])->setDirectSale(true);
        $em->flush();

        $menu = $this->getMenu();
        self::assertTrue($menu['directSale']);
        $byName = array_column($menu['products'], null, 'name');
        self::assertTrue($byName['Café']['soldHere']);
        self::assertFalse($byName['Soda']['soldHere']);
        self::assertFalse($byName['Menu Loto']['soldHere']);

        $this->post($this->order(['Café' => 2], number: 1));
        self::assertResponseStatusCodeSame(201);
        // Un article autorisé et un autre non : toute la commande est refusée, la tentative tracée
        $refused = $this->order(['Café' => 1, 'Soda' => 1, 'Menu Loto' => 1], number: 2);
        $this->post($refused);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Cette caisse ne vend pas « Soda »', $this->error());
        self::assertSame(1, $this->orderCount());
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM order_line l JOIN orders o ON o.id = l.order_id WHERE o.uuid = ?', [$refused['uuid']]), 'aucune ligne gardée');
        $audit = $em->getRepository(AuditLog::class);
        $log = $audit->findOneBy(['action' => 'order.category_rejected']);
        self::assertNotNull($log, 'refus noté dans le journal');
        self::assertSame('order:'.$refused['uuid'].' A2', $log->getSubject());
        self::assertStringEndsWith(' Caisse buvette', $log->getActor());
        self::assertStringStartsWith('tablette:', $log->getActor());
        self::assertEqualsCanonicalizing(['Soda', 'Menu Loto'], $log->getAfter()['articles']);
        self::assertEqualsCanonicalizing(['Divers'], $log->getAfter()['categories']);
        self::assertSame(['Loto'], $log->getAfter()['allowed']);
        self::assertSame(0, $audit->count(['action' => 'order.category_offline']));

        // Encaissée hors ligne avant le changement de réglage : l'argent est là, gardée et tracée
        $offline = $this->order(['Soda' => 1], number: 2) + ['offline' => true];
        $this->post($offline);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $this->orderCount());
        self::assertSame(1, $audit->count(['action' => 'order.category_rejected']));
        $log = $audit->findOneBy(['action' => 'order.category_offline']);
        self::assertSame('order:'.$offline['uuid'].' A2', $log?->getSubject());
        self::assertSame(['Soda'], $log->getAfter()['articles']);

        // Renvoyée une seconde fois (réponse perdue) : rien de recréé, rien de retracé
        $this->post($offline);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->orderCount());
        self::assertSame(1, $audit->count(['action' => 'order.category_offline']));
    }

    public function testTillAcceptsOnlyItsPaymentMethods(): void
    {
        $em = self::entityManager();
        $em->getRepository(Device::class)->findOneBy(['name' => 'Caisse buvette'])->setPaymentMethods([PaymentMethod::Cash]);
        $em->flush();

        $menu = $this->getMenu();
        self::assertSame(['cash'], $menu['paymentMethods']);
        self::assertSame('Espèces seulement', $menu['paymentMethodsLabel']);

        $this->post($this->order(['Café' => 1], number: 1));
        self::assertResponseStatusCodeSame(201);

        // Carte refusée, la tentative tracée
        $refused = $this->order(['Café' => 1], number: 2, method: 'card');
        $this->post($refused);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('n\'accepte pas le paiement « carte »', $this->error());
        self::assertSame(1, $this->orderCount());
        $audit = $em->getRepository(AuditLog::class);
        $log = $audit->findOneBy(['action' => 'order.payment_rejected']);
        self::assertSame('order:'.$refused['uuid'].' A2', $log?->getSubject());
        self::assertSame('card', $log->getAfter()['paymentMethod']);
        self::assertSame(['cash'], $log->getAfter()['allowed']);
        self::assertStringStartsWith('tablette:', $log->getActor());

        // Encaissée hors ligne avant le changement de réglage : gardée et tracée
        $this->post($this->order(['Café' => 1], number: 2, method: 'card') + ['offline' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $audit->count(['action' => 'order.payment_offline']));
        self::assertSame(1, $audit->count(['action' => 'order.payment_rejected']));
    }

    public function testOfferedOrderCashesNothingButCountsStock(): void
    {
        $em = self::entityManager();
        $till = $em->getRepository(Device::class)->findOneBy(['name' => 'Caisse buvette'])->setPaymentMethods([PaymentMethod::Cash, PaymentMethod::Offered]);
        $em->flush();
        self::assertSame(['cash'], $this->getMenu()['paymentMethods'], 'sans participation, pas de tampon : rien à offrir');

        $em = self::entityManager();
        $em->find(Event::class, $till->getEvent()->getId())->setParticipationCents(500);
        $em->flush();
        $menu = $this->getMenu();
        self::assertSame(['cash', 'offered'], $menu['paymentMethods']);
        self::assertSame('Espèces seulement', $menu['paymentMethodsLabel']);

        // Boisson avec consigne et plat : rien d'encaissé, pas de consigne, valeur gardée à part
        $order = $this->post($this->order(['Soda' => 2, 'Hot-dog' => 1], method: 'offered', amount: null));

        self::assertResponseStatusCodeSame(201);
        self::assertSame('offered', $order['paymentMethod']);
        self::assertSame(0, $order['totalCents']);
        self::assertSame(600, $order['offeredCents']);
        self::assertNull($order['changeCents']);
        self::assertSame(['article'], array_values(array_unique(array_column($order['lines'], 'kind'))));
        self::assertSame([0, 0], array_column($order['lines'], 'totalCents'));
        self::assertSame(58, $this->stockOf('Soda'));
        self::assertSame(39, $this->stockOf('Hot-dog'));
    }

    public function testParticipationIsPaidOnlyOnTillsThatTakeIt(): void
    {
        $em = self::entityManager();

        // Pas de participation pour l'événement
        $this->post($this->order([], number: 1) + ['participants' => 2]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('pas de participation APE pour cet événement', $this->error());

        $em->find(Event::class, $this->event->getId())->setParticipationCents(500);
        $em->flush();
        $menu = $this->getMenu();
        self::assertSame(500, $menu['event']['participationCents']);
        self::assertFalse($menu['takesParticipations']);

        // Caisse qui ne l'encaisse pas : refusée et tracée ; hors ligne, gardée et tracée
        $refused = $this->order([], number: 1) + ['participants' => 2];
        $this->post($refused);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('n\'encaisse pas les participations', $this->error());
        $audit = $em->getRepository(AuditLog::class);
        self::assertSame(['participants' => 2], $audit->findOneBy(['action' => 'order.participation_rejected'])?->getAfter());
        $this->post($this->order([], number: 1, amount: 1000) + ['participants' => 2, 'offline' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $audit->count(['action' => 'order.participation_offline']));

        $em = self::entityManager();
        $em->getRepository(Device::class)->findOneBy(['name' => 'Caisse buvette'])->setTakesParticipations(true);
        $em->flush();
        self::assertTrue($this->getMenu()['takesParticipations']);
        $order = $this->post($this->order(['Café' => 1], number: 2, amount: 2000) + ['participants' => 3]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1600, $order['totalCents'], '3 × 5,00 + café');
        $line = array_values(array_filter($order['lines'], static fn (array $l): bool => 'participation' === $l['kind']))[0];
        self::assertSame(['Participation APE', 3, 1500], [$line['label'], $line['quantity'], $line['totalCents']]);
        self::assertSame('served', $order['status']);

        $this->post($this->order([], number: 3) + ['participants' => 100]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testOfferedIsRefusedForParticipationReturnsAndTillsWithoutIt(): void
    {
        $em = self::entityManager();
        $em->find(Event::class, $this->event->getId())->setParticipationCents(500);
        $em->getRepository(Device::class)->findOneBy(['name' => 'Caisse buvette'])->setTakesParticipations(true);
        $em->flush();

        // Caisse sans « Offert » coché
        $this->post($this->order(['Soda' => 1], method: 'offered', amount: null));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('n\'accepte pas le paiement « offert', $this->error());

        $em->getRepository(Device::class)->findOneBy(['name' => 'Caisse buvette'])->setPaymentMethods([PaymentMethod::Cash, PaymentMethod::Offered]);
        $em->flush();

        $this->post($this->order(['Café' => 1], number: 2, method: 'offered', amount: null) + ['participants' => 1]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('La participation APE se paie', $this->error());

        $this->post($this->order(['Soda' => 1], number: 3, method: 'offered', amount: null, returns: 1));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Un retour de consigne se rend en espèces', $this->error());
        self::assertSame(0, $this->orderCount());

        // Hors ligne : gardée ; la participation reste facturée, non encaissée (écart signalé)
        $order = $this->post($this->order(['Café' => 1, 'Soda' => 1], number: 4, method: 'offered', amount: null) + ['participants' => 1, 'offline' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(500, $order['totalCents']);
        self::assertSame(250, $order['offeredCents']);
        self::assertSame(-500, $order['changeCents']);
    }

    public function testTillWithoutSettingAcceptsTheDefaultMethods(): void
    {
        $menu = $this->getMenu();

        self::assertSame(['cash', 'card', 'mixed'], $menu['paymentMethods']);
        self::assertNull($menu['paymentMethodsLabel']);
    }

    public function testTillWithoutCategoriesSellsTheWholeMenu(): void
    {
        $menu = $this->getMenu();
        self::assertFalse($menu['directSale']);
        self::assertSame([true], array_values(array_unique(array_column($menu['products'], 'soldHere'))));
    }

    public function testMenuTellsWhetherTheEventHasAKitchen(): void
    {
        $menu = $this->getMenu();
        self::assertTrue($menu['event']['withKitchen']);
        self::assertTrue(array_column($menu['products'], null, 'name')['Hot-dog']['goesToKitchen']);

        $this->setKitchen(false);
        $menu = $this->getMenu();
        self::assertFalse($menu['event']['withKitchen']);
        self::assertSame([false], array_values(array_unique(array_column($menu['products'], 'goesToKitchen'))));
    }

    // --- Idempotence ---

    public function testSameUuidDoesNotCreateADuplicate(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        $first = $this->post($order);
        self::assertResponseStatusCodeSame(201);

        // Même UUID, contenu différent : la commande d'origine est renvoyée telle quelle
        $order['lines'] = [['productId' => $this->ids['Café'], 'quantity' => 5]];
        $second = $this->post($order);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $second);
        self::assertSame(1, $this->orderCount());
    }

    public function testUuidOfAnotherDeviceIsRefused(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        $this->post($order);
        [, $otherToken] = self::createPairedDevice($this->event, 'Caisse 2');

        $this->post($order, $otherToken);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $this->orderCount());
    }

    // --- Numérotation ---

    public function testLetterComesFromTheTokenNotTheRequest(): void
    {
        [, $otherToken] = self::createPairedDevice($this->event, 'Caisse 2');
        $order = $this->order(['Café' => 1]);
        $order['tillLetter'] = 'A';

        $data = $this->post($order, $otherToken);

        self::assertSame('B1', $data['displayNumber']);
    }

    public function testEachTillNumbersIndependently(): void
    {
        [, $otherToken] = self::createPairedDevice($this->event, 'Caisse 2');

        $this->post($this->order(['Café' => 1], number: 1));
        self::assertResponseStatusCodeSame(201);
        $this->post($this->order(['Café' => 1], number: 1), $otherToken);
        self::assertResponseStatusCodeSame(201);
    }

    public function testTakenNumberReturnsTheNextFreeOne(): void
    {
        $this->post($this->order(['Café' => 1], number: 1));
        $this->post($this->order(['Café' => 1], number: 7));

        $this->post($this->order(['Café' => 1], number: 1));

        self::assertResponseStatusCodeSame(409);
        self::assertSame(8, $this->json()['nextNumber']);
        self::assertSame(2, $this->orderCount());
        self::assertSame(7, $this->getMenu()['lastNumber']);
    }

    public function testNumberingRestartsForEachEvent(): void
    {
        $this->post($this->order(['Café' => 1], number: 1));

        $next = self::createEvent('Carnaval');
        $carnival = self::entityManager()->find(Event::class, $next->getId());
        self::entityManager()->find(Event::class, $this->event->getId())->setActive(false);
        self::entityManager()->flush();
        $carnival->setDepositCents(0);
        self::entityManager()->persist((new Product($carnival, 'Beignet'))->setPriceCents(150));
        self::entityManager()->flush();
        [, $token] = self::createPairedDevice($carnival);

        self::assertSame(0, $this->getMenu($token)['lastNumber']);
        $beignet = $this->getMenu($token)['products'][0]['id'];
        $data = $this->post(['lines' => [['productId' => $beignet, 'quantity' => 1]]] + $this->order(number: 1), $token);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('A1', $data['displayNumber']);
    }

    // --- Stock : information, jamais une limite ---

    public function testStockNeverBlocksASale(): void
    {
        $data = $this->post($this->order(['Crêpe sucre' => 31], amount: 10000));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(-1, $this->stockOf('Crêpe sucre'));
        self::assertSame(-1, $this->stockOf('Menu Loto'));
        self::assertSame('new', $data['status']);
    }

    public function testCancelledOrdersGiveStockBack(): void
    {
        $this->post($this->order(['Hot-dog' => 5]));
        $order = self::entityManager()->getRepository(Order::class)->findOneBy([]);
        $order->setStatus(OrderStatus::Cancelled);
        self::entityManager()->flush();

        self::assertSame(40, $this->stockOf('Hot-dog'));
    }

    public function testFormulaSoldBeforeAChangeKeepsItsComponents(): void
    {
        $this->post($this->order(['Menu Loto' => 1]));

        // La formule perd la crêpe après la vente : la crêpe vendue reste décomptée
        $em = self::entityManager();
        $menu = $em->find(Product::class, $this->ids['Menu Loto']);
        $menu->removeComponent($em->find(Product::class, $this->ids['Crêpe sucre']));
        $em->flush();

        self::assertSame(29, $this->stockOf('Crêpe sucre'));
        self::assertSame(39, $this->stockOf('Hot-dog'));
    }

    public function testFormulaQuantitiesCountInStock(): void
    {
        // Une formule « 2 crêpes + 1 soda »
        $em = self::entityManager();
        $crepe = $em->find(Product::class, $this->ids['Crêpe sucre']);
        $duo = $this->product('Duo de crêpes', 350);
        $duo->addComponent($crepe, 2)->addComponent($em->find(Product::class, $this->ids['Soda']));
        $em->flush();
        $duoId = $duo->getId();

        $this->post(['lines' => [['productId' => $duoId, 'quantity' => 3]]] + $this->order());

        self::assertResponseStatusCodeSame(201);
        self::assertSame(30 - 6, $this->stockOf('Crêpe sucre'));
        self::assertSame(60 - 3, $this->stockOf('Soda'));
        self::assertSame(12, $this->stockOf('Duo de crêpes'), '24 crêpes restantes, 2 par formule');
        $line = $em->getRepository(Order::class)->findOneBy([])->getLines()->first();
        self::assertEqualsCanonicalizing([$this->ids['Crêpe sucre'], $this->ids['Crêpe sucre'], $this->ids['Soda']], $line->getComponentIds());
    }

    public function testMenuOnlySendsKnownIcons(): void
    {
        $em = self::entityManager();
        $em->find(Product::class, $this->ids['Café'])->setIcon('coffee');
        $em->find(Product::class, $this->ids['Soda'])->setIcon('🥤');
        $em->flush();

        $icons = array_column($this->getMenu()['products'], 'icon', 'name');

        self::assertSame('coffee', $icons['Café']);
        self::assertNull($icons['Soda']);
    }

    public function testRemovedProductKeepsItsSalesInHistory(): void
    {
        $this->post($this->order(['Hot-dog' => 1]));
        $em = self::entityManager();
        $em->remove($em->find(Product::class, $this->ids['Hot-dog']));
        $em->flush();
        $em->clear();

        $line = $em->getRepository(Order::class)->findOneBy([])->getLines()->first();
        self::assertNull($line->getProduct());
        self::assertSame('Hot-dog', $line->getLabel());
    }

    // --- Heure de la commande ---

    public function testTabletTimeIsKeptWhenPlausible(): void
    {
        $at = (new \DateTimeImmutable('-20 minutes'))->setTime((int) date('H', strtotime('-20 minutes')), (int) date('i', strtotime('-20 minutes')), 0);
        $data = $this->post($this->order(['Café' => 1], createdAt: $at->format('Y-m-d\TH:i:s.000P')));

        self::assertSame($at->getTimestamp(), (new \DateTimeImmutable($data['createdAt']))->getTimestamp());
    }

    public function testImplausibleTabletTimeIsReplaced(): void
    {
        foreach (['2020-01-01T10:00:00Z', (new \DateTimeImmutable('+1 hour'))->format(\DATE_ATOM), 'hier'] as $i => $createdAt) {
            $data = $this->post($this->order(['Café' => 1], number: $i + 1, createdAt: $createdAt));
            self::assertResponseStatusCodeSame(201);
            self::assertEqualsWithDelta(time(), (new \DateTimeImmutable($data['createdAt']))->getTimestamp(), 5, $createdAt);
        }
    }

    // --- Validation ---

    /** @return iterable<string, array{callable(array<string, mixed>, array<string, int>): array<string, mixed>, string}> */
    public static function invalidOrders(): iterable
    {
        yield 'UUID absent' => [static fn (array $o) => array_diff_key($o, ['uuid' => 1]), 'Identifiant'];
        yield 'UUID mal formé' => [static fn (array $o) => ['uuid' => 'pas-un-uuid'] + $o, 'Identifiant'];
        yield 'UUID en majuscules' => [static fn (array $o) => ['uuid' => strtoupper($o['uuid'])] + $o, 'Identifiant'];
        yield 'numéro absent' => [static fn (array $o) => array_diff_key($o, ['number' => 1]), 'Numéro'];
        yield 'numéro nul' => [static fn (array $o) => ['number' => 0] + $o, 'Numéro'];
        yield 'numéro texte' => [static fn (array $o) => ['number' => '3'] + $o, 'Numéro'];
        yield 'numéro trop grand' => [static fn (array $o) => ['number' => 100000] + $o, 'Numéro'];
        yield 'paiement inconnu' => [static fn (array $o) => ['paymentMethod' => 'cheque'] + $o, 'moyen de paiement'];
        yield 'commande vide' => [static fn (array $o) => ['lines' => []] + $o, 'vide'];
        yield 'lignes pas une liste' => [static fn (array $o) => ['lines' => ['a' => 1]] + $o, 'au plus'];
        yield 'trop de lignes' => [static fn (array $o) => ['lines' => array_map(static fn (int $i) => ['productId' => $i, 'quantity' => 1], range(1, 51))] + $o, 'au plus 50'];
        yield 'quantité nulle' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Café'], 'quantity' => 0]]] + $o, 'entre 1 et 99'];
        yield 'quantité 100' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Café'], 'quantity' => 100]]] + $o, 'entre 1 et 99'];
        yield 'quantité décimale' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Café'], 'quantity' => 1.5]]] + $o, 'invalide'];
        yield 'quantité texte' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Café'], 'quantity' => '2']]] + $o, 'invalide'];
        yield 'article en double' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Café'], 'quantity' => 1], ['productId' => $ids['Café'], 'quantity' => 1]]] + $o, 'deux fois'];
        yield 'article inconnu' => [static fn (array $o) => ['lines' => [['productId' => 999999, 'quantity' => 1]]] + $o, 'plus au menu'];
        yield 'retours négatifs' => [static fn (array $o) => ['depositReturns' => -1] + $o, 'gobelets'];
        yield 'retours 100' => [static fn (array $o) => ['depositReturns' => 100] + $o, 'gobelets'];
        yield 'verres rapportés de trop' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Soda'], 'quantity' => 1, 'glassesBrought' => 2]]] + $o, 'verres rapportés'];
        yield 'verres rapportés négatifs' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Soda'], 'quantity' => 1, 'glassesBrought' => -1]]] + $o, 'verres rapportés'];
        yield 'verres rapportés texte' => [static fn (array $o, array $ids) => ['lines' => [['productId' => $ids['Soda'], 'quantity' => 1, 'glassesBrought' => '1']]] + $o, 'verres rapportés'];
        yield 'montant reçu absent' => [static fn (array $o) => array_diff_key($o, ['amountReceivedCents' => 1]), 'montant reçu'];
        yield 'montant reçu négatif' => [static fn (array $o) => ['amountReceivedCents' => -5] + $o, 'montant reçu'];
        yield 'montant reçu décimal' => [static fn (array $o) => ['amountReceivedCents' => 10.5] + $o, 'montant reçu'];
        yield 'montant reçu démesuré' => [static fn (array $o) => ['amountReceivedCents' => 100001] + $o, 'montant reçu'];
    }

    /** @param callable(array<string, mixed>, array<string, int>): array<string, mixed> $change */
    #[DataProvider('invalidOrders')]
    public function testInvalidOrderIsRefused(callable $change, string $message): void
    {
        $this->post($change($this->order(['Café' => 1]), $this->ids));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, $this->error());
        self::assertSame(0, $this->orderCount());
    }

    public function testProductOfAnotherEventIsRefused(): void
    {
        $other = self::createEvent('Carnaval', active: false);
        $beignet = new Product($other, 'Beignet');
        self::entityManager()->persist($beignet);
        self::entityManager()->flush();

        $this->post(['lines' => [['productId' => $beignet->getId(), 'quantity' => 1]]] + $this->order());

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->orderCount());
    }

    public function testUnreadableBodyIsRefused(): void
    {
        $this->client->request('POST', '/api/orders', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{pas du json');

        self::assertResponseStatusCodeSame(400);
    }

    // --- Commandes encaissées hors ligne ---

    public function testOfflineOrderWithAnOutdatedPriceIsKeptAsACashShortfall(): void
    {
        // Encaissé hors ligne à l'ancien prix du hot-dog (2,50 €), passé à 3,00 € entre-temps
        $order = $this->order(['Hot-dog' => 1], amount: 250);
        $order['offline'] = true;

        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(300, $data['totalCents']);
        self::assertSame(-50, $data['changeCents'], 'écart de caisse visible : il manque 0,50 €');
        self::assertNull($data['changeBreakdown']);
    }

    public function testOfflineSendingIsKeptOnTheOrder(): void
    {
        $online = $this->order(['Hot-dog' => 1]);
        $offline = $this->order(['Hot-dog' => 1], number: 2) + ['offline' => true];
        $this->post($online);
        $this->post($offline);

        // Relues en base : ces heures servent à mesurer les attentes, sans compter les envois différés
        $connection = self::entityManager()->getConnection();
        $sent = $connection->fetchAllKeyValue('SELECT number, sent_offline FROM orders ORDER BY number');
        self::assertSame([1 => 0, 2 => 1], array_map(intval(...), $sent));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM orders WHERE received_at IS NULL'));
    }

    public function testOnlineOrderStillNeedsEnoughCash(): void
    {
        $order = $this->order(['Hot-dog' => 1], amount: 250);
        $order['offline'] = 'oui';

        $this->post($order);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->orderCount());
    }

    public function testOfflineOrderWithAProductRemovedSinceIsAccepted(): void
    {
        $em = self::entityManager();
        $em->find(Product::class, $this->ids['Café'])->archive();
        $em->flush();

        $order = $this->order(['Café' => 2], amount: 200);
        $order['offline'] = true;
        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Café', $data['lines'][0]['label']);
        self::assertNotContains('Café', array_column($this->getMenu()['products'], 'name'), 'plus proposé aux caisses');
    }

    // --- Remarque pour la cuisine ---

    public function testNoteIsKeptForTheKitchen(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        $order['note'] = '  Sans   moutarde  ';

        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Sans moutarde', $data['note']);
        self::assertSame('Sans moutarde', self::entityManager()->getRepository(Order::class)->findOneBy([])->getNote());
    }

    public function testNoteIsPlainTextOnOneLine(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        // Retour à la ligne, tabulation, caractère nul, inversion du sens d'écriture, espace insécable de largeur nulle
        $order['note'] = "Bien\ncuit\t\u{0000}svp\u{202E}<b>x</b>\u{200B}";

        $data = $this->post($order);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Bien cuit svp <b>x</b>', $data['note'], 'le HTML reste du texte : c\'est l\'écran qui l\'affiche avec textContent');
    }

    public function testNoteLengthIsCountedInCharacters(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        $order['note'] = str_repeat('é', Order::NOTE_MAX_LENGTH);
        $this->post($order);
        self::assertResponseStatusCodeSame(201);

        $order = $this->order(['Hot-dog' => 1], number: 2);
        $order['note'] = str_repeat('é', Order::NOTE_MAX_LENGTH + 1);
        $this->post($order);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('140 caractères', $this->error());
    }

    public function testNoteMustBeText(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        $order['note'] = ['sans oignons'];

        $this->post($order);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->orderCount());
    }

    public function testBlankNoteIsNoNote(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        $order['note'] = " \n ";

        self::assertNull($this->post($order)['note']);
    }

    public function testNoteIsDroppedWithoutKitchenItem(): void
    {
        $order = $this->order(['Café' => 1]);
        $order['note'] = 'Bien chaud';

        self::assertNull($this->post($order)['note']);
    }

    public function testReplayedOrderKeepsItsOriginalNote(): void
    {
        $order = $this->order(['Hot-dog' => 1]);
        $order['note'] = 'Sans moutarde';
        $this->post($order);

        $order['note'] = 'Autre chose';
        $data = $this->post($order);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Sans moutarde', $data['note']);
    }

    // --- Outils ---

    private function product(string $name, int $price, ?int $stock = null, bool $kitchen = false, bool $deposit = false): Product
    {
        $product = (new Product($this->event, $name))
            ->setPriceCents($price)
            ->setInitialStock($stock)
            ->setGoesToKitchen($kitchen)
            ->setHasDeposit($deposit);
        self::entityManager()->persist($product);

        return $product;
    }

    /**
     * @param array<string, int> $items quantité par nom d'article
     *
     * @return array<string, mixed>
     */
    private function order(array $items = ['Café' => 1], int $number = 1, string $method = 'cash', ?int $amount = 5000, int $returns = 0, ?string $createdAt = null): array
    {
        $order = [
            'uuid' => sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFF), random_int(0, 0xFFF), random_int(0, 0xFFF), random_int(0, 0xFFFFFFFFFFFF)),
            'number' => $number,
            'paymentMethod' => $method,
            'lines' => array_map(fn (string $name, int $qty) => ['productId' => $this->ids[$name] ?? 0, 'quantity' => $qty], array_keys($items), $items),
            'depositReturns' => $returns,
            'createdAt' => $createdAt ?? (new \DateTimeImmutable())->format(\DATE_ATOM),
        ];
        if (null !== $amount) {
            $order['amountReceivedCents'] = $amount;
        }

        return $order;
    }

    /**
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>
     */
    private function post(array $order, ?string $token = null): array
    {
        $this->client->jsonRequest('POST', '/api/orders', $order, ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)]);

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function getMenu(?string $token = null): array
    {
        $this->client->request('GET', '/api/menu', server: ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)]);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    private function stockOf(string $name): ?int
    {
        return array_column($this->getMenu()['products'], 'remainingStock', 'name')[$name];
    }

    /**
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>|null
     */
    private function line(array $order, string $kind): ?array
    {
        foreach ($order['lines'] as $line) {
            if ($kind === $line['kind']) {
                return $line;
            }
        }

        return null;
    }

    private function setKitchen(bool $withKitchen): void
    {
        self::entityManager()->find(Event::class, $this->event->getId())->setWithKitchen($withKitchen);
        self::entityManager()->flush();
    }

    private function setDeposit(int $cents): void
    {
        self::entityManager()->find(Event::class, $this->event->getId())->setDepositCents($cents);
        self::entityManager()->flush();
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function error(): string
    {
        return $this->json()['error'] ?? '';
    }

    private function orderCount(): int
    {
        return self::entityManager()->getRepository(Order::class)->count([]);
    }
}
