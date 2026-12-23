<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Offert · membre APE (valeur offerte d'une commande) et participation APE (montant par
 * personne sur l'événement, caisses qui l'encaissent, lignes de type « participation »).
 */
final class Version20261223152557 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Commande : valeur offerte ; événement : participation APE ; caisse : encaisse les participations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD offered_cents INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE event ADD participation_cents INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE device ADD takes_participations TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // L'ancien code ne sait pas lire « offert » : on ne revient pas en arrière sur de vraies ventes
        $this->abortIf(
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM orders WHERE payment_method = 'offered'") > 0,
            'Des commandes ont été offertes à des membres : retour en arrière impossible sans les perdre. Demandez de l\'aide.',
        );
        // Lignes « participation » inconnues de l'ancien code
        $this->abortIf(
            (int) $this->connection->fetchOne("SELECT COUNT(*) FROM order_line WHERE kind = 'participation'") > 0,
            'Des participations APE ont été encaissées : retour en arrière impossible sans les perdre. Demandez de l\'aide.',
        );
        $this->addSql('ALTER TABLE orders DROP offered_cents');
        $this->addSql('ALTER TABLE event DROP participation_cents');
        $this->addSql('ALTER TABLE device DROP takes_participations');
    }
}
