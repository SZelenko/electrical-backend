<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128163137 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'User UI theme preference (mode light/dark/system, palette blue/green/orange/violet; both null = not chosen)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD theme_mode VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE app_user ADD theme_palette VARCHAR(16) DEFAULT NULL');
        $this->addSql("ALTER TABLE app_user ADD CONSTRAINT chk_app_user__theme_mode CHECK (theme_mode IS NULL OR theme_mode IN ('light', 'dark', 'system'))");
        $this->addSql("ALTER TABLE app_user ADD CONSTRAINT chk_app_user__theme_palette CHECK (theme_palette IS NULL OR theme_palette IN ('blue', 'green', 'orange', 'violet'))");
        $this->addSql('ALTER TABLE app_user ADD CONSTRAINT chk_app_user__theme_pair CHECK ((theme_mode IS NULL) = (theme_palette IS NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP CONSTRAINT chk_app_user__theme_pair');
        $this->addSql('ALTER TABLE app_user DROP CONSTRAINT chk_app_user__theme_palette');
        $this->addSql('ALTER TABLE app_user DROP CONSTRAINT chk_app_user__theme_mode');
        $this->addSql('ALTER TABLE app_user DROP theme_palette');
        $this->addSql('ALTER TABLE app_user DROP theme_mode');
    }
}
