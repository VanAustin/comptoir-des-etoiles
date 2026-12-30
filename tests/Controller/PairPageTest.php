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

        // Confirmation dans la page (jamais confirm()), masquée tant qu'on n'a pas touché « Annuler le jumelage »
        $confirm = $crawler->filterXPath('//div[@id="unpair-confirm"]');
        self::assertCount(1, $confirm);
        self::assertSame('', $confirm->attr('hidden'));
        self::assertCount(1, $confirm->filterXPath('.//button[@id="unpair-yes" and contains(@class, "btn-danger")]'));
        self::assertCount(1, $confirm->filterXPath('.//button[@id="unpair-cancel"]'));
    }

    public function testUnpairedTabletSeesOneScreenWithADiscreetAdministrationLink(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/appairer');

        $form = $crawler->filterXPath('//div[@id="pair-form-section"]');
        self::assertStringContainsString('QR code', $form->text());
        self::assertCount(1, $form->filterXPath('.//p[@class="pair-admin"]/a[@href="/admin"]'));
        // Raison du refus et commandes gardées : masquées tant que le script ne les remplit pas
        self::assertCount(1, $form->filterXPath('.//p[@id="pair-reason" and @hidden]'));
        self::assertCount(1, $form->filterXPath('.//p[@id="pair-kept" and @hidden]'));
        // iPhone : le code du lien n'est pas consommé sans demander
        self::assertCount(1, $crawler->filterXPath('//div[@id="ios-section" and @hidden]//button[@id="ios-here"]'));
    }
}
