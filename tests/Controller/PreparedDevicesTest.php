<?php

namespace App\Tests\Controller;

use App\Entity\AdminUser;
use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Order;
use App\Enum\DeviceRole;
use App\Tests\FixturesTrait;
use App\Tests\OrderFixturesTrait;
use App\Tests\ResetDatabaseTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Postes préparés avant l'activation : jumelés à l'avance, en attente, puis ouverts sans nouveau jumelage. */
class PreparedDevicesTest extends WebTestCase
{
    use FixturesTrait;
    use OrderFixturesTrait;
    use ResetDatabaseTrait;

    private KernelBrowser $client;
    private Event $carnival;
    private int $crepe;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::createEvent('Essai', '+1 day');
        $this->carnival = self::createEvent('Carnaval', '+30 days', active: false);
        $this->crepe = (int) self::createProduct($this->carnival, 'Crêpe', kitchen: true)->setPriceCents(200)->getId();
        self::entityManager()->flush();
        [, $this->token] = self::createPairedDevice($this->carnival);
    }

    /** Une commande, en ligne ou gardée hors ligne, est refusée sans être enregistrée : la caisse la garde. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOrderIsRefusedBeforeActivationThenAcceptedOnce(bool $offline): void
    {
        $order = $this->order($offline);

        $refused = $this->api('POST', '/api/orders', $order);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('event_not_active', $refused['code']);
        self::assertStringContainsString('Carnaval', $refused['error']);
        self::assertSame(0, self::entityManager()->getRepository(Order::class)->count([]));

        $this->activate($this->carnival);

        // Même jeton, même commande : enregistrée une seule fois, même renvoyée
        $this->api('POST', '/api/orders', $order);
        self::assertResponseStatusCodeSame(201);
        $this->api('POST', '/api/orders', $order);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, self::entityManager()->getRepository(Order::class)->count([]));
    }

    #[TestWith([DeviceRole::Till, '/api/menu'])]
    #[TestWith([DeviceRole::Till, '/api/till/orders'])]
    #[TestWith([DeviceRole::Kitchen, '/api/orders'])]
    #[TestWith([DeviceRole::Kitchen, '/api/products'])]
    #[TestWith([DeviceRole::Display, '/api/board'])]
    public function testEveryScreenOpensAtActivation(DeviceRole $role, string $url): void
    {
        [, $this->token] = self::createPairedDevice($this->carnival, 'Poste', $role);

        self::assertSame('event_not_active', $this->api('GET', $url)['code']);
        self::assertFalse($this->api('GET', '/api/me')['event']['active']);

        $this->activate($this->carnival);

        self::assertTrue($this->api('GET', '/api/me')['event']['active']);
        $this->api('GET', $url);
        self::assertResponseIsSuccessful();
    }

    public function testTabletsOfThePreviousEventWaitAndComeBack(): void
    {
        $trial = self::entityManager()->getRepository(Event::class)->findOneBy(['name' => 'Essai']);
        [, $this->token] = self::createPairedDevice($trial);
        $this->activate($this->carnival);
        self::assertSame('event_not_active', $this->api('GET', '/api/menu')['code']);

        // Activé par erreur : le bon est réactivé, rien à refaire sur la tablette
        $this->activate($trial);
        $this->api('GET', '/api/menu');
        self::assertResponseIsSuccessful();
    }

    /** Connexion suivie même en attente : « Prêt pour ce soir ? » la voit. */
    public function testWaitingTabletIsSeen(): void
    {
        $this->api('GET', '/api/me');

        self::assertNotNull($this->device()->getLastSeenAt());
    }

    #[TestWith(['revoked'])]
    #[TestWith(['expired'])]
    public function testRevokedOrExpiredTabletIsNoLongerPaired(string $state): void
    {
        $device = $this->device();
        'revoked' === $state ? $device->setRevokedAt(new \DateTimeImmutable()) : $device->setExpiresAt(new \DateTimeImmutable('-1 second'));
        self::entityManager()->flush();

        $this->api('GET', '/api/me');
        self::assertResponseStatusCodeSame(401);
        $this->api('POST', '/api/orders', $this->order());
        self::assertResponseStatusCodeSame(401);
    }

    /** Date changée après le jumelage : le jeton expire le lendemain de la nouvelle date, à 6 h. */
    public function testChangingTheDateMovesTheExpiry(): void
    {
        $revoked = self::createPairedDevice($this->carnival, 'Retirée')[0];
        self::entityManager()->find(Device::class, $revoked->getId())->setRevokedAt(new \DateTimeImmutable());
        self::entityManager()->flush();
        $old = $this->device()->getExpiresAt();
        $date = $this->carnival->getDate()->modify('+7 days')->format('Y-m-d');
        $this->login();

        $this->client->request('GET', '/admin/evenements/'.$this->carnival->getId().'/modifier');
        $this->client->submitForm('Enregistrer l\'événement', ['date' => $date]);
        self::assertResponseRedirects('/admin?evenement='.$this->carnival->getId());

        $new = $this->device()->getExpiresAt()?->setTimezone(new \DateTimeZone('Europe/Paris'));
        self::assertSame((new \DateTimeImmutable($date.' +1 day'))->format('Y-m-d').' 06:00', $new?->format('Y-m-d H:i'));
        self::assertEquals($old, self::entityManager()->getRepository(Device::class)->findOneBy(['name' => 'Retirée'])?->getExpiresAt(), 'tablette révoquée inchangée');
    }

    public function testPrepareTabletsOfAnotherEvent(): void
    {
        $this->login();
        $id = $this->carnival->getId();

        $crawler = $this->client->request('GET', '/admin/postes');
        self::assertCount(0, $crawler->filterXPath('//main//table'), 'sans choix : l\'événement actif, encore sans tablette');

        $crawler = $this->client->request('GET', '/admin/postes?evenement='.$id);
        self::assertStringContainsString('Caisse buvette', $crawler->filterXPath('//main//table')->text());
        self::assertStringContainsString('En préparation', $crawler->filterXPath('//main')->text());

        $this->client->click($crawler->selectLink('Installer un poste')->link());
        $this->client->clickLink('Passe La cuisine : annonce et fait partir les commandes.');
        $this->client->submitForm('Créer et afficher le QR code');
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filterXPath('//canvas[@data-pair-url]'), 'code affiché avant l\'activation');
        self::assertCount(2, $crawler->filterXPath('//main//a[@href="/admin/postes?evenement='.$id.'"]'));
        self::assertSame('Carnaval', self::entityManager()->getRepository(Device::class)->findOneBy(['name' => 'Passe'])?->getEvent()->getName());

        // Réglages et révocation, avant l'activation aussi
        $this->client->request('GET', '/admin/postes/'.$this->device()->getId().'/reglages');
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/admin/postes?evenement='.$id);
        $this->client->submit($crawler->filterXPath('//tr[td="Caisse buvette"]//form[contains(@action, "revoquer")]')->form());
        self::assertResponseRedirects('/admin/postes?evenement='.$id);
        self::assertTrue($this->device()->isRevoked());
    }

    public function testFinishedOrUnknownEvent(): void
    {
        $past = self::createEvent('Halloween', '-3 days', active: false);
        $this->login();

        $crawler = $this->client->request('GET', '/admin/postes?evenement='.$past->getId());
        self::assertStringContainsString('Terminé', $crawler->filterXPath('//main')->text());
        self::assertCount(0, $crawler->selectLink('Installer un poste'));
        $this->client->request('GET', '/admin/postes/nouveau?evenement='.$past->getId());
        self::assertResponseRedirects('/admin/postes?evenement='.$past->getId());

        foreach (['/admin/postes', '/admin/postes/nouveau'] as $url) {
            $this->client->request('GET', $url.'?evenement=999999');
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testActivationPageAnnouncesTheTabletsThatWillOpen(): void
    {
        $this->login();
        $crawler = $this->client->request('GET', '/admin/evenements/'.$this->carnival->getId().'/activer');

        self::assertStringContainsString('1 tablette déjà jumelée s\'ouvrira toute seule', $crawler->filterXPath('//main')->text());
        $this->client->submitForm('Activer « Carnaval »');
        self::assertStringContainsString('Sa tablette s\'ouvre toute seule en 15 secondes environ.', $this->client->followRedirect()->filterXPath('//main | //*[contains(@class, "alert-info")]')->text());
    }

    public function testWaitingPageHoldsNoData(): void
    {
        $crawler = $this->client->request('GET', '/attente');

        self::assertResponseIsSuccessful();
        self::assertSame('/caisse', $crawler->filterXPath('//section[@id="waiting"]')->attr('data-till-url'));
        self::assertStringNotContainsString('Carnaval', (string) $this->client->getResponse()->getContent());
    }

    private function device(): Device
    {
        self::entityManager()->clear();

        return self::entityManager()->getRepository(Device::class)->findOneBy(['name' => 'Caisse buvette', 'event' => $this->carnival->getId()]) ?? self::fail('caisse introuvable');
    }

    private function activate(Event $event): void
    {
        $em = self::entityManager();
        $em->clear();
        foreach ($em->getRepository(Event::class)->findAll() as $e) {
            $e->setActive($e->getId() === $event->getId());
        }
        $em->flush();
    }

    /** @return array<string, mixed> */
    private function order(bool $offline = false): array
    {
        return ['uuid' => self::uuid(), 'number' => 1, 'paymentMethod' => 'card', 'lines' => [['productId' => $this->crepe, 'quantity' => 1]]] + ($offline ? ['offline' => true] : []);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function api(string $method, string $url, ?array $body = null): array
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token];
        null === $body ? $this->client->request($method, $url, server: $server) : $this->client->jsonRequest($method, $url, $body, $server);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function login(): void
    {
        $admin = new AdminUser('presidente');
        $admin->setPassword('empreinte-fictive');
        self::entityManager()->persist($admin);
        self::entityManager()->flush();
        $this->client->loginUser($admin);
    }
}
