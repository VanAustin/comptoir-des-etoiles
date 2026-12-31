<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Accueil de l'administration : l'événement en 5 étapes. */
class HomeControllerTest extends WebTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        $admin = (new AdminUser('camille'))->setPassword('inutile-ici');
        self::entityManager()->persist($admin);
        self::entityManager()->flush();
        $this->client->loginUser($admin);
    }

    public function testWithoutAnyEvent(): void
    {
        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSame(['/admin/evenements/nouveau'], $crawler->filterXPath('//main//a[contains(@class, "btn-primary")]')->each(static fn ($n) => $n->attr('href')));
    }

    public function testNextEventWithItsSettingsAndSteps(): void
    {
        $event = self::createEvent('Carnaval', '+30 days', active: false);
        $event->setDepositCents(100)->setParticipationCents(500);
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/admin');

        self::assertSame('Carnaval', $crawler->filterXPath('//h1')->text());
        self::assertSame(['Cuisine : oui', "Écocups : 1,00\u{00A0}€", "Participation APE : 5,00\u{00A0}€", 'Service à table : non'], $crawler->filterXPath('//ul[@aria-label="Réglages de l\'événement"]/li')->each(static fn ($n) => $n->text(normalizeWhitespace: false)));
        self::assertCount(5, $crawler->filterXPath('//ol/li'));
        self::assertCount(1, $crawler->filterXPath('//li[@aria-current="step"]'));
        // Un seul bouton principal ; chaque étape garde l'événement choisi
        self::assertSame(['/admin/menu?evenement='.$event->getId()], $crawler->filterXPath('//main//a[contains(@class, "btn-primary")]')->each(static fn ($n) => $n->attr('href')));
        self::assertCount(1, $crawler->filterXPath('//header//a[normalize-space()="Changer d\'événement"]'));
        // Le compte de la personne connectée n'a rien à voir avec l'événement : dans l'en-tête seulement
        self::assertSame(['Modifier mon profil'], $crawler->filterXPath('//header//details//a[@href="/admin/compte"]')->each(static fn ($n) => $n->text()));
        self::assertCount(0, $crawler->filterXPath('//a[normalize-space()="Réglages"]'));
        self::assertCount(1, $crawler->filterXPath('//header//details//button[normalize-space()="Se déconnecter"]'));
    }

    /** Aucun lien mort : chaque page proposée s'ouvre. */
    public function testEveryLinkOpens(): void
    {
        self::createEvent('Halloween', '-60 days', active: false);
        $event = self::createEvent('Carnaval', 'today');
        $event->setTableService(true);
        self::entityManager()->flush();

        $links = array_unique($this->client->request('GET', '/admin?evenement='.$event->getId())->filterXPath('//main//a | //header//a')->each(static fn ($n): string => (string) $n->attr('href')));
        self::assertGreaterThan(8, \count($links));
        foreach ($links as $link) {
            $this->client->request('GET', $link);
            self::assertResponseIsSuccessful($link);
        }
    }

    public function testChosenEvent(): void
    {
        self::createEvent('Carnaval', '+30 days');
        $past = self::createEvent('Halloween', '-60 days', active: false);

        $crawler = $this->client->request('GET', '/admin?evenement='.$past->getId());
        self::assertSame('Halloween', $crawler->filterXPath('//h1')->text());
        self::assertCount(0, $crawler->filterXPath('//main//a[contains(@class, "btn-primary")]'));

        $this->client->request('GET', '/admin?evenement=999999');
        self::assertResponseStatusCodeSame(404);
    }

    public function testNamesAreEscaped(): void
    {
        self::createEvent('<b>Loto</b>', '+30 days');

        self::assertSame('<b>Loto</b>', $this->client->request('GET', '/admin')->filterXPath('//h1')->text());
    }
}
