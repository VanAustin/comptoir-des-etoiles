<?php

namespace App\Tests\Controller\Api;

use App\Entity\AuditLog;
use App\Entity\Device;
use App\Entity\Event;
use App\Entity\Order;
use App\Entity\Product;
use App\Enum\DeviceRole;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use App\Tests\RevisionsTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Bouton « Épuisé » de la passe et des caisses. */
class SoldOutTest extends WebTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;
    use RevisionsTrait;

    private KernelBrowser $client;
    private Event $event;
    private string $till;
    private string $kitchen;
    /** @var array<string, int> identifiant d'article par nom */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        self::getContainer()->get('cache.rate_limiter')->clear();

        $this->event = self::createEvent();
        $sausage = $this->product($this->event, 'Saucisse', 'Composants')->setInitialStock(50);
        $this->product($this->event, 'Crêpe', 'Sucré')->setGoesToKitchen(true);
        $soda = $this->product($this->event, 'Soda', 'Boissons');
        $this->product($this->event, 'Menu Saucisse', 'Salé')->addComponent($sausage, 2)->addComponent($soda);
        self::entityManager()->flush();
        foreach (self::entityManager()->getRepository(Product::class)->findAll() as $p) {
            $this->ids[$p->getName()] = (int) $p->getId();
        }
        [, $this->till] = self::createPairedDevice($this->event);
        [, $this->kitchen] = self::createPairedDevice($this->event, 'Cuisine', DeviceRole::Kitchen);
    }

    #[TestWith(['till'])]
    #[TestWith(['kitchen'])]
    public function testTillAndKitchenMarkAProductAndPutItBackOnSale(string $who): void
    {
        $before = self::revisionsOf();

        self::assertSame(['soldOutIds' => [$this->ids['Crêpe']]], $this->mark('Crêpe', true, $this->$who));
        self::assertResponseIsSuccessful();
        self::assertRevisionsMoved($before, orders: 0, menu: 1);
        self::assertTrue($this->menu()['Crêpe']['soldOut']);
        self::assertFalse($this->menu()['Soda']['soldOut']);

        self::assertSame(['soldOutIds' => []], $this->mark('Crêpe', false, $this->$who));
        self::assertRevisionsMoved($before, orders: 0, menu: 2);
        self::assertFalse($this->menu()['Crêpe']['soldOut']);

        $logs = self::entityManager()->getRepository(AuditLog::class)->findBy(['action' => ['product.sold_out', 'product.back_on_sale']], ['id' => 'ASC']);
        self::assertSame(['product.sold_out', 'product.back_on_sale'], array_map(static fn (AuditLog $l): string => $l->getAction(), $logs));
        self::assertStringContainsString('till' === $who ? 'Caisse buvette' : 'Cuisine', $logs[0]->getActor());
        self::assertStringContainsString('Crêpe', (string) $logs[0]->getSubject());
    }

    public function testAskingTwiceChangesNothingMore(): void
    {
        $this->mark('Crêpe', true, $this->till);
        $before = self::revisionsOf();

        self::assertSame([$this->ids['Crêpe']], $this->mark('Crêpe', true, $this->kitchen)['soldOutIds']);

        self::assertRevisionsMoved($before, orders: 0, menu: 0);
        self::assertSame(1, self::entityManager()->getRepository(AuditLog::class)->count(['action' => 'product.sold_out']));
    }

    public function testAFormulaIsSoldOutWhenOneOfItsProductsIs(): void
    {
        // Composant jamais montré en caisse : marqué quand même, il est dans une formule qu'elle vend
        $ids = $this->mark('Saucisse', true, $this->till)['soldOutIds'];

        self::assertEqualsCanonicalizing([$this->ids['Saucisse'], $this->ids['Menu Saucisse']], $ids);
        self::assertTrue($this->menu()['Menu Saucisse']['soldOut']);
        self::assertSame(50, $this->menu()['Saucisse']['remainingStock'], 'le stock calculé ne change pas');

        self::assertSame([], $this->mark('Saucisse', false, $this->till)['soldOutIds']);

        $this->mark('Menu Saucisse', true, $this->till);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnOrderWithASoldOutProductIsNeverLost(bool $offline): void
    {
        $this->mark('Saucisse', true, $this->kitchen);

        $this->client->jsonRequest('POST', '/api/orders', [
            'uuid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'number' => 1, 'paymentMethod' => 'card', 'offline' => $offline,
            'lines' => [['productId' => $this->ids['Menu Saucisse'], 'quantity' => 1], ['productId' => $this->ids['Crêpe'], 'quantity' => 1]],
        ], self::auth($this->till));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, self::entityManager()->getRepository(Order::class)->count([]));
        $log = self::entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'order.sold_out']);
        self::assertNotNull($log);
        self::assertStringContainsString('A1', (string) $log->getSubject());
        self::assertEquals(['articles' => ['Menu Saucisse'], 'offline' => $offline], $log->getAfter());
    }

    public function testKitchenListsProductsWithoutFormulasNorPrices(): void
    {
        $this->mark('Crêpe', true, $this->till);

        $this->client->request('GET', '/api/products', server: self::auth($this->kitchen));
        self::assertResponseIsSuccessful();
        $products = array_column($this->json()['products'], null, 'name');
        self::assertEqualsCanonicalizing(['Saucisse', 'Crêpe', 'Soda'], array_keys($products));
        self::assertTrue($products['Crêpe']['soldOut']);
        self::assertSame(['id', 'name', 'category', 'soldOut'], array_keys($products['Soda']));

        $this->client->request('GET', '/api/orders', server: self::auth($this->kitchen));
        self::assertSame(1, $this->json()['soldOutCount']);

        $this->client->request('GET', '/api/products', server: self::auth($this->till));
        self::assertResponseStatusCodeSame(403);
    }

    public function testProductOfAnotherEventOrArchivedIsNotFound(): void
    {
        $other = self::createEvent('Kermesse', active: false);
        $foreign = $this->product($other, 'Barbe à papa', 'Sucré');
        self::entityManager()->flush();
        $this->ids['Barbe à papa'] = (int) $foreign->getId();

        $this->mark('Barbe à papa', true, $this->kitchen);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse(self::entityManager()->getRepository(Product::class)->findOneBy(['name' => 'Barbe à papa'])->isSoldOut());

        self::entityManager()->getRepository(Product::class)->findOneBy(['name' => 'Crêpe'])->archive();
        self::entityManager()->flush();
        $this->mark('Crêpe', true, $this->kitchen);
        self::assertResponseStatusCodeSame(404);
    }

    public function testATillOnlyMarksWhatItSells(): void
    {
        [, $drinks] = self::createPairedDevice($this->event, 'Caisse boissons');
        self::entityManager()->getRepository(Device::class)->findOneBy(['name' => 'Caisse boissons'])->setCategories(['Boissons']);
        self::entityManager()->flush();

        $this->mark('Soda', true, $drinks);
        self::assertResponseIsSuccessful();
        foreach (['Crêpe', 'Saucisse'] as $name) {
            $this->mark($name, true, $drinks);
            self::assertResponseStatusCodeSame(404, $name);
        }
    }

    public function testRefusals(): void
    {
        [, $display] = self::createPairedDevice($this->event, 'Arrivées', DeviceRole::Display);
        $this->mark('Crêpe', true, $display);
        self::assertResponseStatusCodeSame(403);

        $this->client->jsonRequest('POST', '/api/products/'.$this->ids['Crêpe'].'/sold-out', ['soldOut' => true]);
        self::assertResponseStatusCodeSame(401);

        $this->client->jsonRequest('POST', '/api/products/'.$this->ids['Crêpe'].'/sold-out', ['soldOut' => 'oui'], self::auth($this->till));
        self::assertResponseStatusCodeSame(400);
    }

    private function product(Event $event, string $name, string $category): Product
    {
        $product = (new Product($event, $name))->setPriceCents(200)->setCategory($category);
        self::entityManager()->persist($product);

        return $product;
    }

    /** @return array<string, mixed> */
    private function mark(string $name, bool $soldOut, string $token): array
    {
        $this->client->jsonRequest('POST', '/api/products/'.$this->ids[$name].'/sold-out', ['soldOut' => $soldOut], self::auth($token));

        return $this->json();
    }

    /** @return array<string, array<string, mixed>> articles du menu de la caisse, par nom */
    private function menu(): array
    {
        $this->client->request('GET', '/api/menu', server: self::auth($this->till));

        return array_column($this->json()['products'], null, 'name');
    }

    /** @return array<string, string> */
    private static function auth(string $token): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
