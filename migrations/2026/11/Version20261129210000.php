<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'one_time_code.code_hash: CHAR(64) to VARCHAR(64), drop the hex-only CHECK (plain codes allowed)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE one_time_code DROP CONSTRAINT chk_one_time_code__code_hash');
        $this->addSql('ALTER TABLE one_time_code ALTER COLUMN code_hash TYPE VARCHAR(64) USING rtrim(code_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM one_time_code WHERE code_hash !~ '^[0-9a-f]{64}$') THEN
                    RAISE EXCEPTION 'Cannot revert: one_time_code contains plain (non-hash) codes; delete them first.';
                END IF;
            END
            $$
            SQL);
        $this->addSql('ALTER TABLE one_time_code ALTER COLUMN code_hash TYPE CHAR(64)');
        $this->addSql("ALTER TABLE one_time_code ADD CONSTRAINT chk_one_time_code__code_hash CHECK (code_hash ~ '^[0-9a-f]{64}$')");
    }
}
