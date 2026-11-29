<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129190000 extends AbstractMigration
{
    private const OLD_COLOURS = "'black', 'brown', 'red', 'blue', 'green-yellow'";
    private const NEW_COLOURS = "'black', 'brown', 'red', 'blue', 'grey', 'green-yellow'";

    /** @var array<string, array{string, string}> table => [constraint, column] */
    private const COLOUR_CHECKS = [
        'panel_wire' => ['chk_panel_wire__colour', 'colour'],
        'cable_wire' => ['chk_cable_wire__colour', 'colour'],
        'terminal_block' => ['chk_terminal_block__colour', 'colour'],
        'busbar' => ['chk_busbar__colour', 'colour'],
    ];

    public function getDescription(): string
    {
        return 'Three-phase modules: grey wire colour, busbar types L3/L3N, busbar feed index 0..3, ATS phases (1|3).';
    }

    public function up(Schema $schema): void
    {
        // 1. ATS phases
        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__kind_fields');
        $this->addSql("UPDATE element SET phases = 1 WHERE kind = 'ats'");
        $this->addSql($this->kindFields(true));

        // 2. busbar type
        $this->addSql('ALTER TABLE busbar DROP CONSTRAINT chk_busbar__type');
        $this->addSql('ALTER TABLE busbar ALTER type TYPE VARCHAR(3)');
        $this->addSql("ALTER TABLE busbar ADD CONSTRAINT chk_busbar__type CHECK (type IN ('L', 'LN', 'L3', 'L3N'))");

        // 3. feed index
        foreach (['start', 'end'] as $end) {
            $this->addSql("ALTER TABLE panel_wire DROP CONSTRAINT chk_panel_wire__{$end}_busbar");
            $this->addSql($this->feedCheck($end, 3));
        }

        // 4. grey colour
        foreach (self::COLOUR_CHECKS as $table => [$name, $col]) {
            $this->addSql("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
            $this->addSql($this->colourCheck($table, $name, self::NEW_COLOURS, 'terminal_block' === $table || 'busbar' === $table));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "DO \$\$ BEGIN IF EXISTS (SELECT 1 FROM busbar WHERE type IN ('L3', 'L3N') OR colour = 'grey')"
            . " OR EXISTS (SELECT 1 FROM panel_wire WHERE colour = 'grey' OR start_busbar_feed_index > 1 OR end_busbar_feed_index > 1)"
            . " OR EXISTS (SELECT 1 FROM cable_wire WHERE colour = 'grey')"
            . " OR EXISTS (SELECT 1 FROM terminal_block WHERE colour = 'grey')"
            . " OR EXISTS (SELECT 1 FROM element WHERE kind = 'ats' AND phases <> 1)"
            . " THEN RAISE EXCEPTION 'Cannot roll back: three-phase data (L3/L3N busbars, feeds above 1, 3-phase ATS or grey colour) exists.'; END IF; END \$\$",
        );

        foreach (self::COLOUR_CHECKS as $table => [$name, $col]) {
            $this->addSql("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
            $this->addSql($this->colourCheck($table, $name, self::OLD_COLOURS, 'terminal_block' === $table || 'busbar' === $table));
        }

        foreach (['start', 'end'] as $end) {
            $this->addSql("ALTER TABLE panel_wire DROP CONSTRAINT chk_panel_wire__{$end}_busbar");
            $this->addSql($this->feedCheck($end, 1));
        }

        $this->addSql('ALTER TABLE busbar DROP CONSTRAINT chk_busbar__type');
        $this->addSql('ALTER TABLE busbar ALTER type TYPE VARCHAR(2)');
        $this->addSql("ALTER TABLE busbar ADD CONSTRAINT chk_busbar__type CHECK (type IN ('L', 'LN'))");

        $this->addSql('ALTER TABLE element DROP CONSTRAINT chk_element__kind_fields');
        $this->addSql("UPDATE element SET phases = NULL WHERE kind = 'ats'");
        $this->addSql($this->kindFields(false));
    }

    private function colourCheck(string $table, string $name, string $list, bool $nullable): string
    {
        $in = "colour IN ({$list})";

        return "ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK (" . ($nullable ? "colour IS NULL OR {$in}" : $in) . ')';
    }

    private function feedCheck(string $end, int $max): string
    {
        return "ALTER TABLE panel_wire ADD CONSTRAINT chk_panel_wire__{$end}_busbar CHECK (({$end}_busbar_id IS NOT NULL) = ({$end}_busbar_feed_index IS NOT NULL) AND ({$end}_busbar_feed_index IS NULL OR {$end}_busbar_feed_index BETWEEN 0 AND {$max}))";
    }

    private function kindFields(bool $atsPhases): string
    {
        $ats = $atsPhases ? 'phases IS NOT NULL AND phases IN (1, 3)' : 'phases IS NULL';

        return "ALTER TABLE element ADD CONSTRAINT chk_element__kind_fields CHECK ((kind = 'device' AND is_on IS NOT NULL AND ats_state IS NULL AND accessory_type IS NULL AND phases IS NULL) OR (kind = 'ats' AND is_on IS NULL AND ats_state IS NOT NULL AND ats_state IN ('A', 'B', 'off') AND width_modules >= 2 AND accessory_type IS NULL AND {$ats}) OR (kind = 'accessory' AND is_on IS NULL AND ats_state IS NULL AND accessory_type IS NOT NULL AND ((accessory_type = 'socket' AND phases IS NULL) OR (accessory_type IN ('spd', 'lamp') AND phases IS NOT NULL AND phases IN (1, 3)))))";
    }
}
