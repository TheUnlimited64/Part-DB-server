<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261203120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add lending records, category settings, reminder delivery tracking and stock protection';
    }

    public function preDown(Schema $schema): void
    {
        $this->abortIf(
            $this->connection->fetchOne('SELECT 1 FROM internal_lending_loan WHERE active_part_id IS NOT NULL LIMIT 1') !== false,
            'Close all open loans before removing the lending module.'
        );
    }

    private function createTables(string $engine = ''): void
    {
        // The tables are owned by this migration and accessed through DBAL, outside the ORM schema.
        $this->addSql('CREATE TABLE internal_lending_category (
            category_id INTEGER NOT NULL PRIMARY KEY,
            FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE CASCADE
        )'.$engine);
        $this->addSql('CREATE TABLE internal_lending_loan (
            id VARCHAR(32) NOT NULL PRIMARY KEY,
            part_id INTEGER NOT NULL,
            active_part_id INTEGER DEFAULT NULL UNIQUE,
            active_lot_id INTEGER DEFAULT NULL UNIQUE,
            borrower_name VARCHAR(255) DEFAULT NULL,
            borrower_email VARCHAR(254) DEFAULT NULL,
            lent_on DATE NOT NULL,
            due_on DATE NOT NULL,
            recorded_on DATE NOT NULL,
            issued_by INTEGER NOT NULL,
            returned_at VARCHAR(25) DEFAULT NULL,
            returned_by INTEGER DEFAULT NULL,
            CONSTRAINT lending_active_part_fk FOREIGN KEY (active_part_id) REFERENCES parts (id) ON DELETE RESTRICT,
            CONSTRAINT lending_active_lot_fk FOREIGN KEY (active_lot_id) REFERENCES part_lots (id) ON DELETE RESTRICT
        )'.$engine);
        $this->addSql('CREATE TABLE internal_lending_delivery (
            loan_id VARCHAR(32) NOT NULL,
            milestone SMALLINT NOT NULL,
            recipient VARCHAR(8) NOT NULL,
            claim VARCHAR(32) DEFAULT NULL,
            claim_until BIGINT DEFAULT NULL,
            sent_at BIGINT DEFAULT NULL,
            PRIMARY KEY (loan_id, milestone, recipient),
            FOREIGN KEY (loan_id) REFERENCES internal_lending_loan (id) ON DELETE CASCADE
        )'.$engine);
    }

    private function dropTables(): void
    {
        $this->addSql('DROP TABLE internal_lending_delivery');
        $this->addSql('DROP TABLE internal_lending_loan');
        $this->addSql('DROP TABLE internal_lending_category');
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->createTables(' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4');
        $this->addSql(<<<'SQL'
            CREATE TRIGGER lending_protect_lot BEFORE UPDATE ON part_lots FOR EACH ROW
            BEGIN
                DECLARE active_loan VARCHAR(32) DEFAULT NULL;
                DECLARE CONTINUE HANDLER FOR NOT FOUND SET active_loan = NULL;
                IF NEW.amount <> OLD.amount OR NEW.instock_unknown <> OLD.instock_unknown OR NEW.id_part <> OLD.id_part THEN
                    SELECT id INTO active_loan FROM internal_lending_loan WHERE active_lot_id = OLD.id FOR UPDATE;
                    IF active_loan IS NOT NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'partdb_lending_active_stock';
                    END IF;
                END IF;
            END
            SQL);
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER lending_protect_lot');
        $this->dropTables();
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->createTables();
        $this->addSql(<<<'SQL'
            CREATE FUNCTION lending_protect_lot() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.amount, NEW.instock_unknown, NEW.id_part)
                    IS DISTINCT FROM (OLD.amount, OLD.instock_unknown, OLD.id_part)
                    AND EXISTS (SELECT 1 FROM internal_lending_loan WHERE active_lot_id = OLD.id) THEN
                    RAISE EXCEPTION 'partdb_lending_active_stock' USING ERRCODE = 'P0001';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql('CREATE TRIGGER lending_protect_lot BEFORE UPDATE ON part_lots
            FOR EACH ROW EXECUTE PROCEDURE lending_protect_lot()');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER lending_protect_lot ON part_lots');
        $this->addSql('DROP FUNCTION lending_protect_lot()');
        $this->dropTables();
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->createTables();
        $this->addSql(<<<'SQL'
            CREATE TRIGGER lending_protect_lot BEFORE UPDATE OF amount, instock_unknown, id_part ON part_lots
            WHEN (NEW.amount IS NOT OLD.amount OR NEW.instock_unknown IS NOT OLD.instock_unknown OR NEW.id_part IS NOT OLD.id_part)
              AND EXISTS (SELECT 1 FROM internal_lending_loan WHERE active_lot_id = OLD.id)
            BEGIN
                SELECT RAISE(ABORT, 'partdb_lending_active_stock');
            END
            SQL);

        // Part-DB supports SQLite installations with foreign key enforcement disabled.
        foreach (['part_lots' => 'active_lot_id', 'parts' => 'active_part_id'] as $table => $column) {
            $this->addSql("CREATE TRIGGER lending_protect_{$table}_delete BEFORE DELETE ON $table
                WHEN EXISTS (SELECT 1 FROM internal_lending_loan WHERE $column = OLD.id)
                BEGIN SELECT RAISE(ABORT, 'partdb_lending_active_stock'); END");
        }
        $this->addSql('CREATE TRIGGER lending_remove_category AFTER DELETE ON categories
            BEGIN DELETE FROM internal_lending_category WHERE category_id = OLD.id; END');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER lending_remove_category');
        $this->addSql('DROP TRIGGER lending_protect_parts_delete');
        $this->addSql('DROP TRIGGER lending_protect_part_lots_delete');
        $this->addSql('DROP TRIGGER lending_protect_lot');
        $this->dropTables();
    }
}
