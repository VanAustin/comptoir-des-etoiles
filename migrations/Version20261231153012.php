<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Service à table : plus de zones de livreur, le numéro de table suffit. Le retour en arrière
 * remet la colonne avec sa valeur par défaut (3) ; seul un réglage différent serait à ressaisir.
 */
final class Version20261231153012 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Service à table : zones de livreur retirées';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event DROP rows_per_zone');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD rows_per_zone SMALLINT UNSIGNED DEFAULT 3 NOT NULL');
    }
}
