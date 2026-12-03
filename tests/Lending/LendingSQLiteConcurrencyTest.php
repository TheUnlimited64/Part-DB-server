<?php

declare(strict_types=1);

namespace App\Tests\Lending;

use App\Services\Lending\LendingConflict;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261203120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class LendingSQLiteConcurrencyTest extends TestCase
{
    public function testSecondConnectionCannotChangeStockDuringOrAfterCheckout(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('This test requires the SQLite PDO driver.');
        }

        require_once dirname(__DIR__, 2).'/migrations/Version20261203120000.php';
        $path = tempnam(sys_get_temp_dir(), 'lending-test-');
        self::assertIsString($path);
        $checkout = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $native = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        try {
            $checkout->executeStatement('CREATE TABLE categories (id INTEGER PRIMARY KEY)');
            $checkout->executeStatement('CREATE TABLE parts (id INTEGER PRIMARY KEY)');
            $checkout->executeStatement('CREATE TABLE part_lots (
                id INTEGER PRIMARY KEY, id_part INTEGER NOT NULL, instock_unknown BOOLEAN NOT NULL, amount FLOAT NOT NULL
            )');
            $migration = new Version20261203120000($checkout, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $checkout->executeStatement($query->getStatement());
            }

            $checkout->executeStatement('INSERT INTO parts VALUES (1)');
            $checkout->executeStatement('INSERT INTO part_lots VALUES (1, 1, FALSE, 1)');
            $native->executeStatement('PRAGMA busy_timeout = 1');
            $native->executeStatement('PRAGMA foreign_keys = OFF');

            $checkout->beginTransaction();
            $checkout->executeStatement('UPDATE parts SET id = id WHERE id = 1');
            $checkout->executeStatement('UPDATE part_lots SET amount = 0 WHERE id = 1');
            try {
                $native->executeStatement('UPDATE part_lots SET amount = 4 WHERE id = 1');
                self::fail('Concurrent write should wait for checkout.');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('locked', $exception->getMessage());
            }
            $checkout->executeStatement("INSERT INTO internal_lending_loan
                (id, part_id, active_part_id, active_lot_id, lent_on, due_on, recorded_on, issued_by)
                VALUES ('test', 1, 1, 1, '2026-01-01', '2026-01-02', '2026-01-01', 1)");
            $checkout->commit();

            foreach (['UPDATE part_lots SET amount = 4 WHERE id = 1', 'DELETE FROM parts WHERE id = 1'] as $query) {
                try {
                    $native->executeStatement($query);
                    self::fail('A native writer must not change an open loan.');
                } catch (DatabaseException $exception) {
                    self::assertTrue(LendingConflict::protectsStock($exception));
                }
            }

            $checkout->beginTransaction();
            $checkout->executeStatement("UPDATE internal_lending_loan
                SET active_part_id = NULL, active_lot_id = NULL WHERE id = 'test'");
            $checkout->executeStatement('UPDATE part_lots SET amount = 1 WHERE id = 1');
            $checkout->rollBack();
            self::assertSame(0.0, (float) $native->fetchOne('SELECT amount FROM part_lots WHERE id = 1'));
            self::assertSame('test', $native->fetchOne('SELECT id FROM internal_lending_loan WHERE active_part_id = 1'));
        } finally {
            $native->close();
            $checkout->close();
            unlink($path);
        }
    }
}
