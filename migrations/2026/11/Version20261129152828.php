<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129152828 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Elements: accessory kind (accessory_type, phases), 4 new device styles, coil terminal side on panel wires.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__kind_fields');
        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__kind');
        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__style');

        $this->addSql('ALTER TABLE element ALTER kind TYPE VARCHAR(10)');
        $this->addSql('ALTER TABLE element ADD accessory_type VARCHAR(6) DEFAULT NULL');
        $this->addSql('ALTER TABLE element ADD phases SMALLINT DEFAULT NULL');

        $this->addSql("ALTER TABLE element ADD CONSTRAINT chk_element__kind CHECK (kind IN ('device', 'ats', 'accessory'))");
        $this->addSql("ALTER TABLE element ADD CONSTRAINT chk_element__kind_fields CHECK ((kind = 'device' AND is_on IS NOT NULL AND ats_state IS NULL AND accessory_type IS NULL AND phases IS NULL) OR (kind = 'ats' AND is_on IS NULL AND ats_state IS NOT NULL AND ats_state IN ('A', 'B', 'off') AND width_modules >= 2 AND accessory_type IS NULL AND phases IS NULL) OR (kind = 'accessory' AND is_on IS NULL AND ats_state IS NULL AND accessory_type IS NOT NULL AND ((accessory_type = 'socket' AND phases IS NULL) OR (accessory_type IN ('spd', 'lamp') AND phases IS NOT NULL AND phases IN (1, 3)))))");
        $this->addSql("ALTER TABLE element ADD CONSTRAINT chk_element__style CHECK ((kind = 'device' AND style IS NOT NULL AND style IN ('breaker', 'rcd', 'voltageRelay', 'rcbo', 'switch', 'contactor', 'impulseRelay')) OR (kind IN ('ats', 'accessory') AND style IS NULL))");

        foreach (['start', 'end'] as $end) {
            $this->addSql("ALTER TABLE panel_wire DROP CONSTRAINT chk_panel_wire__{$end}_pole");
            $this->addSql("ALTER TABLE panel_wire ADD CONSTRAINT chk_panel_wire__{$end}_pole CHECK ((({$end}_element_id IS NOT NULL) = ({$end}_pole_index IS NOT NULL)) AND (({$end}_element_id IS NOT NULL) = ({$end}_pole_side IS NOT NULL)) AND ({$end}_pole_index IS NULL OR {$end}_pole_index BETWEEN 0 AND 239) AND ({$end}_pole_side IS NULL OR {$end}_pole_side IN ('input', 'output', 'coil')))");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DO \$\$ BEGIN IF EXISTS (SELECT 1 FROM element WHERE kind = 'accessory' OR style IN ('rcbo', 'switch', 'contactor', 'impulseRelay')) OR EXISTS (SELECT 1 FROM panel_wire WHERE start_pole_side = 'coil' OR end_pole_side = 'coil') THEN RAISE EXCEPTION 'Cannot roll back: accessories, new device styles or coil wire endpoints exist.'; END IF; END \$\$");

        foreach (['start', 'end'] as $end) {
            $this->addSql("ALTER TABLE panel_wire DROP CONSTRAINT chk_panel_wire__{$end}_pole");
            $this->addSql("ALTER TABLE panel_wire ADD CONSTRAINT chk_panel_wire__{$end}_pole CHECK ((({$end}_element_id IS NOT NULL) = ({$end}_pole_index IS NOT NULL)) AND (({$end}_element_id IS NOT NULL) = ({$end}_pole_side IS NOT NULL)) AND ({$end}_pole_index IS NULL OR {$end}_pole_index BETWEEN 0 AND 239) AND ({$end}_pole_side IS NULL OR {$end}_pole_side IN ('input', 'output')))");
        }

        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__style');
        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__kind_fields');
        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__kind');

        $this->addSql('ALTER TABLE element DROP accessory_type');
        $this->addSql('ALTER TABLE element DROP phases');
        $this->addSql('ALTER TABLE element ALTER kind TYPE VARCHAR(6)');

        $this->addSql("ALTER TABLE element ADD CONSTRAINT chk_element__kind CHECK (kind IN ('device', 'ats'))");
        $this->addSql("ALTER TABLE element ADD CONSTRAINT chk_element__kind_fields CHECK ((kind = 'device' AND is_on IS NOT NULL AND ats_state IS NULL) OR (kind = 'ats' AND is_on IS NULL AND ats_state IN ('A', 'B', 'off') AND width_modules >= 2))");
        $this->addSql("ALTER TABLE element ADD CONSTRAINT chk_element__style CHECK ((kind = 'device' AND style IN ('breaker', 'rcd', 'voltageRelay')) OR (kind = 'ats' AND style IS NULL))");
    }
}
