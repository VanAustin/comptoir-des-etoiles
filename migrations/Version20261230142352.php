<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bouton « Épuisé » : heure à laquelle un article a été marqué épuisé (null : en vente).
 */
final class Version20261230142352 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Article : marqué épuisé le';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD sold_out_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP sold_out_at');
    }
}
