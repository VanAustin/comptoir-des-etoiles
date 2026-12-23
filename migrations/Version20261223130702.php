<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Verres rapportés : boissons avec consigne servies dans le verre du client. 0 pour les commandes existantes.
 */
final class Version20261223130702 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Commande : nombre de verres rapportés (consigne non facturée)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD glasses_brought SMALLINT UNSIGNED DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP glasses_brought');
    }
}
