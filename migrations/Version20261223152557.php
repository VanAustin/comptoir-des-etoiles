<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Offert · membre APE (valeur offerte d'une commande) et article « Participation APE ».
 */
final class Version20261223152557 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Commande : valeur offerte ; article : participation APE';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD offered_cents INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE product ADD participation TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // L'ancien code ne sait pas lire « offert » : on ne revient pas en arrière sur de vraies ventes
        $this->abortIf(
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM orders WHERE payment_method = 'offered'") > 0,
            'Des commandes ont été offertes à des membres : retour en arrière impossible sans les perdre. Demandez de l\'aide.',
        );
        $this->addSql('ALTER TABLE orders DROP offered_cents');
        $this->addSql('ALTER TABLE product DROP participation');
    }
}
