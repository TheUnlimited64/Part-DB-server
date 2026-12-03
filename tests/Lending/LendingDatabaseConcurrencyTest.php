<?php

declare(strict_types=1);

namespace App\Tests\Lending;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\EventListener\LogSystem\EventLoggerListener;
use App\Services\Lending\LendingConflict;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('DB')]
#[SkipDatabaseRollback]
final class LendingDatabaseConcurrencyTest extends KernelTestCase
{
    public function testOtherConnectionsCannotWriteDuringCheckoutAndReturn(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $platform = $db->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform && !isset($db->getParams()['path'])) {
            self::markTestSkipped('Independent SQLite connections require a database file.');
        }

        // Test rows must commit to be visible to the second connection. Keep their setup out of the audit log.
        $events = $em->getEventManager();
        foreach ($events->getAllListeners() as $name => $listeners) {
            foreach ($listeners as $listener) {
                if ($listener instanceof EventLoggerListener) {
                    $events->removeEventListener([$name], $listener);
                }
            }
        }
        $category = (new Category())->setName('Lending concurrency test');
        $part = (new Part())->setName('Lending concurrency test');
        $lot = (new PartLot())->setAmount(1);
        $part->setCategory($category)->addPartLot($lot);
        $em->persist($category);
        $em->persist($part);
        $em->flush();
        $partId = $part->getID();
        $lotId = $lot->getID();
        $loanId = bin2hex(random_bytes(16));

        $native = DriverManager::getConnection($db->getParams());
        try {
            $native->executeStatement(match (true) {
                $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 1',
                $platform instanceof AbstractMySQLPlatform => 'SET SESSION innodb_lock_wait_timeout = 1',
                default => "SET lock_timeout = '150ms'",
            });
            self::assertSame(1.0, $this->amount($native, $lotId));

            $db->beginTransaction();
            $db->executeStatement('UPDATE parts SET id = id WHERE id = ?', [$partId]);
            $db->update('part_lots', ['amount' => 0], ['id' => $lotId]);
            $this->assertConcurrentWriteBlocked($native, 'UPDATE part_lots SET amount = 5 WHERE id = ?', $lotId);
            $db->insert('internal_lending_loan', [
                'id' => $loanId, 'part_id' => $partId, 'active_part_id' => $partId, 'active_lot_id' => $lotId,
                'lent_on' => '2026-01-01', 'due_on' => '2026-01-02', 'recorded_on' => '2026-01-01', 'issued_by' => 1,
            ]);
            $db->commit();

            self::assertSame(0.0, $this->amount($native, $lotId));
            try {
                $native->update('part_lots', ['amount' => 5], ['id' => $lotId]);
                self::fail('An ordinary stock change must also fail once checkout has committed.');
            } catch (DatabaseException $exception) {
                self::assertTrue(LendingConflict::protectsStock($exception), $exception->getMessage());
            }

            $db->beginTransaction();
            $db->executeStatement('UPDATE parts SET id = id WHERE id = ?', [$partId]);
            $db->executeStatement('UPDATE part_lots SET id = id WHERE id = ?', [$lotId]);
            $db->update('internal_lending_loan', ['active_part_id' => null, 'active_lot_id' => null], ['id' => $loanId]);
            $db->update('part_lots', ['amount' => 1], ['id' => $lotId]);
            $this->assertConcurrentWriteBlocked($native, 'DELETE FROM parts WHERE id = ?', $partId);
            $db->rollBack();
            self::assertSame(0.0, $this->amount($native, $lotId));
            self::assertSame($loanId, $native->fetchOne('SELECT id FROM internal_lending_loan WHERE active_part_id = ?', [$partId]));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $native->close();
            $db->delete('internal_lending_loan', ['id' => $loanId]);
            $db->delete('part_lots', ['id' => $lotId]);
            $db->delete('parts', ['id' => $partId]);
            $db->delete('categories', ['id' => $category->getID()]);
        }
    }

    private function amount(Connection $db, int $lotId): float
    {
        return (float) $db->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$lotId]);
    }

    private function assertConcurrentWriteBlocked(Connection $db, string $sql, int $id): void
    {
        try {
            $db->executeStatement($sql, [$id]);
            self::fail('The second connection must wait for the first transaction.');
        } catch (DatabaseException $exception) {
            self::assertMatchesRegularExpression('/lock|busy/i', $exception->getMessage());
        }
    }
}
