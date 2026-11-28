<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128122208 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'User UI locale preference (uk/en, null = not chosen)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD locale VARCHAR(8) DEFAULT NULL');
        $this->addSql("ALTER TABLE app_user ADD CONSTRAINT chk_app_user__locale CHECK (locale IS NULL OR locale IN ('uk', 'en'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP CONSTRAINT chk_app_user__locale');
        $this->addSql('ALTER TABLE app_user DROP locale');
    }
}
