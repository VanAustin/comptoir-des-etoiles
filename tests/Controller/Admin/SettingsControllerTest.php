<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\AuditLog;
use App\Tests\FixturesTrait;
use App\Tests\ResetDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** « Changer mon mot de passe ». */
class SettingsControllerTest extends WebTestCase
{
    use FixturesTrait;
    use ResetDatabaseTrait;

    private const OLD = 'un-mot-de-passe-solide';
    private const NEW = 'un-autre-mot-de-passe';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::resetDatabase();
        self::getContainer()->get('cache.rate_limiter')->clear();
        $admin = new AdminUser('camille');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::OLD));
        self::entityManager()->persist($admin);
        self::entityManager()->flush();
    }

    public function testAnonymousVisitorIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/admin/reglages');

        self::assertResponseRedirects('/login');
    }

    public function testChangePasswordKeepsThisDeviceAndDisconnectsTheOthers(): void
    {
        // Un autre appareil, avec « Rester connectée » : sa session et son cookie
        $this->login(self::OLD, remember: true);
        $other = $this->client->getCookieJar()->all();
        $this->client->getCookieJar()->clear();
        $this->login(self::OLD);

        $this->change(self::OLD, self::NEW, self::NEW);

        self::assertResponseRedirects('/admin/reglages');
        self::assertStringContainsString('Votre mot de passe est changé.', $this->client->followRedirect()->filterXPath('//main')->text());
        self::assertTrue($this->isPassword(self::NEW));
        $log = self::entityManager()->getRepository(AuditLog::class)->findOneBy(['action' => 'admin.password']);
        self::assertSame('admin:camille', $log?->getActor());
        self::assertNull($log->getAfter(), 'jamais le mot de passe dans le journal');
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'), 'case jamais cochée ici');

        $this->client->getCookieJar()->clear();
        foreach ($other as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
    }

    public function testRememberedDeviceStaysRemembered(): void
    {
        $this->login(self::OLD, remember: true);
        $this->change(self::OLD, self::NEW, self::NEW);

        // Navigateur fermé puis rouvert : il ne reste que le cookie, signé avec le nouveau mot de passe
        $cookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
    }

    public function testRefusals(): void
    {
        $this->login(self::OLD);

        foreach ([
            ['faux-mot-de-passe', self::NEW, self::NEW, 'Ce n\'est pas votre mot de passe actuel.'],
            [self::OLD, 'trop-court', 'trop-court', 'au moins 12 caractères'],
            [self::OLD, self::NEW, self::NEW.'x', 'Les deux saisies sont différentes.'],
        ] as [$current, $new, $confirmation, $message]) {
            $this->change($current, $new, $confirmation);
            self::assertResponseStatusCodeSame(422);
            $html = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString($message, html_entity_decode($html, \ENT_QUOTES));
            self::assertStringNotContainsString($new, $html, 'aucune saisie renvoyée');
            self::assertTrue($this->isPassword(self::OLD));
        }
    }

    public function testCsrfIsRequired(): void
    {
        $this->login(self::OLD);
        $this->client->request('POST', '/admin/reglages', ['current_password' => self::OLD, 'new_password' => self::NEW, 'confirmation' => self::NEW, '_token' => 'invalide']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isPassword(self::OLD));
    }

    /** Session laissée ouverte : pas d'essais sans fin du mot de passe actuel. */
    public function testFiveAttemptsThenBlocked(): void
    {
        $this->login(self::OLD);
        for ($i = 0; $i < 5; ++$i) {
            $this->change('faux-mot-de-passe', self::NEW, self::NEW);
        }
        $this->change(self::OLD, self::NEW, self::NEW);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Patientez 15 minutes', (string) $this->client->getResponse()->getContent());
        self::assertTrue($this->isPassword(self::OLD));
    }

    private function login(string $password, bool $remember = false): void
    {
        $form = $this->client->request('GET', '/login')->selectButton('Se connecter')->form(['_username' => 'camille', '_password' => $password]);
        if ($remember) {
            $form['_remember_me']->tick();
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/admin');
    }

    private function change(string $current, string $new, string $confirmation): void
    {
        $this->client->request('GET', '/admin/reglages');
        $this->client->submitForm('Changer le mot de passe', ['current_password' => $current, 'new_password' => $new, 'confirmation' => $confirmation]);
    }

    private function isPassword(string $password): bool
    {
        self::entityManager()->clear();
        $admin = self::entityManager()->getRepository(AdminUser::class)->findOneBy(['username' => 'camille']);

        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($admin, $password);
    }
}
