<?php

namespace App\Tests\Controller\Api;

use App\Entity\AuditLog;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\Product;
use App\Enum\DeviceRole;
use App\Enum\OrderStatus;
use App\Tests\FixturesTrait;
use App\Tests\OrderFixturesTrait;
use App\Tests\ResetDatabaseTrait;
use App\Tests\RevisionsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class TillTrackingApiTest extends WebTestCase
{
    use FixturesTrait;
    use OrderFixturesTrait;
    use ResetDatabaseTrait;
    use RevisionsTrait;

    private KernelBrowser $client;
    private Event $event;
    private string $token;
    private Product $crepe;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $this->event = self::createEvent();
        $this->crepe = self::createProduct($this->event, 'Crêpe sucre', kitchen: true);
        // Première caisse appairée : lettre A
        [, $this->token] = self::createPairedDevice($this->event);
    }

    /** @return iterable<string, array{DeviceRole}> */
    public static function otherRoles(): iterable
    {
        yield 'cuisine' => [DeviceRole::Kitchen];
        yield 'affichage' => [DeviceRole::Display];
    }

    #[DataProvider('otherRoles')]
    public function testOnlyTillsCanFollowOrders(DeviceRole $role): void
    {
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced);
        [, $token] = self::createPairedDevice($this->event, 'Autre tablette', $role);

        $this->client->request('GET', '/api/till/orders', server: $this->auth($token));
        self::assertResponseStatusCodeSame(403);
    }

    public function testListsOpenOrdersOfAllTillsWithoutAmountsOrItems(): void
    {
        $mine = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Prep, createdAt: '-6 minutes');
        $other = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced, letter: 'B', createdAt: '-4 minutes');
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Cancelled);

        $data = $this->list();

        self::assertSame([$mine->getDisplayNumber(), $other->getDisplayNumber()], array_column($data['orders'], 'displayNumber'));
        self::assertSame(['prep', 'announced'], array_column($data['orders'], 'status'));
        self::assertSame([true, false], array_column($data['orders'], 'mine'), 'commandes de cette caisse repérées');
        // Ni montant ni article ; le numéro de table sert au filtre « À table » (service à table)
        self::assertSame(['uuid', 'displayNumber', 'status', 'createdAt', 'updatedAt', 'mine', 'tableNumber'], array_keys($data['orders'][0]));
        self::assertArrayNotHasKey('serverTime', $data, 'heure du serveur : en-tête Date');
    }

    public function testPanelShowsEveryStepOfThisTillOnlyWithoutAmountsOrItems(): void
    {
        $new = self::createOrder($this->event, [[$this->crepe, 1]], createdAt: '-9 minutes');
        $served = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served, createdAt: '-7 minutes');
        $cancelled = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Cancelled, createdAt: '-5 minutes');
        $oldPrep = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Prep, createdAt: '-3 minutes');
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced, letter: 'B');
        self::entityManager()->find(Order::class, $served->getId())->setTableNumber(304);
        self::entityManager()->flush();
        $other = self::createEvent('Carnaval', active: false);
        self::createOrder($other, [[self::createProduct($other, 'Beignet', kitchen: true), 1]]);

        $data = $this->list();

        self::assertSame(
            [$new->getDisplayNumber(), $served->getDisplayNumber(), $cancelled->getDisplayNumber(), $oldPrep->getDisplayNumber()],
            array_column($data['mine'], 'displayNumber'),
            'commandes de la caisse A seulement, toutes étapes',
        );
        self::assertSame(['new', 'served', 'cancelled', 'prep'], array_column($data['mine'], 'status'));
        self::assertSame(304, $data['mine'][1]['tableNumber']);
        self::assertSame(['uuid', 'displayNumber', 'status', 'tableNumber', 'createdAt', 'updatedAt', 'note', 'lines'], array_keys($data['mine'][0]), 'jamais de montant');
        // Résumé de l'en-tête : toujours toutes les caisses, commandes en cours
        self::assertCount(3, $data['orders']);
    }

    public function testPanelGivesTheArticlesOfEachOrderWithoutPrices(): void
    {
        $soda = self::createProduct($this->event, 'Soda');
        $order = self::createOrder($this->event, [[$this->crepe, 2], [$soda, 1]]);
        self::entityManager()->find(Order::class, $order->getId())->setNote('Sans sucre');
        self::entityManager()->flush();
        self::createOrder($this->event, [[$this->crepe, 1]], letter: 'B');

        $mine = $this->list()['mine'];

        self::assertCount(1, $mine, 'les commandes des autres caisses restent sans détail');
        self::assertSame([['label' => 'Crêpe sucre', 'quantity' => 2, 'kitchen' => true], ['label' => 'Soda', 'quantity' => 1, 'kitchen' => false]], $mine[0]['lines']);
        self::assertSame('Sans sucre', $mine[0]['note']);
        self::assertArrayNotHasKey('lines', $this->list()['orders'][0]);
    }

    public function testOnlyTheDeviceEventIsShown(): void
    {
        $other = self::createEvent('Carnaval', active: false);
        self::createOrder($other, [[self::createProduct($other, 'Beignet', kitchen: true), 1]]);

        self::assertSame([], $this->list()['orders']);
    }

    public function testUnchangedListAnswersNotModified(): void
    {
        self::createOrder($this->event, [[$this->crepe, 1]]);
        $this->list();
        $etag = (string) $this->client->getResponse()->getEtag();

        $this->client->request('GET', '/api/till/orders', server: $this->auth() + ['HTTP_IF_NONE_MATCH' => $etag]);

        self::assertResponseStatusCodeSame(304);
    }

    // --- La caisse ne change jamais l'état d'une commande : seule la passe le fait ---

    /** @return iterable<string, array{OrderStatus}> */
    public static function anyStatus(): iterable
    {
        foreach (OrderStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    #[DataProvider('anyStatus')]
    public function testTillCannotChangeTheStatusOfAnOrder(OrderStatus $status): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], $status);
        $before = self::revisionsOf($this->event->getId());

        foreach (['announced', 'served', 'prep', 'cancelled'] as $asked) {
            $this->client->jsonRequest('POST', '/api/orders/'.$order->getUuid().'/status', ['status' => $asked], $this->auth());
            self::assertResponseStatusCodeSame(403, 'changer l\'état : réservé à la tablette cuisine');
        }
        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());
        self::assertResponseStatusCodeSame(403, 'retour à la passe : réservé à la tablette cuisine');

        self::assertSame($status, $this->reload($order)->getStatus());
        self::assertRevisionsMoved($before, 0, 0, $this->event->getId(), 'rien n\'a changé');
    }

    public function testFormerServeAtTheCounterRouteIsGone(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced);

        $this->client->request('POST', '/api/till/orders/'.$order->getUuid().'/served', server: $this->auth());

        self::assertResponseStatusCodeSame(404);
        self::assertSame(OrderStatus::Announced, $this->reload($order)->getStatus());
    }

    // --- « À remettre au comptoir » ---

    public function testListsOnlyTheCounterItemsThisTillStillHasToHandOver(): void
    {
        $soda = self::createProduct($this->event, 'Soda');
        $mixed = self::createOrder($this->event, [[$this->crepe, 1], [$soda, 2]], createdAt: '-5 minutes');
        $drink = self::createOrder($this->event, [[$soda, 1]], OrderStatus::Served, createdAt: '-3 minutes');
        self::createOrder($this->event, [[$this->crepe, 1]]);
        self::createOrder($this->event, [[$soda, 1]], OrderStatus::Cancelled);
        self::createOrder($this->event, [[$soda, 1]], letter: 'B');

        $toHandOver = $this->list()['toHandOver'];

        self::assertSame([$mixed->getDisplayNumber(), $drink->getDisplayNumber()], array_column($toHandOver, 'displayNumber'), 'cette caisse, la plus ancienne d\'abord');
        self::assertSame([['label' => 'Soda', 'quantity' => 2]], $toHandOver[0]['lines'], 'ni la crêpe, ni montant');
        self::assertSame(['uuid', 'displayNumber', 'tableNumber', 'createdAt', 'lines'], array_keys($toHandOver[0]));
    }

    public function testOnlyTheLastOrdersAreListed(): void
    {
        $soda = self::createProduct($this->event, 'Soda');
        for ($i = 0; $i < 22; ++$i) {
            $last = self::createOrder($this->event, [[$soda, 1]], OrderStatus::Served, createdAt: \sprintf('-%d minutes', 60 - $i));
        }

        $toHandOver = $this->list()['toHandOver'];

        self::assertCount(20, $toHandOver);
        self::assertSame($last->getDisplayNumber(), $toHandOver[19]['displayNumber']);
    }

    public function testGivenIsTracedOnceAndNeverChangesTheStatus(): void
    {
        $soda = self::createProduct($this->event, 'Soda');
        $order = self::createOrder($this->event, [[$this->crepe, 1], [$soda, 1]], OrderStatus::Announced);
        $updatedAt = $this->reload($order)->getUpdatedAt();
        $before = self::revisionsOf($this->event->getId());

        $this->give($order);
        self::assertResponseIsSuccessful();
        self::assertRevisionsMoved($before, 1, 0, $this->event->getId());
        self::assertSame([], $this->list()['toHandOver']);
        $order = $this->reload($order);
        self::assertSame(OrderStatus::Announced, $order->getStatus(), 'seule la passe fait avancer une commande');
        self::assertEquals($updatedAt, $order->getUpdatedAt());
        $givenAt = $order->getCounterGivenAt();
        self::assertNotNull($givenAt);

        // Réponse perdue, appui renvoyé : rien de plus
        $this->give($order);
        self::assertResponseIsSuccessful();
        self::assertRevisionsMoved($before, 1, 0, $this->event->getId());
        self::assertEquals($givenAt, $this->reload($order)->getCounterGivenAt());
        $logs = self::entityManager()->getRepository(AuditLog::class)->findBy(['action' => 'order.counter_given']);
        self::assertCount(1, $logs);
        self::assertStringContainsString($order->getDisplayNumber(), (string) $logs[0]->getSubject());
    }

    public function testGivenIsRefusedForAnotherTillACancelledOrderOrKitchenItemsOnly(): void
    {
        $soda = self::createProduct($this->event, 'Soda');
        $other = self::createEvent('Carnaval', active: false);
        $cases = [
            403 => self::createOrder($this->event, [[$soda, 1]], letter: 'B'),
            404 => self::createOrder($other, [[self::createProduct($other, 'Jus'), 1]]),
        ];
        foreach ($cases as $status => $order) {
            $this->give($order);
            self::assertResponseStatusCodeSame($status);
            self::assertNull($this->reload($order)->getCounterGivenAt());
        }
        foreach ([[[$soda, 1], OrderStatus::Cancelled], [[$this->crepe, 1], OrderStatus::New]] as [$line, $status]) {
            $order = self::createOrder($this->event, [$line], $status);
            $this->give($order);
            self::assertResponseStatusCodeSame(409);
            self::assertNull($this->reload($order)->getCounterGivenAt());
        }
    }

    #[DataProvider('otherRoles')]
    public function testOnlyTillsCanGive(DeviceRole $role): void
    {
        $order = self::createOrder($this->event, [[self::createProduct($this->event, 'Soda'), 1]]);
        [, $token] = self::createPairedDevice($this->event, 'Autre tablette', $role);

        $this->client->request('POST', '/api/till/orders/'.$order->getUuid().'/given', server: $this->auth($token));

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->reload($order)->getCounterGivenAt());
    }

    public function testNothingToHandOverWithoutKitchen(): void
    {
        self::createOrder($this->event, [[self::createProduct($this->event, 'Soda'), 1]], OrderStatus::Served);
        self::entityManager()->find(Event::class, $this->event->getId())->setWithKitchen(false);
        self::entityManager()->flush();

        self::assertSame([], $this->list()['toHandOver']);
    }

    private function give(Order $order): void
    {
        $this->client->request('POST', '/api/till/orders/'.$order->getUuid().'/given', server: $this->auth());
    }

    public function testTrackingAcceptsOnlyReading(): void
    {
        $this->client->request('POST', '/api/till/orders', server: $this->auth());

        self::assertResponseStatusCodeSame(405);
    }

    /** @return array<string, string> */
    private function auth(?string $token = null): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)];
    }

    /** @return array<string, mixed> */
    private function list(): array
    {
        $this->client->request('GET', '/api/till/orders', server: $this->auth());
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }


    private function reload(Order $order): Order
    {
        self::entityManager()->clear();

        return self::entityManager()->find(Order::class, $order->getId());
    }
}
