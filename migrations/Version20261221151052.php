<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Donné » : heure où la caisse d'origine a remis les articles du comptoir. Vide pour les commandes existantes.
 */
final class Version20261221151052 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Commande : heure de remise des articles du comptoir (« Donné »)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD counter_given_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP counter_given_at');
    }
}
