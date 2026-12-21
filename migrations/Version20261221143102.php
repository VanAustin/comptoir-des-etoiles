<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ordre et couleurs des catégories du menu, par événement. Liste vide : ordre du menu, couleurs d'office.
 * En trois temps : MySQL n'accepte pas de valeur par défaut simple pour une colonne JSON.
 */
final class Version20261221143102 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Événement : ordre et couleurs des catégories du menu';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD menu_categories JSON DEFAULT NULL');
        $this->addSql('UPDATE event SET menu_categories = JSON_ARRAY()');
        $this->addSql('ALTER TABLE event MODIFY menu_categories JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event DROP menu_categories');
    }
}
