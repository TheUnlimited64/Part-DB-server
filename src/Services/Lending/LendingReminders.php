<?php

declare(strict_types=1);

namespace App\Services\Lending;

use App\Settings\SystemSettings\LocalizationSettings;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class LendingReminders
{
    private const CLAIM_SECONDS = 3600;

    public function __construct(
        private Connection $db,
        private LendingCalendar $calendar,
        private TranslatorInterface $translator,
        private LocalizationSettings $localization,
        private TransportInterface $transport,
        #[Autowire(env: 'MAILER_DSN')] private string $mailerDsn,
        #[Autowire(env: 'LENDING_MANAGER_EMAIL')] private string $managerEmail,
        #[Autowire(param: 'partdb.mail.sender_email')] private string $senderEmail,
    ) {
    }

    /** @return array{ready: int, sent: int, failed: int} */
    public function run(bool $dryRun): array
    {
        $manager = $dryRun ? null : $this->managerAddress();
        $counts = ['ready' => 0, 'sent' => 0, 'failed' => 0];
        $today = $this->calendar->today();
        $loans = $this->db->fetchAllAssociative(
            'SELECT id, due_on, recorded_on FROM internal_lending_loan
              WHERE active_part_id IS NOT NULL AND due_on BETWEEN ? AND ? ORDER BY due_on, id',
            [$today->format('Y-m-d'), $today->modify('+14 days')->format('Y-m-d')]
        );

        foreach ($loans as $loan) {
            $days = $this->calendar->reminderMilestone($loan['due_on'], $loan['recorded_on']);
            if ($days === null) {
                continue;
            }

            foreach (['borrower', 'manager'] as $recipient) {
                $key = ['loan_id' => $loan['id'], 'milestone' => $days, 'recipient' => $recipient];
                $now = $this->calendar->now()->getTimestamp();
                if ($dryRun) {
                    $counts['ready'] += $this->isReady($key, $now) ? 1 : 0;
                    continue;
                }

                $claim = $this->claim($key, $now);
                if ($claim === null) {
                    continue;
                }
                $counts['ready']++;

                $open = $this->db->fetchAssociative(
                    'SELECT l.borrower_email, l.due_on, l.recorded_on, p.name FROM internal_lending_loan l
                     INNER JOIN parts p ON p.id = l.active_part_id WHERE l.id = ?',
                    [$loan['id']]
                );
                if ($open === false || $days !== $this->calendar->reminderMilestone($open['due_on'], $open['recorded_on'])) {
                    $this->finish($key, $claim, null);
                    continue;
                }

                try {
                    $to = $recipient === 'manager' ? $manager : new Address($open['borrower_email']);
                    if ($to === null) {
                        throw new \LogicException('The manager address was not configured.');
                    }
                    $locale = $this->localization->locale;
                    $email = (new Email())
                        ->from($this->senderEmail)
                        ->to($to)
                        ->subject($this->translator->trans('lending.reminder.subject', locale: $locale))
                        ->text($this->translator->trans('lending.reminder.body', [
                            '%part%' => $open['name'],
                            '%date%' => $open['due_on'],
                        ], locale: $locale));
                    $this->transport->send($email);
                } catch (TransportExceptionInterface|RfcComplianceException) {
                    $this->finish($key, $claim, null);
                    $counts['failed']++;
                    continue;
                }

                $this->finish($key, $claim, $this->calendar->now()->getTimestamp());
                $counts['sent']++;
            }
        }

        return $counts;
    }

    public function managerAddress(): Address
    {
        // Reject null even in transport chains, where it could acknowledge a discarded message.
        if (trim($this->mailerDsn) === '' || preg_match('~(?:^|[\s(])null://~i', trim($this->mailerDsn))) {
            throw new \InvalidArgumentException('lending.reminder.no_transport');
        }

        try {
            return new Address($this->managerEmail);
        } catch (RfcComplianceException) {
            throw new \InvalidArgumentException('lending.reminder.no_manager');
        }
    }

    /** @param array{loan_id: string, milestone: int, recipient: string} $key */
    private function isReady(array $key, int $now): bool
    {
        $row = $this->db->fetchAssociative(
            'SELECT sent_at, claim_until FROM internal_lending_delivery WHERE loan_id = ? AND milestone = ? AND recipient = ?',
            array_values($key)
        );

        return $row === false || ($row['sent_at'] === null && ($row['claim_until'] === null || (int) $row['claim_until'] <= $now));
    }

    /** @param array{loan_id: string, milestone: int, recipient: string} $key */
    private function claim(array $key, int $now): ?string
    {
        if (!$this->isReady($key, $now)) {
            return null;
        }

        try {
            $this->db->transactional(fn (): int|string => $this->db->insert('internal_lending_delivery', $key));
        } catch (UniqueConstraintViolationException) {
            // Another worker created the delivery, or it is a retry of an existing row.
        }
        $claim = bin2hex(random_bytes(16));
        $changed = $this->db->executeStatement(
            'UPDATE internal_lending_delivery SET claim = ?, claim_until = ?
              WHERE loan_id = ? AND milestone = ? AND recipient = ? AND sent_at IS NULL
                AND (claim_until IS NULL OR claim_until <= ?)',
            [$claim, $now + self::CLAIM_SECONDS, ...array_values($key), $now]
        );

        return $changed === 1 ? $claim : null;
    }

    /** @param array{loan_id: string, milestone: int, recipient: string} $key */
    private function finish(array $key, string $claim, ?int $sentAt): void
    {
        $this->db->update('internal_lending_delivery', [
            'claim' => null,
            'claim_until' => null,
            'sent_at' => $sentAt,
        ], $key + ['claim' => $claim]);
    }
}
