<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Étapes de la passe : « À annoncer » (new), « Annoncée » (announced), « Partie » ou « Remise » (served).
 * Le nouvel état tient dans la colonne existante. Les commandes d'avant gardent leur état (prep, ready).
 */
final class Version20261221130609 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Heures de réception, d\'annonce et de départ des commandes, et envoi hors ligne';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD received_at DATETIME DEFAULT NULL, ADD announced_at DATETIME DEFAULT NULL, ADD served_at DATETIME DEFAULT NULL, ADD sent_offline TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // L'ancien code ne connaît pas « announced » : ces commandes redeviennent « Prête »
        $this->addSql("UPDATE orders SET status = 'ready' WHERE status = 'announced'");
        $this->addSql('ALTER TABLE orders DROP received_at, DROP announced_at, DROP served_at, DROP sent_offline');
    }
}
