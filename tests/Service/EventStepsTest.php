<?php

namespace App\Tests\Service;

use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\Product;
use App\Enum\DeviceRole;
use App\Enum\PaymentMethod;
use App\Service\EventSteps;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Accueil : état de chaque étape, et une seule action principale au plus. */
class EventStepsTest extends KernelTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;

    private Event $event;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        self::resetDatabase();
        $this->now = self::paris('2027-01-10 12:00');
        $this->event = self::createEvent('Carnaval', '2027-02-27', active: false);
    }

    public function testNewEventStartsWithTheMenu(): void
    {
        self::assertSame(['Fait', 'À faire maintenant', 'Ensuite', '27 février', 'Après l\'événement'], $this->states());
        self::assertSame(['Ouvrir le menu'], $this->primary());
        self::assertSame(['Ouvrir le menu', 'Reprendre un ancien menu'], $this->labels(2));
        self::assertSame('Événement en préparation · dans 48 jours', $this->steps()->status($this->event, $this->now));
    }

    public function testMenuThenDevicesThenNothingLeftBeforeTheDay(): void
    {
        $this->product('Crêpe', 'Sucré');
        $this->product('Café', 'Boissons');
        $this->product('Pâte', 'Composants');
        self::assertSame('2 articles en 2 catégories.', $this->step(2)['summary']);
        self::assertSame(['Installer un poste'], $this->primary());

        $till = $this->device('Buvette');
        self::assertSame('Le poste n\'est pas encore jumelé. Il manque la passe.', $this->step(3)['summary']);
        self::assertSame(['Installer un poste'], $this->primary());

        $pass = $this->device('Passe', DeviceRole::Kitchen);
        self::assertSame('Aucun des 2 postes n\'est encore jumelé.', $this->step(3)['summary']);
        self::pair($till);
        self::assertSame('1 poste sur 2 prêt : Buvette.', $this->step(3)['summary']);
        self::assertSame(['Ouvrir les postes'], $this->primary());

        self::pair($pass);
        self::assertSame('2 postes sur 2 prêts : Buvette, Passe.', $this->step(3)['summary']);
        self::assertSame(['Fait', 'Fait', 'Fait', '27 février', 'Après l\'événement'], $this->states());
        self::assertSame([], $this->primary(), 'rien à faire avant le jour J');

        // Un poste retiré ne compte plus
        $pass->setRevokedAt($this->now);
        self::assertSame('1 poste prêt : Buvette. Il manque la passe.', $this->step(3)['summary']);
        $this->event->setWithKitchen(false);
        self::assertSame('1 poste prêt : Buvette.', $this->step(3)['summary']);
        self::assertSame('Fait', $this->step(3)['state']);
    }

    /** Sans cuisine, une passe installée avant le changement ne bloque pas l'étape. */
    public function testPassIsIgnoredWithoutKitchen(): void
    {
        $this->product('Crêpe');
        self::pair($this->device('Buvette'));
        $this->device('Passe', DeviceRole::Kitchen);
        $this->event->setWithKitchen(false);

        self::assertSame('Fait', $this->step(3)['state']);
    }

    public function testDepositMustMatchTheMenu(): void
    {
        $product = $this->product('Bière');
        $this->event->setDepositCents(100);
        self::assertSame(['Ouvrir le menu'], $this->primary());
        self::assertStringContainsString('avec consigne', $this->step(2)['summary']);

        $product->setHasDeposit(true);
        self::assertSame('Fait', $this->step(2)['state']);

        $this->event->setDepositCents(0);
        self::assertSame(['Indiquer le montant'], $this->primary());
    }

    /** Le jour même, le jour J passe devant, quoi qu'il manque ; la soirée finit à 6 h. */
    #[TestWith(['2027-02-27 05:59', 'À faire maintenant', '27 février'])]
    #[TestWith(['2027-02-27 06:00', 'À compléter', 'À faire maintenant'])]
    #[TestWith(['2027-02-28 01:30', 'À compléter', 'À faire maintenant'])]
    #[TestWith(['2027-02-28 06:00', 'Fait', 'Fait'])]
    public function testTheDayChangesAtSix(string $now, string $menu, string $day): void
    {
        $this->now = self::paris($now);

        self::assertSame($menu, $this->step(2)['state']);
        self::assertSame($day, $this->step(4)['state']);
        self::assertCount(1, $this->primary());
    }

    public function testTheDayActivateThenCheckThenFollow(): void
    {
        $this->now = self::paris('2027-02-27 15:00');
        self::assertSame(['Activer l\'événement', 'Prêt pour ce soir ?'], $this->labels(4));
        self::assertSame('Aujourd\'hui · pas encore activé', $this->steps()->status($this->event, $this->now));

        $this->event->setActive(true);
        self::assertSame(['Prêt pour ce soir ?', 'En direct'], $this->labels(4));
        self::assertSame(['Prêt pour ce soir ?'], $this->primary());
        self::assertSame('Actif aujourd\'hui', $this->steps()->status($this->event, $this->now));

        self::entityManager()->persist(new Order('4d8c3b2a-5e6f-4a7b-8c9d-0e1f2a3b4c5d', $this->event, 'A', 1, PaymentMethod::Cash));
        self::assertSame(['En direct'], $this->primary());
    }

    public function testAfterwardsTheReportUntilAnotherEventIsPrepared(): void
    {
        $this->now = self::paris('2027-03-02 10:00');
        self::assertSame(['Fait', 'Fait', 'Fait', 'Fait', 'À faire maintenant'], $this->states());
        self::assertSame(['Ouvrir le Carnet de bord'], $this->primary());
        self::assertSame('Événement terminé', $this->steps()->status($this->event, $this->now));

        self::createEvent('Kermesse', '2027-06-19', active: false);
        self::assertSame('À consulter', $this->step(5)['state']);
        self::assertSame([], $this->primary());
    }

    public function testCurrentEvent(): void
    {
        $spring = self::createEvent('Vide-grenier', '2027-04-10', active: false);
        $current = fn (string $now): ?string => $this->steps()->currentEvent(self::paris($now))?->getName();

        self::assertSame('Carnaval', $current('2027-01-10'), 'le prochain');
        $spring->setActive(true);
        self::entityManager()->flush();
        self::assertSame('Vide-grenier', $current('2027-01-10'), 'l\'actif, même plus lointain');
        $spring->setActive(false);
        $this->event->setActive(true);
        self::entityManager()->flush();
        self::assertSame('Vide-grenier', $current('2027-03-02'), 'l\'actif terminé laisse la place au prochain');
        self::assertSame('Vide-grenier', $current('2027-05-01'), 'aucun à venir : le dernier');
        self::resetDatabase();
        self::assertNull($current('2027-01-10'));
    }

    private static function paris(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Paris'));
    }

    private function steps(): EventSteps
    {
        return self::getContainer()->get(EventSteps::class);
    }

    /** @return array{title: string, state: string, summary: string, actions: list<array{label: string, route: string, params: array<string, int>, primary: bool}>} */
    private function step(int $number): array
    {
        self::entityManager()->flush();

        return $this->steps()->steps($this->event, $this->now)[$number - 1];
    }

    /** @return list<string> */
    private function states(): array
    {
        return array_map(fn (int $n): string => $this->step($n)['state'], range(1, 5));
    }

    /** @return list<string> */
    private function labels(int $number): array
    {
        return array_column($this->step($number)['actions'], 'label');
    }

    /** @return list<string> boutons principaux de toute la page */
    private function primary(): array
    {
        $actions = array_merge(...array_map(fn (int $n): array => $this->step($n)['actions'], range(1, 5)));

        return array_column(array_filter($actions, static fn (array $a): bool => $a['primary']), 'label');
    }

    private function product(string $name, string $category = 'Sucré'): Product
    {
        $product = (new Product($this->event, $name))->setCategory($category);
        self::entityManager()->persist($product);

        return $product;
    }

    private function device(string $name, DeviceRole $role = DeviceRole::Till): Device
    {
        $device = new Device($this->event, $name, $role);
        self::entityManager()->persist($device);

        return $device;
    }

    private static function pair(Device $device): void
    {
        $device->setTokenHash(hash('sha256', $device->getName()))->setExpiresAt(self::paris('2027-02-28 06:00'));
    }
}
