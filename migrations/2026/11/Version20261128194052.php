<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128194052 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Output cable load (socket/lighting) and panel layout_version (1 for existing panels); bumps panel versions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cable ADD load VARCHAR(8) DEFAULT NULL');
        $this->addSql("UPDATE cable SET load = 'socket' WHERE kind = 'output'");
        $this->addSql("ALTER TABLE cable ADD CONSTRAINT chk_cable__load CHECK ((kind = 'output') = (load IS NOT NULL) AND (load IS NULL OR load IN ('socket', 'lighting')))");

        // existing panels use the previous layout (1); new panels are created with 2 by the application
        $this->addSql('ALTER TABLE panel ADD layout_version SMALLINT NOT NULL DEFAULT 1');
        $this->addSql('ALTER TABLE panel ALTER layout_version DROP DEFAULT');
        $this->addSql('ALTER TABLE panel ADD CONSTRAINT chk_panel__layout_version CHECK (layout_version IN (1, 2))');

        // stale open editors get 409
        $this->addSql('UPDATE panel SET version = version + 1');
    }

    public function down(Schema $schema): void
    {
        // Rolling back loses lighting loads and the layout v2 conversion state; the version bump is not undone.
        $this->addSql('ALTER TABLE panel DROP CONSTRAINT chk_panel__layout_version');
        $this->addSql('ALTER TABLE cable DROP CONSTRAINT chk_cable__load');
        $this->addSql('ALTER TABLE panel DROP layout_version');
        $this->addSql('ALTER TABLE cable DROP load');
    }
}
