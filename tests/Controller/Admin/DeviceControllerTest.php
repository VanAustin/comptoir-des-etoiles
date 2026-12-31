<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\AuditLog;
use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Product;
use App\Enum\DeviceRole;
use App\Enum\PaymentMethod;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use App\Tests\RevisionsTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class DeviceControllerTest extends WebTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;
    use RevisionsTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $admin = (new AdminUser('camille'))->setPassword('inutile-ici');
        self::entityManager()->persist($admin);
        self::entityManager()->flush();
        $this->client->loginUser($admin);
    }

    public function testWithoutAnyEventAdminIsSentToEvents(): void
    {
        $this->client->request('GET', '/admin/postes');
        self::assertStringContainsString('créez d\'abord un événement', $this->content());

        $this->client->request('GET', '/admin/postes/nouveau');
        self::assertResponseRedirects('/admin/evenements');
    }

    public function testAddDeviceShowsCodeOnlyOnce(): void
    {
        self::createEvent();

        $this->install('buvette', ['name' => 'Caisse buvette']);

        $device = $this->findDevice('Caisse buvette');
        self::assertResponseRedirects('/admin/postes/'.$device->getId().'/code');

        $this->client->followRedirect();
        self::assertMatchesRegularExpression('/\b([A-HJKMNP-Z2-9]{4})-([A-HJKMNP-Z2-9]{4})\b/', $this->content());
        preg_match('/\b([A-HJKMNP-Z2-9]{4})-([A-HJKMNP-Z2-9]{4})\b/', $this->content(), $matches);
        self::assertSame(hash('sha256', $matches[1].$matches[2]), $device->getPairingCodeHash());
        self::assertSame(1, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'device.create']));

        // Un rechargement de la page n'affiche plus le code
        $this->client->request('GET', '/admin/postes/'.$device->getId().'/code');
        self::assertStringContainsString('Créez un code, puis scannez-le', $this->content());
        self::assertDoesNotMatchRegularExpression('/\b'.$matches[1].'-'.$matches[2].'\b/', $this->content());
    }

    public function testCodePageShowsQrCodeOfThePairingLinkAndRemainingTime(): void
    {
        self::createEvent();

        $this->install('buvette', ['name' => 'Caisse buvette']);
        $crawler = $this->client->followRedirect();
        $device = $this->findDevice('Caisse buvette');

        $code = trim($crawler->filterXPath('//*[contains(@class, "pairing-code")]')->text());
        $canvas = $crawler->filterXPath('//canvas[@data-pair-url]');
        self::assertSame('http://localhost/appairer#code='.$code, $canvas->attr('data-pair-url'));
        self::assertSame('img', $canvas->attr('role'));
        self::assertSame(1, $crawler->filterXPath('//script[contains(@src, "/js/pairing-qr.js")]')->count());

        $remaining = (int) $crawler->filterXPath('//*[@data-remaining-seconds]')->attr('data-remaining-seconds');
        self::assertEqualsWithDelta(600, $remaining, 5, 'calculé par le serveur');

        // « Nouveau code » sur la page même, avec son jeton CSRF
        $form = $crawler->selectButton('Nouveau code')->form();
        $previousHash = $device->getPairingCodeHash();
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/postes/'.$device->getId().'/code');
        self::assertNotSame($previousHash, $this->findDevice('Caisse buvette')->getPairingCodeHash());
    }

    public function testCodePageWithoutCodeShowsNoQrCodeButOffersANewCode(): void
    {
        [$device] = self::createDeviceWithCode(self::createEvent());

        $crawler = $this->client->request('GET', '/admin/postes/'.$device->getId().'/code');

        self::assertSame(0, $crawler->filterXPath('//canvas')->count());
        self::assertSame(0, $crawler->filterXPath('//script[contains(@src, "/js/pairing-qr.js")]')->count());
        self::assertSame(1, $crawler->selectButton('Nouveau code')->count());
    }

    public function testPairedDeviceIsNotOfferedANewCode(): void
    {
        [$device] = self::createPairedDevice(self::createEvent());

        $crawler = $this->client->request('GET', '/admin/postes/'.$device->getId().'/code');

        self::assertSame(0, $crawler->selectButton('Nouveau code')->count());
    }

    public function testFiveCardsWithoutFormUntilOneIsChosen(): void
    {
        self::createEvent();

        $crawler = $this->client->request('GET', '/admin/postes/nouveau');

        self::assertSame('Quel poste voulez-vous installer ?', $crawler->filterXPath('//main//h1')->text());
        self::assertSame(['Buvette', 'Billetterie', 'Caisse espèces', 'Passe', 'Écran Arrivées'], $crawler->filterXPath('//nav[contains(@class, "preset-grid")]/a/strong')->each(static fn ($n) => $n->text()));
        self::assertCount(0, $crawler->filterXPath('//main//form'));

        $crawler = $this->client->request('GET', '/admin/postes/nouveau?type=passe');
        self::assertSame('Passe', $crawler->filterXPath('//a[@aria-current="true"]/strong')->text());
        self::assertCount(1, $crawler->filterXPath('//main//*[contains(@class, "btn-primary")]'), 'un seul bouton principal');
        self::assertCount(0, $crawler->filterXPath('//input[@type="checkbox"]'), 'aucun réglage de caisse');

        $this->client->request('GET', '/admin/postes/nouveau?type=inconnu');
        self::assertResponseStatusCodeSame(404);
    }

    public function testWithoutKitchenOnlyTillsAreOffered(): void
    {
        self::createEvent()->setWithKitchen(false);
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/admin/postes/nouveau');
        self::assertCount(3, $crawler->filterXPath('//nav[contains(@class, "preset-grid")]/a'));
        self::assertStringContainsString('Sans cuisine', $this->content());

        // Poste forcé dans l'adresse : refusé par le serveur
        foreach (['passe', 'arrivees'] as $type) {
            $this->client->request('POST', '/admin/postes/nouveau?type='.$type, ['name' => 'Passe']);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(0, self::entityManager()->getRepository(Device::class)->count([]));
    }

    /**
     * Ce que devient chaque carte acceptée telle quelle, pour un événement avec participation.
     *
     * @param list<string>        $categories
     * @param list<PaymentMethod> $methods
     */
    #[TestWith(['buvette', 'Buvette', DeviceRole::Till, ['Boissons', 'Sucré'], false, [PaymentMethod::Cash, PaymentMethod::Card, PaymentMethod::CashAndCard, PaymentMethod::Offered]])]
    #[TestWith(['billetterie', 'Billetterie', DeviceRole::Till, ['Cartons du loto', 'Entrées'], true, [PaymentMethod::Cash, PaymentMethod::Card, PaymentMethod::CashAndCard]])]
    #[TestWith(['caisse-especes', 'Caisse espèces', DeviceRole::Till, [], false, [PaymentMethod::Cash, PaymentMethod::Offered]])]
    #[TestWith(['passe', 'Passe', DeviceRole::Kitchen, [], false, null])]
    #[TestWith(['arrivees', 'Écran Arrivées', DeviceRole::Display, [], false, null])]
    public function testEachCard(string $type, string $name, DeviceRole $role, array $categories, bool $directSale, ?array $methods): void
    {
        $event = self::createEvent()->setParticipationCents(500);
        $this->menu($event, ['Carton' => 'Cartons du loto', 'Entrée adulte' => 'Entrées', 'Café' => 'Boissons', 'Crêpe' => 'Sucré']);

        $this->install($type);
        self::assertResponseRedirects();

        $device = $this->findDevice($name);
        self::assertSame($role, $device?->getRole());
        self::assertEqualsCanonicalizing($categories, $device->getCategories());
        self::assertSame($directSale, $device->isDirectSale());
        self::assertFalse($device->takesParticipations(), 'jamais coché d\'office');
        if (null !== $methods) {
            self::assertSame($methods, $device->getPaymentMethods());
        }
    }

    public function testNameIsPrefilledWithoutDuplicate(): void
    {
        $event = self::createEvent();
        self::createPairedDevice($event, 'Buvette');
        self::createPairedDevice($event, 'buvette 2');

        $crawler = $this->client->request('GET', '/admin/postes/nouveau?type=buvette');

        self::assertSame('Buvette 3', $crawler->filterXPath('//input[@name="name"]')->attr('value'));
    }

    public function testMembersBoxOnlyWithAParticipation(): void
    {
        $event = self::createEvent();
        $this->menu($event, ['Café' => 'Boissons']);

        foreach (['buvette', 'billetterie', 'caisse-especes'] as $type) {
            $this->client->request('GET', '/admin/postes/nouveau?type='.$type);
            self::assertStringNotContainsString('Offert', $this->content());
            self::assertStringNotContainsString('participation', $this->content());
        }
        // Forcé dans la requête : ignoré
        $crawler = $this->client->request('GET', '/admin/postes/nouveau?type=buvette');
        $this->client->request('POST', '/admin/postes/nouveau?type=buvette', ['name' => 'Buvette', 'categories' => ['Boissons'], 'payment_methods' => ['cash', 'offered'], 'participations' => '1', '_token' => $crawler->filterXPath('//input[@name="_token"]')->attr('value')]);
        self::assertResponseRedirects();
        self::assertSame([PaymentMethod::Cash], $this->findDevice('Buvette')->getPaymentMethods());
        self::assertFalse($this->findDevice('Buvette')->takesParticipations());

        self::entityManager()->find(Event::class, $event->getId())->setParticipationCents(500);
        self::entityManager()->flush();
        $crawler = $this->client->request('GET', '/admin/postes/nouveau?type=billetterie');
        self::assertStringContainsString('Encaisse aussi les participations (5 € par personne)', str_replace("\u{00A0}", ' ', $crawler->filterXPath('//main')->text()));
        self::assertStringNotContainsString('Offert', $crawler->filterXPath('//main')->text(), 'jamais à la billetterie');
        $this->install('billetterie', ['name' => 'Entrée', 'participations' => true, 'categories' => ['Boissons']]);
        self::assertTrue($this->findDevice('Entrée')->takesParticipations());
    }

    /** Aucune catégorie reconnue : rien de coché, partie repliée ouverte, choix obligatoire. */
    public function testTicketingWithoutTicketCategoryMustChoose(): void
    {
        $event = self::createEvent();
        $crawler = $this->install('billetterie');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Le menu est encore vide', $this->content());

        $this->menu(self::entityManager()->find(Event::class, $event->getId()), ['Café' => 'Boissons', 'Bracelet' => 'Manège']);
        $crawler = $this->client->request('GET', '/admin/postes/nouveau?type=billetterie');
        self::assertCount(1, $crawler->filterXPath('//details[@open]'));
        self::assertCount(0, $crawler->filterXPath('//input[@name="categories[]"][@checked]'));
        $this->install('billetterie');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Cochez au moins une catégorie', $this->content());
        self::assertSame(0, self::entityManager()->getRepository(Device::class)->count([]));

        $this->install('billetterie', ['categories' => ['Manège']]);
        self::assertSame(['Manège'], $this->findDevice('Billetterie')->getCategories());
    }

    public function testInvalidNameIsShownAgain(): void
    {
        self::createEvent();

        $this->install('buvette', ['name' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Donnez un nom au poste', $this->content());
        self::assertSame(0, self::entityManager()->getRepository(Device::class)->count());
    }

    public function testOldAddressStillWorks(): void
    {
        $this->client->request('GET', '/admin/tablettes');

        self::assertResponseRedirects('/admin/postes');
    }

    public function testAddDeviceRefusesInvalidCsrfToken(): void
    {
        self::createEvent();

        $this->client->request('POST', '/admin/postes/nouveau?type=buvette', ['name' => 'Caisse', '_token' => 'jeton-invalide']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, self::entityManager()->getRepository(Device::class)->count());
    }

    public function testNewCodeReplacesThePreviousOne(): void
    {
        [$device] = self::createDeviceWithCode(self::createEvent());
        $previousHash = $device->getPairingCodeHash();

        $this->clickInRow('Caisse buvette', 'Nouveau code');

        self::assertResponseRedirects('/admin/postes/'.$device->getId().'/code');
        self::assertNotSame($previousHash, $this->findDevice('Caisse buvette')->getPairingCodeHash());
    }

    public function testRevokeBlocksTheDevice(): void
    {
        [$device, $token] = self::createPairedDevice(self::createEvent());

        $this->clickInRow('Caisse buvette', 'Révoquer');

        self::assertResponseRedirects('/admin/postes');
        self::assertNotNull($this->findDevice('Caisse buvette')->getRevokedAt());
        self::assertSame(1, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'device.revoke']));

        $this->client->request('GET', '/api/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testRevokeAndNewCodeRefuseInvalidCsrfToken(): void
    {
        [$device] = self::createDeviceWithCode(self::createEvent());

        $this->client->request('POST', '/admin/postes/'.$device->getId().'/revoquer', ['_token' => 'jeton-invalide']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/postes/'.$device->getId().'/nouveau-code', ['_token' => 'jeton-invalide']);
        self::assertResponseStatusCodeSame(403);

        self::assertNull($this->findDevice('Caisse buvette')->getRevokedAt());
    }

    public function testListShowsStateAndLetter(): void
    {
        $event = self::createEvent();
        self::createPairedDevice($event, 'Caisse buvette');
        self::createDeviceWithCode($event, 'Écran arrivées');

        $this->client->request('GET', '/admin/postes');

        $content = $this->content();
        self::assertStringContainsString('Jumelé', $content);
        self::assertStringContainsString('En attente de jumelage', $content);
        self::assertMatchesRegularExpression('/<td class="num" data-label="Lettre">A<\/td>/', $content);
    }

    public function testTillWithoutTicketCategorySellsTheWholeMenu(): void
    {
        $event = self::createEvent();
        $this->menu($event, ['Crêpe' => 'Sucré', 'Café' => 'Boissons']);

        $this->install('buvette');

        self::assertSame([], $this->findDevice('Buvette')->getCategories(), 'y compris les catégories ajoutées plus tard');
    }

    public function testTillNeedsAtLeastOneCategoryAndOnePaymentMethod(): void
    {
        $event = self::createEvent();
        $this->menu($event, ['Café' => 'Boissons']);

        $crawler = $this->client->request('GET', '/admin/postes/nouveau?type=buvette');
        self::assertCount(0, $crawler->filterXPath('//details[@open]'), 'replié par défaut');
        $form = $crawler->selectButton('Créer et afficher le QR code')->form();
        $form['categories'][0]->untick();
        foreach ($form['payment_methods'] as $box) {
            $box->untick();
        }
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Cochez au moins une catégorie', $this->content());
        self::assertStringContainsString('Cochez au moins un moyen de paiement', $this->content());
        self::assertCount(1, $crawler->filterXPath('//details[@open]'), 'erreurs visibles');
        self::assertSame(0, self::entityManager()->getRepository(Device::class)->count([]));
    }

    public function testSettingsOfAPairedTillAreTracedAndUnsoldCategoriesReported(): void
    {
        $event = self::createEvent()->setParticipationCents(500);
        $this->menu($event, ['Carton' => 'Loto', 'Café' => 'Boissons']);
        [$till] = self::createPairedDevice($event, 'Caisse entrée');
        [$kitchen] = self::createPairedDevice($event, 'Cuisine', DeviceRole::Kitchen);

        $crawler = $this->client->request('GET', '/admin/postes');
        self::assertCount(0, $crawler->filterXPath('//*[@id="unsold-categories"]'));
        self::assertCount(1, $crawler->filterXPath('//main//a[normalize-space()="Réglages"]'), 'caisse seulement');

        $crawler = $this->client->request('GET', '/admin/postes/'.$till->getId().'/reglages');
        $form = $crawler->selectButton('Enregistrer les réglages')->form(['direct_sale' => true, 'participations' => true]);
        $form['categories'][1]->untick(); // Boissons
        $form['payment_methods'][2]->untick(); // Carte (0 : Offert)
        $form['payment_methods'][3]->untick(); // Espèces + carte
        $before = self::revisionsOf($event->getId());
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/postes');
        self::assertRevisionsMoved($before, 0, 1, $event->getId(), 'la caisse reçoit ses nouvelles catégories');

        self::assertSame(['Loto'], $this->findDevice('Caisse entrée')->getCategories());
        $log = self::entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'device.update']);
        // assertEquals : MySQL ne garde pas l'ordre des clés d'une colonne JSON
        self::assertEquals(['categories' => 'tout le menu', 'direct_sale' => false, 'payment_methods' => 'Espèces, Carte, Espèces + carte', 'participations' => false], $log?->getBefore());
        self::assertEquals(['categories' => 'Loto', 'direct_sale' => true, 'payment_methods' => 'Espèces', 'participations' => true], $log->getAfter());
        self::assertTrue($this->findDevice('Caisse entrée')->takesParticipations());
        self::assertSame([PaymentMethod::Cash], $this->findDevice('Caisse entrée')->getPaymentMethods());

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Aucune caisse ne vend la catégorie « Boissons »', $crawler->filterXPath('//*[@id="unsold-categories"]')->text());
        self::assertStringContainsString('vente directe', $this->content());
        self::assertStringContainsString('Espèces seulement', $this->content());

        $this->client->request('GET', '/admin/postes/'.$kitchen->getId().'/reglages');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/admin/postes/'.$till->getId().'/reglages', ['_token' => 'jeton-invalide']);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Choisit une carte et envoie son formulaire.
     *
     * @param array<string, mixed> $values catégories : les seules cochées
     */
    private function install(string $type, array $values = []): \Symfony\Component\DomCrawler\Crawler
    {
        $crawler = $this->client->request('GET', '/admin/postes/nouveau?type='.$type);
        $form = $crawler->selectButton('Créer et afficher le QR code')->form();
        if (isset($values['categories'])) {
            foreach ($crawler->filterXPath('//input[@name="categories[]"]')->each(static fn ($i) => $i->attr('value')) as $i => $category) {
                \in_array($category, $values['categories'], true) ? $form['categories'][$i]->tick() : $form['categories'][$i]->untick();
            }
            unset($values['categories']);
        }
        $form->setValues($values);

        return $this->client->submit($form);
    }

    /** @param array<string, string> $categories catégorie par nom d'article */
    private function menu(Event $event, array $categories): void
    {
        foreach ($categories as $name => $category) {
            self::entityManager()->persist((new Product($event, $name))->setCategory($category));
        }
        self::entityManager()->flush();
    }

    private function clickInRow(string $name, string $button): void
    {
        $crawler = $this->client->request('GET', '/admin/postes');
        $row = $crawler->filterXPath(\sprintf('//tr[td[1][normalize-space()="%s"]]', $name));
        $this->client->submit($row->selectButton($button)->form());
    }

    public function testRevokedDevicesAreHiddenUntilAsked(): void
    {
        $event = self::createEvent();
        self::createDeviceWithCode($event, 'Caisse buvette');
        [$old] = self::createDeviceWithCode($event, 'Vieux téléphone');
        $old->setRevokedAt(new \DateTimeImmutable());
        self::entityManager()->flush();

        $crawler = $this->client->request('GET', '/admin/postes');
        self::assertStringContainsString('Caisse buvette', $this->content());
        self::assertStringNotContainsString('Vieux téléphone', $this->content());
        $link = $crawler->filterXPath('//*[@class="revoked-toggle"]/a');
        self::assertSame('Afficher les postes retirés (1)', $link->text());

        $this->client->request('GET', (string) $link->attr('href'));
        self::assertStringContainsString('Vieux téléphone', $this->content());
        self::assertStringContainsString('Masquer les postes retirés (1)', $this->content());
    }

    public function testNoToggleWithoutRevokedDevices(): void
    {
        self::createDeviceWithCode(self::createEvent());

        $crawler = $this->client->request('GET', '/admin/postes');
        self::assertCount(0, $crawler->filterXPath('//*[@class="revoked-toggle"]'));
    }

    public function testDeleteNeverPairedDeviceAfterConfirmation(): void
    {
        [$device] = self::createDeviceWithCode(self::createEvent(), 'Téléphone de Paul');
        $id = $device->getId();

        $crawler = $this->client->request('GET', '/admin/postes');
        $this->client->click($crawler->filterXPath('//a[@href="/admin/postes/'.$id.'/supprimer"]')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Supprimer le poste « Téléphone de Paul » ?', $this->content());
        self::assertNotNull($this->findDevice('Téléphone de Paul'), 'rien avant la confirmation');

        $this->client->submit($this->client->getCrawler()->selectButton('Supprimer le poste')->form());
        self::assertResponseRedirects('/admin/postes');
        self::assertNull($this->findDevice('Téléphone de Paul'));
        $log = self::entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'device.delete']);
        self::assertSame('device:'.$id.' Téléphone de Paul', $log?->getSubject());
        self::assertSame(['role' => 'caisse', 'paired' => false, 'revoked' => false], $log->getBefore());
    }

    public function testPairedKitchenCanBeDeletedAndStopsWorking(): void
    {
        $event = self::createEvent();
        [$kitchen, $token] = self::createPairedDevice($event, 'Cuisine', DeviceRole::Kitchen);

        $crawler = $this->client->request('GET', '/admin/postes/'.$kitchen->getId().'/supprimer');
        self::assertStringContainsString('elle cessera aussitôt de fonctionner', $this->content());
        $this->client->submit($crawler->selectButton('Supprimer le poste')->form());
        self::assertNull($this->findDevice('Cuisine'));

        $this->client->request('GET', '/api/orders', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testPairedTillIsRevokedNeverDeleted(): void
    {
        [$till] = self::createPairedDevice(self::createEvent(), 'Caisse buvette');

        $crawler = $this->client->request('GET', '/admin/postes');
        self::assertCount(0, $crawler->filterXPath('//a[contains(@href, "/supprimer")]'), 'pas de bouton');

        // Adresse saisie à la main, avec ou sans jeton : refusé, rien n'est supprimé
        $this->client->request('POST', '/admin/postes/'.$till->getId().'/supprimer', ['_token' => 'x']);
        self::assertResponseRedirects('/admin/postes');
        $this->client->followRedirect();
        self::assertStringContainsString('une caisse jumelée se révoque', $this->content());
        self::assertNotNull($this->findDevice('Caisse buvette'));
    }

    public function testDeleteRefusesInvalidCsrfToken(): void
    {
        [$device] = self::createDeviceWithCode(self::createEvent(), 'Téléphone de Paul');

        $this->client->request('POST', '/admin/postes/'.$device->getId().'/supprimer', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->findDevice('Téléphone de Paul'));
    }

    private function findDevice(string $name): ?Device
    {
        self::entityManager()->clear();

        return self::entityManager()->getRepository(Device::class)->findOneBy(['name' => $name]);
    }

    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
