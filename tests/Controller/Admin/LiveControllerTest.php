<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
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

/** Page « En direct » : administration seulement, lecture seule, même interrogation que la cuisine. */
class LiveControllerTest extends WebTestCase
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
        self::getContainer()->get('cache.rate_limiter')->clear();
        $this->event = self::createEvent('Loto de Noël');
        $this->crepe = self::createProduct($this->event, 'Crêpe confidentielle', kitchen: true);
    }

    // --- Droits ---

    /** @return iterable<string, array{string}> */
    public static function urls(): iterable
    {
        yield 'page' => ['/admin/direct'];
        yield 'commandes' => ['/admin/direct/commandes'];
    }

    #[DataProvider('urls')]
    public function testReservedToTheAdministration(string $url): void
    {
        $this->client->request('GET', $url);

        self::assertResponseRedirects('/login');
    }

    /** @return iterable<string, array{DeviceRole}> */
    public static function roles(): iterable
    {
        foreach (DeviceRole::cases() as $role) {
            yield $role->value => [$role];
        }
    }

    #[DataProvider('roles')]
    public function testTabletTokenGivesNoAccess(DeviceRole $role): void
    {
        self::createOrder($this->event, [[$this->crepe, 1]]);
        [, $token] = self::createPairedDevice($this->event, 'Tablette', $role);

        $this->client->request('GET', '/admin/direct/commandes', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseRedirects('/login');
        self::assertStringNotContainsString('displayNumber', (string) $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string, string}> */
    public static function writes(): iterable
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method.' page' => [$method, '/admin/direct'];
            yield $method.' commandes' => [$method, '/admin/direct/commandes'];
        }
    }

    #[DataProvider('writes')]
    public function testReadOnly(string $method, string $url): void
    {
        $this->login();
        $order = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced);
        $before = self::revisionsOf($this->event->getId());

        $this->client->request($method, $url, ['status' => 'served']);

        self::assertResponseStatusCodeSame(405);
        self::assertSame(OrderStatus::Announced, self::entityManager()->find(Order::class, $order->getId())->getStatus());
        self::assertRevisionsMoved($before, 0, 0, $this->event->getId(), 'rien n\'a changé');
    }

    public function testPageHasNoActionOnOrders(): void
    {
        $this->login();
        self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced);

        $crawler = $this->client->request('GET', '/admin/direct');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//script[@type="module" and @src="/js/live.js"]'));
        self::assertCount(0, $crawler->filterXPath('//main//form'), 'aucun formulaire');
        self::assertCount(0, $crawler->filterXPath('//main//button'), 'aucun bouton');
        // Les commandes ne sont pas dans la page : elles arrivent par l'interrogation
        self::assertStringNotContainsString('Crêpe confidentielle', (string) $this->client->getResponse()->getContent());
    }

    // --- Contenu ---

    public function testListsEveryOrderOfTheActiveEventWithoutAmountsOrItems(): void
    {
        $this->login();
        $new = self::createOrder($this->event, [[$this->crepe, 1]], createdAt: '-12 minutes');
        $ready = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Announced, createdAt: '-8 minutes');
        $served = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Served, createdAt: '-6 minutes');
        $cancelled = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Cancelled, createdAt: '-4 minutes');
        $oldPrep = self::createOrder($this->event, [[$this->crepe, 1]], OrderStatus::Prep, createdAt: '-2 minutes');
        self::entityManager()->find(Order::class, $served->getId())->setTableNumber(304);
        self::entityManager()->flush();
        $other = self::createEvent('Carnaval', active: false);
        self::createOrder($other, [[self::createProduct($other, 'Beignet', kitchen: true), 1]]);

        $data = $this->orders();

        self::assertSame(
            [$new->getDisplayNumber(), $ready->getDisplayNumber(), $served->getDisplayNumber(), $cancelled->getDisplayNumber(), $oldPrep->getDisplayNumber()],
            array_column($data['orders'], 'displayNumber'),
        );
        self::assertSame(['new', 'announced', 'served', 'cancelled', 'prep'], array_column($data['orders'], 'status'));
        self::assertSame(304, $data['orders'][2]['tableNumber']);
        self::assertSame(['displayNumber', 'status', 'tableNumber', 'createdAt', 'updatedAt'], array_keys($data['orders'][0]));
        $json = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Crêpe', $json, 'aucun article');
        self::assertStringNotContainsString('Cents', $json, 'aucun montant');
    }

    public function testUnchangedListAnswersNotModified(): void
    {
        $this->login();
        self::createOrder($this->event, [[$this->crepe, 1]]);
        // Révisions augmentées en SQL : l'événement gardé en mémoire par les tests serait en retard
        self::entityManager()->clear();
        $this->orders();
        $etag = (string) $this->client->getResponse()->getEtag();
        // Jamais gardée par un intermédiaire (Symfony ajoute max-age=0 quand une session est ouverte)
        self::assertStringContainsString('no-cache', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->request('GET', '/admin/direct/commandes', server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);

        self::createOrder($this->event, [[$this->crepe, 1]]);
        self::entityManager()->clear();
        $this->client->request('GET', '/admin/direct/commandes', server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testWithoutActiveEvent(): void
    {
        $this->login();
        $em = self::entityManager();
        $em->find(Event::class, $this->event->getId())->setActive(false);
        $em->flush();

        $this->client->request('GET', '/admin/direct');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun événement actif', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/direct/commandes');
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Aucun événement actif', $this->json()['error']);
    }

    public function testAdministrationHomeLinksToIt(): void
    {
        $this->login();

        $crawler = $this->client->request('GET', '/admin');

        self::assertCount(1, $crawler->filterXPath('//a[@href="/admin/direct"]'));
    }

    // --- Outils ---

    private function login(): void
    {
        $admin = (new AdminUser('camille'))->setPassword('inutile-ici');
        self::entityManager()->persist($admin);
        self::entityManager()->flush();
        $this->client->loginUser($admin);
    }

    /** @return array<string, mixed> */
    private function orders(): array
    {
        $this->client->request('GET', '/admin/direct/commandes');
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }
}
