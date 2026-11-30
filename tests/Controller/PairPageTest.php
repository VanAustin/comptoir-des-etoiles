<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class PairPageTest extends WebTestCase
{
    public function testPairPageIsPublicAndLoadsItsModule(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/appairer');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filterXPath('//form[@id="pair-form"]//input[@id="code"]'));
        self::assertCount(1, $crawler->filterXPath('//script[@type="module" and @src="/js/pair.js"]'));
        // « Continuer » mène chaque tablette à l'écran de son rôle
        self::assertCount(1, $crawler->filterXPath('//a[@id="continue" and @data-till-url="/caisse" and @data-kitchen-url="/cuisine" and @data-arrivals-url="/arrivees"]'));
    }

    public function testUnpairingIsConfirmedInThePage(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/appairer');

        // Confirmation dans la page (jamais confirm()), masquée tant qu'on n'a pas touché « Désappairer »
        $confirm = $crawler->filterXPath('//div[@id="unpair-confirm"]');
        self::assertCount(1, $confirm);
        self::assertSame('', $confirm->attr('hidden'));
        self::assertCount(1, $confirm->filterXPath('.//button[@id="unpair-yes" and contains(@class, "btn-danger")]'));
        self::assertCount(1, $confirm->filterXPath('.//button[@id="unpair-cancel"]'));
    }

    public function testHomeLinksToPairPage(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/');

        self::assertCount(1, $crawler->filterXPath('//a[@href="/appairer"]'));
    }
}
