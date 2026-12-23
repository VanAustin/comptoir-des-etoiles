<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Moyens de paiement acceptés par une caisse. Vide : ceux par défaut (espèces, carte, espèces + carte).
 */
final class Version20261223144059 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tablette : moyens de paiement acceptés';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE device ADD payment_methods JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE device DROP payment_methods');
    }
}
