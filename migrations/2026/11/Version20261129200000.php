<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129200000 extends AbstractMigration
{
    private const ENDPOINT_COLUMNS = [
        'element_id',
        'pole_index',
        'pole_side',
        'terminal_block_id',
        'terminal_index',
        'contact_side',
        'cable_wire_id',
        'busbar_id',
        'busbar_feed_index',
    ];

    private const CHECKS = [
        'chk_panel_wire__colour',
        'chk_panel_wire__cross_section',
        'chk_panel_wire__start_endpoint',
        'chk_panel_wire__end_endpoint',
        'chk_panel_wire__start_pole',
        'chk_panel_wire__end_pole',
        'chk_panel_wire__start_terminal',
        'chk_panel_wire__end_terminal',
        'chk_panel_wire__start_busbar',
        'chk_panel_wire__end_busbar',
    ];

    /** FK / index names per column */
    private const FKS = [
        '167ed8d06dd085da' => 'start_element_id',
        '167ed8d0115772aa' => 'end_element_id',
        '167ed8d04d6e3819' => 'start_terminal_block_id',
        '167ed8d08bbeb235' => 'end_terminal_block_id',
        '167ed8d0dbeb07d7' => 'start_cable_wire_id',
        '167ed8d0a73b0e02' => 'end_cable_wire_id',
        '167ed8d0dc3c1791' => 'start_busbar_id',
        '167ed8d08724d05f' => 'end_busbar_id',
    ];

    public function getDescription(): string
    {
        return 'Fold panel_wire colour/cross-section/endpoint columns and panel_wire_bend into panel_wire.params JSONB.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE panel_wire ADD params JSONB DEFAULT NULL');

        $this->addSql(sprintf(<<<'SQL'
            UPDATE panel_wire w SET params = jsonb_build_object(
                'colour', w.colour,
                'crossSection', w.cross_section,
                'start', %s,
                'end', %s,
                'bends', (
                    SELECT COALESCE(jsonb_agg(jsonb_build_object('x', b.x_mm, 'y', b.y_mm) ORDER BY b.position), '[]'::jsonb)
                    FROM panel_wire_bend b WHERE b.wire_id = w.id
                )
            ) WHERE w.params IS NULL
            SQL, $this->endpointSql('start'), $this->endpointSql('end')));

        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM panel_wire WHERE params IS NULL) THEN
                    RAISE EXCEPTION 'panel_wire.params backfill left NULL rows';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM panel_wire
                    WHERE jsonb_typeof(params->'start') IS DISTINCT FROM 'object'
                       OR jsonb_typeof(params->'end') IS DISTINCT FROM 'object'
                ) THEN
                    RAISE EXCEPTION 'panel_wire.params has a wire without start/end endpoint';
                END IF;
                IF (SELECT count(*) FROM panel_wire_bend)
                    <> (SELECT COALESCE(sum(jsonb_array_length(params->'bends')), 0) FROM panel_wire) THEN
                    RAISE EXCEPTION 'panel_wire.params bend count differs from panel_wire_bend';
                END IF;
            END
            $$
            SQL);

        $this->addSql('ALTER TABLE panel_wire ALTER params SET NOT NULL');

        // 50 = PanelContentValidator::MAX_BENDS_PER_WIRE. COALESCE: a NULL CHECK result passes.
        // CASE: AND evaluation order is not guaranteed and jsonb_array_length errors on non-arrays.
        $this->addSql(<<<'SQL'
            ALTER TABLE panel_wire ADD CONSTRAINT chk_panel_wire__params_shape CHECK (
                jsonb_typeof(params) = 'object'
                AND COALESCE(jsonb_typeof(params->'start'), '') = 'object'
                AND COALESCE(jsonb_typeof(params->'end'), '') = 'object'
                AND CASE WHEN jsonb_typeof(params->'bends') = 'array' THEN jsonb_array_length(params->'bends') <= 50 ELSE false END
            )
            SQL);

        $this->addSql('DROP TABLE panel_wire_bend');

        foreach (self::CHECKS as $check) {
            $this->addSql(sprintf('ALTER TABLE panel_wire DROP CONSTRAINT %s', $check));
        }
        foreach (self::FKS as $suffix => $column) {
            $this->addSql(sprintf('ALTER TABLE panel_wire DROP CONSTRAINT fk_%s', $suffix));
            $this->addSql(sprintf('DROP INDEX idx_%s', $suffix));
        }

        $drops = ['colour', 'cross_section'];
        foreach (['start', 'end'] as $prefix) {
            foreach (self::ENDPOINT_COLUMNS as $column) {
                $drops[] = $prefix . '_' . $column;
            }
        }
        $this->addSql('ALTER TABLE panel_wire ' . implode(', ', array_map(
            static fn(string $c): string => 'DROP ' . $c,
            $drops,
        )));
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Wire columns and panel_wire_bend are folded into panel_wire.params.');
    }

    private function endpointSql(string $p): string
    {
        return <<<SQL
            CASE
                WHEN w.{$p}_element_id IS NOT NULL THEN jsonb_build_object('kind', 'pole', 'elementId', w.{$p}_element_id::text, 'poleIndex', w.{$p}_pole_index, 'side', w.{$p}_pole_side)
                WHEN w.{$p}_terminal_block_id IS NOT NULL THEN jsonb_build_object('kind', 'terminal', 'terminalBlockId', w.{$p}_terminal_block_id::text, 'terminalIndex', w.{$p}_terminal_index, 'contactSide', w.{$p}_contact_side)
                WHEN w.{$p}_cable_wire_id IS NOT NULL THEN jsonb_build_object('kind', 'cableWire', 'cableWireId', w.{$p}_cable_wire_id::text)
                WHEN w.{$p}_busbar_id IS NOT NULL THEN jsonb_build_object('kind', 'busbar', 'busbarId', w.{$p}_busbar_id::text, 'feedIndex', w.{$p}_busbar_feed_index)
            END
            SQL;
    }
}
