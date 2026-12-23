<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Espèces + carte : part passée au terminal de carte. Commandes existantes : le total si payées par carte, 0 sinon.
 */
final class Version20261223135918 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Commande : part payée par carte (espèces + carte)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD card_cents INT DEFAULT 0 NOT NULL');
        $this->addSql("UPDATE orders SET card_cents = total_cents WHERE payment_method = 'card'");
    }

    public function down(Schema $schema): void
    {
        // L'ancien code ne sait pas lire « espèces + carte » : on ne revient pas en arrière sur de vraies ventes
        $this->abortIf(
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM orders WHERE payment_method = 'mixed'") > 0,
            'Des commandes ont été payées en espèces + carte : retour en arrière impossible sans les perdre. Demandez de l\'aide.',
        );
        $this->addSql('ALTER TABLE orders DROP card_cents');
    }
}
