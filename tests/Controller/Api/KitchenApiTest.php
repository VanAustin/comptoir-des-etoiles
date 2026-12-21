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

class KitchenApiTest extends WebTestCase
{
    use FixturesTrait;
    use OrderFixturesTrait;
    use ResetDatabaseTrait;
    use RevisionsTrait;

    private KernelBrowser $client;
    private Event $event;
    private string $token;
    private Product $crepe;
    private Product $soda;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $this->event = self::createEvent();
        $this->crepe = self::createProduct($this->event, 'Crêpe sucre', kitchen: true);
        $this->soda = self::createProduct($this->event, 'Soda');
        [, $this->token] = self::createPairedDevice($this->event, 'Cuisine', DeviceRole::Kitchen);
    }

    // --- Droits des rôles ---

    /** @return iterable<string, array{DeviceRole}> */
    public static function otherRoles(): iterable
    {
        yield 'caisse' => [DeviceRole::Till];
        yield 'affichage' => [DeviceRole::Display];
    }

    #[DataProvider('otherRoles')]
    public function testOnlyKitchensCanReadAndAdvanceOrders(DeviceRole $role): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);
        [, $token] = self::createPairedDevice($this->event, 'Autre tablette', $role);

        $this->client->request('GET', '/api/orders', server: $this->auth($token));
        self::assertResponseStatusCodeSame(403);

        // Seule la passe fait avancer une commande : ni la caisse ni l'affichage
        foreach (['announced', 'served'] as $status) {
            $this->advance($order, $status, $token);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(OrderStatus::New, $this->reload($order)->getStatus());
    }

    #[DataProvider('otherRoles')]
    public function testOnlyKitchensCanReturnAnOrderToThePass(DeviceRole $role): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        [, $token] = self::createPairedDevice($this->event, 'Autre tablette', $role);

        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth($token));

        self::assertResponseStatusCodeSame(403);
        self::assertSame(OrderStatus::Served, $this->reload($order)->getStatus());
        self::assertSame(0, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'order.returned']));
    }

    public function testWithoutTokenOrdersAreNotShown(): void
    {
        self::createOrder($this->event, [[$this->crepe, 1]]);

        $this->client->request('GET', '/api/orders');

        self::assertResponseStatusCodeSame(401);
    }

    // --- Liste des commandes en cours ---

    public function testListsOpenOrdersOldestFirst(): void
    {
        $recent = self::createOrder($this->event, [[$this->crepe, 1]], createdAt: '-1 minute');
        $old = self::createOrder($this->event, [[$this->crepe, 2]], OrderStatus::Prep, createdAt: '-12 minutes');
        $ready = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced, createdAt: '-5 minutes');
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Cancelled);

        $data = $this->list();

        self::assertSame(
            [$old->getDisplayNumber(), $ready->getDisplayNumber(), $recent->getDisplayNumber()],
            array_column($data['orders'], 'displayNumber'),
        );
        self::assertSame(['prep', 'announced', 'new'], array_column($data['orders'], 'status'));
        // Heure du serveur dans l'en-tête Date (aussi sur une 304), plus dans le contenu
        self::assertArrayNotHasKey('serverTime', $data);
        self::assertEqualsWithDelta(time(), (new \DateTimeImmutable((string) $this->client->getResponse()->headers->get('Date')))->getTimestamp(), 5);
    }

    public function testTicketSeparatesKitchenAndCounterWithoutPrices(): void
    {
        self::createOrder($this->event, [[$this->crepe, 2], [$this->soda, 3]]);

        $ticket = $this->list()['orders'][0];

        self::assertSame([['label' => 'Crêpe sucre', 'quantity' => 2, 'components' => []]], $ticket['kitchenLines']);
        self::assertSame([['label' => 'Soda', 'quantity' => 3]], $ticket['counterLines']);
        $json = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Cents', $json, 'aucun montant pour la cuisine');
        self::assertStringNotContainsString('payment', $json);
    }

    public function testTicketShowsTheNote(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);
        $em = self::entityManager();
        $em->find(Order::class, $order->getId())->setNote('Sans sucre');
        $em->flush();

        self::assertSame('Sans sucre', $this->list()['orders'][0]['note']);
    }

    public function testFormulaShowsItsCompositionForTheWholeLine(): void
    {
        $duo = self::createProduct($this->event, 'Formule Duo', kitchen: true);
        $em = self::entityManager();
        $em->find(Product::class, $duo->getId())
            ->addComponent($em->find(Product::class, $this->crepe->getId()), 2)
            ->addComponent($em->find(Product::class, $this->soda->getId()));
        $em->flush();

        self::createOrder($this->event, [[$duo, 2]]);

        self::assertSame([[
            'label' => 'Formule Duo',
            'quantity' => 2,
            'components' => [
                ['label' => 'Crêpe sucre', 'quantity' => 4],
                ['label' => 'Soda', 'quantity' => 2],
            ],
        ]], $this->list()['orders'][0]['kitchenLines']);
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
        self::assertNotSame('', $etag);

        $this->client->request('GET', '/api/orders', server: $this->auth() + ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', (string) $this->client->getResponse()->getContent());

        // Apache ajoute « -gzip » à l'empreinte d'une réponse compressée
        $this->client->request('GET', '/api/orders', server: $this->auth() + ['HTTP_IF_NONE_MATCH' => substr($etag, 0, -1).'-gzip"']);
        self::assertResponseStatusCodeSame(304);

        self::createOrder($this->event, [[$this->crepe, 1]]);
        $this->client->request('GET', '/api/orders', server: $this->auth() + ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(2, $this->json()['orders']);
    }

    // --- Avancement ---

    public function testOrderIsAnnouncedThenServed(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);
        $before = self::revisionsOf($this->event->getId());

        foreach (['announced', 'served'] as $status) {
            $data = $this->advance($order, $status);
            self::assertResponseStatusCodeSame(200);
            self::assertSame($status, $data['status']);
            self::assertSame($status, $this->reload($order)->getStatus()->value);
        }

        $list = $this->list();
        self::assertSame([], $list['orders'], 'une commande partie quitte les commandes en cours');
        self::assertSame([$order->getUuid()], array_column($list['recent'], 'uuid'), '« Parties récemment »');
        self::assertRevisionsMoved($before, 2, 0, $this->event->getId(), 'une révision par étape');
    }

    public function testOrderStillInTheOldPrepStepIsShownAndAdvances(): void
    {
        // Commande « En préparation » au moment du déploiement : toujours en cuisine
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Prep);
        self::assertSame(['prep'], array_column($this->list()['orders'], 'status'));

        self::assertSame('announced', $this->advance($order, 'announced')['status']);
        self::assertSame('served', $this->advance($order, 'served')['status']);
        self::assertSame(OrderStatus::Served, $this->reload($order)->getStatus());
    }

    public function testOrderStillInTheOldReadyStepIsAnnouncedAndCanLeave(): void
    {
        // Commande « Prête » au moment du déploiement : déjà « Annoncée »
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Ready);
        self::assertSame(['ready'], array_column($this->list()['orders'], 'status'));

        $this->advance($order, 'announced');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(OrderStatus::Ready, $this->reload($order)->getStatus(), 'rien à changer');
        self::assertSame('served', $this->advance($order, 'served')['status']);
    }

    public function testEachStepKeepsItsTime(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], createdAt: '-3 minutes');
        self::assertEqualsWithDelta(time(), $this->reload($order)->getReceivedAt()?->getTimestamp(), 5, 'heure du serveur, pas celle de la tablette');
        self::assertNull($this->reload($order)->getAnnouncedAt());

        $this->advance($order, 'announced');
        $announcedAt = $this->reload($order)->getAnnouncedAt();
        self::assertNotNull($announcedAt);
        self::assertNull($this->reload($order)->getServedAt());

        $this->advance($order, 'served');
        self::assertNotNull($this->reload($order)->getServedAt());

        // Plateau revenu : la commande n'est plus partie, elle reste annoncée à la même heure
        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());
        self::assertNull($this->reload($order)->getServedAt());
        self::assertEquals($announcedAt, $this->reload($order)->getAnnouncedAt());
    }

    public function testAskingTheCurrentStatusAgainChangesNothing(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced);
        $updatedAt = $this->reload($order)->getUpdatedAt();
        $before = self::revisionsOf($this->event->getId());

        $data = $this->advance($order, 'announced');
        self::assertRevisionsMoved($before, 0, 0, $this->event->getId(), 'rien n\'a changé : les tablettes gardent leur 304');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('announced', $data['status']);
        self::assertEquals($updatedAt, $this->reload($order)->getUpdatedAt());
    }

    /** @return iterable<string, array{OrderStatus, string, string}> */
    public static function refusedSteps(): iterable
    {
        yield 'partir sans être annoncée' => [OrderStatus::New, 'served', 'n\'est plus à cette étape'];
        yield 'ancienne étape, partir sans être annoncée' => [OrderStatus::Prep, 'served', 'n\'est plus à cette étape'];
        yield 'déjà remise' => [OrderStatus::Served, 'announced', 'déjà été remise'];
        yield 'annulée' => [OrderStatus::Cancelled, 'announced', 'annulée'];
    }

    #[DataProvider('refusedSteps')]
    public function testRefusedStepReturnsTheCurrentStatus(OrderStatus $current, string $asked, string $message): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], $current);

        $data = $this->advance($order, $asked);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString($message, $data['error']);
        self::assertSame($current->value, $data['order']['status']);
        self::assertSame($current, $this->reload($order)->getStatus());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidStatuses(): iterable
    {
        yield 'annulation' => ['cancelled'];
        yield 'retour à nouvelle' => ['new'];
        yield 'ancienne étape « en préparation »' => ['prep'];
        yield 'ancienne étape « prête »' => ['ready'];
        yield 'inconnu' => ['done'];
        yield 'absent' => [null];
        yield 'tableau' => [['announced']];
    }

    #[DataProvider('invalidStatuses')]
    public function testInvalidStatusIsRefused(mixed $status): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);

        $this->client->jsonRequest('POST', '/api/orders/'.$order->getUuid().'/status', ['status' => $status], $this->auth());

        self::assertResponseStatusCodeSame(400);
        self::assertSame(OrderStatus::New, $this->reload($order)->getStatus());
    }

    public function testUnreadableBodyIsRefused(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);

        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/status', server: $this->auth() + ['CONTENT_TYPE' => 'application/json'], content: '{pas du json');

        self::assertResponseStatusCodeSame(400);
    }

    public function testUnknownOrderIsNotFound(): void
    {
        $this->client->jsonRequest('POST', '/api/orders/'.self::uuid().'/status', ['status' => 'announced'], $this->auth());
        self::assertResponseStatusCodeSame(404);

        $this->client->jsonRequest('POST', '/api/orders/pas-un-uuid/status', ['status' => 'announced'], $this->auth());
        self::assertResponseStatusCodeSame(404);
    }

    public function testOrderOfAnotherEventCannotBeAdvanced(): void
    {
        $other = self::createEvent('Carnaval', active: false);
        $order = self::createOrder($other, [[self::createProduct($other, 'Beignet', kitchen: true), 1]]);

        $this->advance($order, 'announced');

        self::assertResponseStatusCodeSame(404);
        self::assertSame(OrderStatus::New, $this->reload($order)->getStatus());
    }

    // --- Parties récemment et retour à la passe ---

    public function testRecentlyServedListShowsOnlyKitchenOrdersOfTheLast15Minutes(): void
    {
        $justLeft = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        $longAgo = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        $this->servedMinutesAgo($longAgo, 16);
        // Boissons seules : remises dès l'encaissement, jamais passées par la passe
        self::createOrder($this->event, [[$this->soda, 1]], OrderStatus::Served);
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Cancelled);

        $recent = $this->list()['recent'];

        self::assertSame([$justLeft->getUuid()], array_column($recent, 'uuid'));
        self::assertSame('served', $recent[0]['status']);
        self::assertArrayHasKey('tableNumber', $recent[0]);
        self::assertArrayHasKey('zone', $recent[0]);
    }

    public function testOrderBackAtThePassIsAnnouncedAgainAndTraced(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        $this->servedMinutesAgo($order, 14);
        $before = self::revisionsOf($this->event->getId());

        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('announced', $this->json()['status']);
        self::assertSame(OrderStatus::Announced, $this->reload($order)->getStatus());
        self::assertRevisionsMoved($before, 1, 0, $this->event->getId(), 'les écrans voient la commande revenir');
        $list = $this->list();
        self::assertSame([$order->getUuid()], array_column($list['orders'], 'uuid'), 'de nouveau dans « Annoncées »');
        self::assertSame([], $list['recent']);

        $log = self::entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'order.returned']);
        self::assertNotNull($log, 'retour à la passe tracé');
        self::assertStringStartsWith('tablette:', $log->getActor());
        self::assertSame('order:'.$order->getId().' '.$order->getDisplayNumber(), $log->getSubject());
        self::assertSame('served', $log->getBefore()['status']);
        self::assertSame(['status' => 'announced'], $log->getAfter());
    }

    public function testReturningTwiceChangesNothing(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());
        $before = self::revisionsOf($this->event->getId());

        // Deux tablettes cuisine : le second appui ne change rien
        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('announced', $this->json()['status']);
        self::assertRevisionsMoved($before, 0, 0, $this->event->getId(), 'rien n\'a changé');
        self::assertSame(1, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'order.returned']));
    }

    public function testOrderLeftMoreThan15MinutesAgoCannotComeBack(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served);
        $this->servedMinutesAgo($order, 16);

        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('plus de 15 minutes', $this->json()['error']);
        self::assertSame('served', $this->json()['order']['status']);
        self::assertSame(OrderStatus::Served, $this->reload($order)->getStatus());
        self::assertSame(0, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'order.returned']));
    }

    /** @return iterable<string, array{OrderStatus, string}> */
    public static function notLeftOrders(): iterable
    {
        yield 'en cuisine' => [OrderStatus::New, 'n\'est plus à cette étape'];
        yield 'ancienne étape' => [OrderStatus::Prep, 'n\'est plus à cette étape'];
        yield 'annulée' => [OrderStatus::Cancelled, 'annulée'];
    }

    #[DataProvider('notLeftOrders')]
    public function testOnlyAnOrderThatLeftCanComeBack(OrderStatus $status, string $message): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], $status);

        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString($message, $this->json()['error']);
        self::assertSame($status, $this->reload($order)->getStatus());
    }

    public function testCounterOnlyOrderNeverWentThroughThePass(): void
    {
        $order = self::createOrder($this->event, [[$this->soda, 1]], OrderStatus::Served);

        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('pas passée en cuisine', $this->json()['error']);
        self::assertSame(OrderStatus::Served, $this->reload($order)->getStatus());
    }

    public function testOrderOfAnotherEventCannotComeBack(): void
    {
        $other = self::createEvent('Carnaval', active: false);
        $order = self::createOrder($other, [[self::createProduct($other, 'Beignet', kitchen: true), 1]], OrderStatus::Served);

        $this->client->request('POST', '/api/orders/'.$order->getUuid().'/return', server: $this->auth());

        self::assertResponseStatusCodeSame(404);
        self::assertSame(OrderStatus::Served, $this->reload($order)->getStatus());
    }

    // --- Outils ---

    /** Heure de départ de la commande, reculée directement en base. */
    // --- « Annuler » : dernier appui touché par erreur ---

    public function testAnnouncedThenServedCanBeUndoneOneStepAtATime(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);
        $this->advance($order, 'announced');
        $announcedAt = $this->reload($order)->getAnnouncedAt();
        $this->advance($order, 'served');
        $before = self::revisionsOf($this->event->getId());

        self::assertSame('announced', $this->undo($order, 'served')['status']);
        self::assertNull($this->reload($order)->getServedAt());
        self::assertEquals($announcedAt, $this->reload($order)->getAnnouncedAt());

        self::assertSame('new', $this->undo($order, 'announced')['status']);
        self::assertNull($this->reload($order)->getAnnouncedAt());
        self::assertRevisionsMoved($before, 2, 0, $this->event->getId(), 'les autres écrans voient chaque annulation');

        $logs = self::entityManager()->getRepository(AuditLog::class)->findBy(['action' => 'order.undo'], ['id' => 'ASC']);
        self::assertCount(2, $logs);
        self::assertStringStartsWith('tablette:', $logs[0]->getActor());
        self::assertSame([['status' => 'served'], ['status' => 'announced']], [$logs[0]->getBefore(), $logs[0]->getAfter()]);
    }

    public function testUndoingAPressThatNeverArrivedChangesNothing(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]]);
        $before = self::revisionsOf($this->event->getId());

        self::assertSame('new', $this->undo($order, 'announced')['status']);

        self::assertResponseStatusCodeSame(200);
        self::assertRevisionsMoved($before, 0, 0, $this->event->getId(), 'rien n\'a changé');
        self::assertSame(0, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'order.undo']));
    }

    /** @return iterable<string, array{OrderStatus, string}> */
    public static function refusedUndos(): iterable
    {
        yield 'annoncer, alors que le plateau est parti' => [OrderStatus::Served, 'announced'];
        yield 'partie, alors qu\'elle n\'est pas annoncée' => [OrderStatus::New, 'served'];
        yield 'commande annulée par l\'administration' => [OrderStatus::Cancelled, 'announced'];
    }

    #[DataProvider('refusedUndos')]
    public function testUndoIsRefusedFromAnotherStep(OrderStatus $status, string $undone): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], $status);

        $data = $this->undo($order, $undone);

        self::assertResponseStatusCodeSame(409);
        self::assertSame($status->value, $data['order']['status'], 'état actuel renvoyé');
        self::assertSame($status, $this->reload($order)->getStatus());
    }

    public function testUndoIsRefusedAfterAMinute(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced);
        self::entityManager()->getConnection()->executeStatement(
            'UPDATE orders SET announced_at = :at WHERE id = :id',
            ['at' => (new \DateTimeImmutable('-61 seconds'))->format('Y-m-d H:i:s'), 'id' => $order->getId()],
        );
        self::entityManager()->clear();

        $this->undo($order, 'announced');

        self::assertResponseStatusCodeSame(409);
        self::assertSame(OrderStatus::Announced, $this->reload($order)->getStatus());
    }

    public function testDrinksHandedOverAtTheCounterCannotBeUndoneFromThePass(): void
    {
        $soda = self::createProduct($this->event, 'Soda');
        $order = self::createOrder($this->event, [[$soda, 1]], OrderStatus::Served);

        $this->undo($order, 'served');

        self::assertResponseStatusCodeSame(409);
    }

    public function testUndoRefusesUnknownStepsAndOtherRoles(): void
    {
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced);
        foreach (['new', 'cancelled', 'ready', 'done'] as $status) {
            $this->undo($order, $status);
            self::assertResponseStatusCodeSame(400);
        }

        foreach ([DeviceRole::Till, DeviceRole::Display] as $role) {
            [, $token] = self::createPairedDevice($this->event, 'Autre '.$role->value, $role);
            $this->undo($order, 'announced', $token);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(OrderStatus::Announced, $this->reload($order)->getStatus());
    }

    /** @return array<string, mixed> */
    private function undo(Order $order, string $status, ?string $token = null): array
    {
        $this->client->jsonRequest('POST', '/api/orders/'.$order->getUuid().'/undo', ['status' => $status], $this->auth($token));

        return $this->json();
    }

    private function servedMinutesAgo(Order $order, int $minutes): void
    {
        self::entityManager()->getConnection()->executeStatement(
            'UPDATE orders SET updated_at = :at WHERE id = :id',
            ['at' => (new \DateTimeImmutable(\sprintf('-%d minutes', $minutes)))->format('Y-m-d H:i:s'), 'id' => $order->getId()],
        );
        // L'entité gardée en mémoire aurait encore l'ancienne heure
        self::entityManager()->clear();
    }

    /** @return array<string, string> */
    private function auth(?string $token = null): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? $this->token)];
    }

    /** @return array<string, mixed> */
    private function list(): array
    {
        $this->client->request('GET', '/api/orders', server: $this->auth());
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function advance(Order $order, string $status, ?string $token = null): array
    {
        $this->client->jsonRequest('POST', '/api/orders/'.$order->getUuid().'/status', ['status' => $status], $this->auth($token));

        return $this->json();
    }

    private function reload(Order $order): Order
    {
        self::entityManager()->clear();

        return self::entityManager()->find(Order::class, $order->getId());
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }
}
