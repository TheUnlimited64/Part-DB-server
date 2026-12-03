<?php

declare(strict_types=1);

namespace App\Services\Lending;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Services\Parts\PartLotWithdrawAddHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;

final readonly class LendingInventory
{
    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private PartLotWithdrawAddHelper $stock,
        private LendingCalendar $calendar,
    ) {
    }

    /** @return list<array{id: int|string, name: string}> */
    public function catalogue(): array
    {
        return $this->db->fetchAllAssociative('SELECT p.id, p.name FROM parts p
            INNER JOIN internal_lending_category c ON c.category_id = p.id_category ORDER BY p.name, p.id');
    }

    /** @return list<array<string, mixed>> */
    public function openLoans(bool $showDates, bool $showBorrowers): array
    {
        $columns = 'l.id, l.active_part_id AS part_id, p.name';
        if ($showDates) {
            $columns .= ', l.lent_on, l.due_on';
        }
        if ($showBorrowers) {
            $columns .= ', l.borrower_name, l.borrower_email';
        }
        $order = $showDates ? 'l.due_on, p.name, l.id' : 'p.name, l.id';

        return $this->db->fetchAllAssociative("SELECT $columns FROM internal_lending_loan l
            INNER JOIN parts p ON p.id = l.active_part_id ORDER BY $order");
    }

    /** @return list<int> */
    public function enabledCategories(): array
    {
        return array_map('intval', $this->db->fetchFirstColumn('SELECT category_id FROM internal_lending_category'));
    }

    public function setCategory(int $categoryId, bool $enable): void
    {
        try {
            $this->db->transactional(function () use ($categoryId, $enable): void {
                if (!$this->lockRow('categories', $categoryId)) {
                    throw new LendingConflict();
                }
                $enabled = $this->db->fetchOne(
                    'SELECT category_id FROM internal_lending_category WHERE category_id = ?',
                    [$categoryId]
                ) !== false;
                if ($enable && !$enabled) {
                    $this->db->insert('internal_lending_category', ['category_id' => $categoryId]);
                } elseif (!$enable && $enabled) {
                    $this->db->delete('internal_lending_category', ['category_id' => $categoryId]);
                }
            });
        } catch (RetryableException $exception) {
            throw new LendingConflict(previous: $exception);
        }
    }

    /**
     * @return array{status: 'available'|'unavailable'|'loaned', canCheckout: bool}
     */
    public function availability(Part $part, int $actor): array
    {
        $partId = $part->getID() ?? throw new \LogicException();
        if ($this->db->fetchOne('SELECT id FROM internal_lending_loan WHERE active_part_id = ?', [$partId]) !== false) {
            return ['status' => 'loaned', 'canCheckout' => false];
        }
        $lot = $this->eligibleLot($part);

        return [
            'status' => $lot === null ? 'unavailable' : 'available',
            'canCheckout' => $lot !== null && $this->canUseLot($lot, $actor),
        ];
    }

    public function checkout(
        int $partId,
        int $actor,
        string $loanId,
        string $borrowerName,
        string $borrowerEmail,
        string $lentOn,
        string $dueOn,
    ): void {
        try {
            $this->db->transactional(function () use ($partId, $actor, $loanId, $borrowerName, $borrowerEmail, $lentOn, $dueOn): void {
                $part = $this->lockedPart($partId);
                $categoryId = $part->getCategory()?->getID();
                if ($categoryId === null || !$this->lockRow('categories', $categoryId)
                    || $this->db->fetchOne('SELECT category_id FROM internal_lending_category WHERE category_id = ?', [$categoryId]) === false
                    || $this->db->fetchOne('SELECT id FROM internal_lending_loan WHERE id = ? OR active_part_id = ?', [$loanId, $partId]) !== false) {
                    throw new LendingConflict();
                }

                $lot = $this->eligibleLot($part, lock: true);
                $lotId = $lot?->getID();
                if ($lot === null || $lotId === null || !$this->canUseLot($lot, $actor)) {
                    throw new LendingConflict();
                }

                $this->stock->withdraw($lot, 1, 'Loan '.$loanId, $this->calendar->date($lentOn));
                $this->em->flush();
                $this->db->insert('internal_lending_loan', [
                    'id' => $loanId,
                    'part_id' => $partId,
                    'active_part_id' => $partId,
                    'active_lot_id' => $lotId,
                    'borrower_name' => $borrowerName,
                    'borrower_email' => $borrowerEmail,
                    'lent_on' => $lentOn,
                    'due_on' => $dueOn,
                    'recorded_on' => $this->calendar->today()->format('Y-m-d'),
                    'issued_by' => $actor,
                ]);
            });
        } catch (RetryableException|UniqueConstraintViolationException $exception) {
            throw new LendingConflict(previous: $exception);
        }
    }

    public function returnLoan(string $loanId, int $partId, int $actor): void
    {
        try {
            $this->db->transactional(function () use ($loanId, $partId, $actor): void {
                $this->lockedPart($partId);
                $lotId = $this->db->fetchOne(
                    'SELECT active_lot_id FROM internal_lending_loan WHERE id = ? AND active_part_id = ?',
                    [$loanId, $partId]
                );
                if ($lotId === false || !$this->lockRow('part_lots', (int) $lotId)) {
                    throw new LendingConflict();
                }
                $lot = $this->em->find(PartLot::class, (int) $lotId);
                if (!$lot instanceof PartLot) {
                    throw new LendingConflict();
                }
                $this->refreshLocked($lot);
                $raw = $this->db->fetchOne('SELECT amount FROM part_lots WHERE id = ?', [$lotId]);
                if ($raw === false || (float) $raw !== 0.0 || $lot->isInstockUnknown() || $lot->getPart()?->getID() !== $partId) {
                    throw new LendingConflict();
                }
                $closed = $this->db->update('internal_lending_loan', [
                    'active_part_id' => null,
                    'active_lot_id' => null,
                    'borrower_name' => null,
                    'borrower_email' => null,
                    'returned_at' => $this->calendar->now()->format(DATE_ATOM),
                    'returned_by' => $actor,
                ], ['id' => $loanId, 'active_part_id' => $partId]);
                if ($closed !== 1) {
                    throw new LendingConflict();
                }

                // This is the unit previously withdrawn from this location, even if it is now marked full.
                $this->stock->add($lot, 1, 'Loan return '.$loanId, returnToHomeLocation: true);
                $this->em->flush();
            });
        } catch (RetryableException $exception) {
            throw new LendingConflict(previous: $exception);
        }
    }

    private function canUseLot(PartLot $lot, int $actor): bool
    {
        return $lot->getOwner() === null || $lot->getOwner()->getID() === $actor;
    }

    private function eligibleLot(Part $part, bool $lock = false): ?PartLot
    {
        if ($part->getPartUnit() !== null) {
            return null;
        }
        $query = 'SELECT id, amount FROM part_lots WHERE id_part = ? LIMIT 2';
        if ($lock && !$this->isSQLite()) {
            $query .= ' FOR UPDATE';
        }
        $rows = $this->db->fetchAllAssociative($query, [$part->getID()]);
        if (count($rows) !== 1 || (float) $rows[0]['amount'] !== 1.0) {
            return null;
        }

        $lot = $this->em->find(PartLot::class, (int) $rows[0]['id']);
        if (!$lot instanceof PartLot) {
            return null;
        }
        if ($lock) {
            $this->refreshLocked($lot);
        }
        if ($lot->isInstockUnknown()
            || ($lot->getExpirationDate() !== null && $lot->getExpirationDate() < $this->calendar->now())) {
            return null;
        }

        return $lot;
    }

    private function lockedPart(int $id): Part
    {
        if (!$this->lockRow('parts', $id)) {
            throw new LendingConflict();
        }
        $part = $this->em->find(Part::class, $id);
        if (!$part instanceof Part) {
            throw new LendingConflict();
        }
        $this->refreshLocked($part);

        return $part;
    }

    /** @param 'parts'|'part_lots'|'categories' $table */
    private function lockRow(string $table, int $id): bool
    {
        if ($this->isSQLite()) {
            // Reserve the writer lock before reading any state, avoiding a stale read-to-write upgrade.
            return $this->db->executeStatement("UPDATE $table SET id = id WHERE id = ?", [$id]) === 1;
        }

        return $this->db->fetchOne("SELECT id FROM $table WHERE id = ? FOR UPDATE", [$id]) !== false;
    }

    private function refreshLocked(Part|PartLot $entity): void
    {
        // MySQL's default repeatable-read isolation needs a current read after taking the row lock.
        // PostgreSQL already has the row lock and does not allow FOR UPDATE on Doctrine's nullable joins.
        $lockMode = $this->db->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? LockMode::PESSIMISTIC_WRITE : LockMode::NONE;
        $this->em->refresh($entity, $lockMode);
    }

    private function isSQLite(): bool
    {
        return $this->db->getDatabasePlatform() instanceof SQLitePlatform;
    }
}
