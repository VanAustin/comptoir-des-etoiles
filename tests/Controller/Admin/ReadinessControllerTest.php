<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Product;
use App\Enum\DeviceRole;
use App\Enum\PaymentMethod;
use App\Service\Readiness;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use App\Tests\RevisionsTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Page « Prêt pour ce soir ? » : coches calculées, lecture seule. */
class ReadinessControllerTest extends WebTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;
    use RevisionsTrait;

    private KernelBrowser $client;
    private Event $event;
    private \DateTimeImmutable $now;

    /** Tout est prêt : chaque test dérègle une chose. */
    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        // Le soir de l'événement, heure de Paris
        $this->now = new \DateTimeImmutable('2027-02-27 18:00', new \DateTimeZone('Europe/Paris'));
        $this->event = self::createEvent('Carnaval', '2027-02-27');
        $this->product('Crêpe');
        $this->tablet('Caisse buvette')->setPaymentMethods(PaymentMethod::defaults());
        $this->tablet('Passe', DeviceRole::Kitchen);
        self::entityManager()->flush();
    }

    public function testEverythingIsReady(): void
    {
        self::assertSame([], $this->problems());
        self::assertSame(['Événement', 'Caisses', 'Passe'], array_keys($this->check()['sections']), 'Arrivées est facultatif');
    }

    /** Postes jumelés la veille et connectés : il ne reste qu'à activer. */
    public function testPreparedEventOnlyNeedsActivation(): void
    {
        $this->event->setActive(false);
        self::entityManager()->flush();

        self::assertSame(['Événement activé'], $this->problems());
        self::assertSame('admin_event_activate', $this->check()['sections']['Événement'][0]['route']);
    }

    public function testNoEventAtAll(): void
    {
        self::resetDatabase();

        self::assertSame(['Événement actif'], $this->problems());
    }

    /** Un autre événement est actif : on vérifie quand même celui qu'on prépare, et ses liens mènent à lui. */
    public function testChosenEventIsCheckedInsteadOfTheActiveOne(): void
    {
        $next = self::createEvent('Kermesse', '2027-06-19', active: false);
        $this->login();
        $crawler = $this->client->request('GET', '/admin/pret?evenement='.$next->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('Kermesse · 19/06/2027', trim($crawler->filterXPath('//select[@name="evenement"]/option[@selected]')->text()));
        self::assertGreaterThan(0, $crawler->filterXPath('//li//a[@href="/admin/postes/nouveau?evenement='.$next->getId().'"]')->count());
        self::assertCount(1, $crawler->filterXPath('//li//a[@href="/admin/menu?evenement='.$next->getId().'"]'));
        self::assertCount(1, $crawler->filterXPath('//li//a[@href="/admin/evenements/'.$next->getId().'/activer"]'));

        $this->client->request('GET', '/admin/pret?evenement=999999');
        self::assertResponseStatusCodeSame(404);
    }

    #[TestWith(['2027-02-27 00:30', false])]
    #[TestWith(['2027-02-27 07:00', true])]
    #[TestWith(['2027-02-28 01:30', true])]
    #[TestWith(['2027-02-28 05:59', true])]
    #[TestWith(['2027-02-28 06:00', false])]
    public function testTheEveningLastsUntilSixInTheMorning(string $now, bool $ok): void
    {
        $this->now = new \DateTimeImmutable($now, new \DateTimeZone('Europe/Paris'));

        self::assertSame($ok, !\in_array('Événement actif et daté du jour', $this->problems(), true));
    }

    public function testEmptyMenuOrOnlyComponents(): void
    {
        $this->find(Product::class, 'Crêpe')->setCategory('Composants');

        self::assertSame(['Menu'], $this->problems());
    }

    public function testDepositMustMatchTheMenu(): void
    {
        $this->event->setDepositCents(100);
        self::assertSame(['Consigne'], $this->problems(), 'montant sans article');

        $this->find(Product::class, 'Crêpe')->setHasDeposit(true);
        self::assertSame([], $this->problems());

        $this->event->setDepositCents(0);
        self::assertSame(['Consigne'], $this->problems(), 'article sans montant');
    }

    public function testParticipationMustMatchTheTills(): void
    {
        $this->event->setParticipationCents(500);
        self::assertSame(['Participation APE'], $this->problems(), 'montant sans caisse');

        $this->find(Device::class, 'Caisse buvette')->setTakesParticipations(true);
        self::assertSame([], $this->problems());

        $this->event->setParticipationCents(0);
        self::assertSame([], $this->problems(), 'participation retirée : la case de la caisse n\'est plus affichée, rien à corriger');
    }

    public function testATabletMustBePairedAndSeenRecently(): void
    {
        $kitchen = $this->find(Device::class, 'Passe');

        $kitchen->setLastSeenAt($this->now->modify('-4 minutes'));
        self::assertSame([], $this->problems());
        $kitchen->setLastSeenAt($this->now->modify('-5 minutes'));
        self::assertSame(['Passe'], $this->problems());
        $kitchen->setLastSeenAt(null);
        self::assertSame(['Passe'], $this->problems());
        $kitchen->setLastSeenAt($this->now)->setExpiresAt($this->now->modify('-1 minute'));
        self::assertSame(['Passe'], $this->problems());
        $kitchen->setExpiresAt(null)->setTokenHash(null);
        self::assertSame(['Passe'], $this->problems());
    }

    public function testPaymentMethodsNeverChosen(): void
    {
        $this->tablet('Caisse entrée');
        self::entityManager()->flush();

        self::assertSame(['Caisse entrée · moyens de paiement'], $this->problems());
    }

    public function testATillAndAPassAreNeededARevokedTabletDoesNotCount(): void
    {
        $this->find(Device::class, 'Caisse buvette')->setRevokedAt($this->now);
        $this->find(Device::class, 'Passe')->setRevokedAt($this->now);
        self::assertSame(['Au moins une caisse', 'Au moins une passe'], $this->problems());

        // Sans cuisine : pas de passe demandée
        $this->event->setWithKitchen(false);
        self::assertSame(['Au moins une caisse'], $this->problems());
    }

    public function testTabletsOfAnotherEventAreIgnored(): void
    {
        $other = self::createEvent('Kermesse', '2027-06-19', active: false);
        self::entityManager()->persist(new Device($other, 'Caisse kermesse', DeviceRole::Till));
        self::entityManager()->flush();

        self::assertSame([], $this->problems());
    }

    public function testPageSaysWhatToDoAndChangesNothing(): void
    {
        $this->client->request('GET', '/admin/pret');
        self::assertResponseRedirects('/login');

        $this->login();
        $before = self::revisionsOf();
        $crawler = $this->client->request('GET', '/admin/pret');

        self::assertResponseIsSuccessful();
        // L'événement d'essai n'est pas daté du jour où ce test est lancé
        $toFix = $crawler->filterXPath('//li[contains(@class, "to-fix")]');
        self::assertStringContainsString('À régler', $toFix->first()->text());
        self::assertStringContainsString('corrigez sa date', $toFix->first()->text());
        foreach ($toFix as $row) {
            self::assertStringContainsString('/admin/', $row->getElementsByTagName('a')->item(0)?->getAttribute('href') ?? '', 'chaque point à régler a son lien');
        }
        self::assertCount(0, $crawler->filterXPath('//main//form[not(@method="get")] | //main//form[not(@method)]'), 'lecture seule');
        self::assertSame($before, self::revisionsOf());

        $this->client->request('POST', '/admin/pret');
        self::assertResponseStatusCodeSame(405);
    }

    /** Chaque point rouge mène à la page qui le corrige, pas à une liste où chercher. */
    public function testEachProblemLeadsToTheExactPage(): void
    {
        $event = '/admin/evenements/'.$this->event->getId();
        $till = $this->find(Device::class, 'Caisse buvette');
        $pass = $this->find(Device::class, 'Passe');
        self::assertSame([], $this->links());

        $till->setTokenHash(null);
        self::assertSame(['/admin/postes/'.$till->getId().'/code'], $this->links());
        $till->setTokenHash('x')->setExpiresAt($this->now->modify('-1 minute'));
        self::assertSame([$event.'/modifier#date'], $this->links());
        $till->setExpiresAt(null)->setLastSeenAt(null);
        self::assertSame(['/admin/postes#poste-'.$till->getId()], $this->links());
        $till->setLastSeenAt($this->now);

        $this->event->setParticipationCents(500);
        self::assertSame(['/admin/postes/'.$till->getId().'/reglages'], $this->links(), 'une seule caisse : la sienne');
        $this->event->setParticipationCents(0);
        $this->find(Product::class, 'Crêpe')->setHasDeposit(true);
        self::assertSame([$event.'/modifier#deposit'], $this->links());
        $this->find(Product::class, 'Crêpe')->setHasDeposit(false);

        $pass->setRevokedAt($this->now);
        self::assertSame(['/admin/postes/nouveau?type=passe'], $this->links());
        $pass->setRevokedAt(null);

        $this->event->setDate(new \DateTimeImmutable('2027-02-26'));
        self::assertSame([$event.'/modifier#date'], $this->links());
        $tonight = self::createEvent('Le bon', '2027-02-27', active: false);
        self::assertSame(['/admin/evenements/'.$tonight->getId().'/activer'], $this->links(), 'l\'événement du jour existe : l\'activer');
    }

    /** Un seul bouton principal : préparer d'abord, activer le jour J, puis suivre. */
    public function testNextThingToDo(): void
    {
        self::assertNull($this->check()['next']);
        $this->event->setActive(false);
        $this->find(Device::class, 'Passe')->setLastSeenAt(null);
        self::assertSame('admin_event_activate', $this->check()['next']['route'] ?? null, 'le jour J, activer d\'abord');

        $this->now = $this->now->modify('-3 days');
        $this->find(Device::class, 'Caisse buvette')->setLastSeenAt($this->now);
        self::assertSame('Passe', $this->check()['next']['title'] ?? null, 'avant, préparer d\'abord');
        $this->find(Device::class, 'Passe')->setLastSeenAt($this->now);
        self::assertSame(['Événement activé'], $this->problems());
        self::assertNull($this->check()['next'], 'rien d\'autre à faire avant le jour J');
    }

    /** Avec la date réelle : activer mène ici, un seul bouton principal, aucun lien mort. */
    public function testOnTheDayActivationLeadsHere(): void
    {
        $tonight = self::createEvent('Ce soir', (new \DateTimeImmutable('-6 hours', new \DateTimeZone('Europe/Paris')))->format('Y-m-d'), active: false);
        $this->login();
        $this->client->request('GET', '/admin/evenements/'.$tonight->getId().'/activer');
        $this->client->submitForm('Activer « Ce soir »');
        self::assertResponseRedirects('/admin/pret?evenement='.$tonight->getId());

        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filterXPath('//main//a[contains(@class, "btn-primary")]'));
        $links = $crawler->filterXPath('//li[contains(@class, "to-fix")]//a')->each(static fn ($n): string => (string) $n->attr('href'));
        self::assertNotEmpty($links);
        foreach ($links as $link) {
            $this->client->request('GET', $link);
            self::assertResponseIsSuccessful($link);
        }
    }

    public function testLinkedFromTheAdministrationHome(): void
    {
        $this->login();
        $crawler = $this->client->request('GET', '/admin');

        self::assertCount(1, $crawler->filterXPath('//main//a[@href="/admin/pret?evenement='.$this->event->getId().'"]'));
    }

    /** @return array{event: Event|null, sections: array<string, list<array{ok: bool, title: string, detail: string, route: string|null, params: array<string, int|string>, action: string|null}>>, problems: int, next: array<string, mixed>|null} */
    private function check(): array
    {
        self::entityManager()->flush();

        return self::getContainer()->get(Readiness::class)->check($this->now);
    }

    /** @return list<string> adresse de chaque point à régler */
    private function links(): array
    {
        $router = self::getContainer()->get('router');
        $toFix = array_filter(array_merge(...array_values($this->check()['sections'])), static fn (array $c): bool => !$c['ok']);

        return array_values(array_map(static fn (array $c): string => $router->generate((string) $c['route'], $c['params']), $toFix));
    }

    /** @return list<string> titres des points à régler */
    private function problems(): array
    {
        $result = $this->check();
        $titles = array_column(array_filter(array_merge(...array_values($result['sections'])), static fn (array $c): bool => !$c['ok']), 'title');
        self::assertCount($result['problems'], $titles);

        return $titles;
    }

    private function product(string $name): void
    {
        self::entityManager()->persist((new Product($this->event, $name))->setPriceCents(200));
    }

    /** Tablette jumelée, vue à l'instant. */
    private function tablet(string $name, DeviceRole $role = DeviceRole::Till): Device
    {
        $device = (new Device($this->event, $name, $role))->setTokenHash(hash('sha256', $name))->setLastSeenAt($this->now);
        self::entityManager()->persist($device);

        return $device;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, string $name): object
    {
        $object = self::entityManager()->getRepository($class)->findOneBy(['name' => $name]);
        self::assertNotNull($object);

        return $object;
    }

    private function login(): void
    {
        $admin = new AdminUser('presidente');
        $admin->setPassword('x');
        self::entityManager()->persist($admin);
        self::entityManager()->flush();
        $this->client->loginUser($admin);
    }
}
