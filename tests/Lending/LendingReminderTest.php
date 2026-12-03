<?php

declare(strict_types=1);

namespace App\Tests\Lending;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Services\Lending\LendingCalendar;
use App\Services\Lending\LendingInventory;
use App\Services\Lending\LendingReminders;
use App\Services\Parts\PartLotWithdrawAddHelper;
use App\Settings\SystemSettings\LocalizationSettings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('DB')]
final class LendingReminderTest extends KernelTestCase
{
    public function testCalendarUsesLocalDatesDuringDaylightSaving(): void
    {
        self::bootKernel();
        $settings = clone self::getContainer()->get(LocalizationSettings::class);
        $settings->timezone = 'Europe/Berlin';
        $clock = new MockClock('2026-03-28 23:30:00 UTC');
        $calendar = new LendingCalendar($clock, $settings);

        self::assertSame('2026-03-29', $calendar->today()->format('Y-m-d'));
        self::assertSame(14, $calendar->reminderMilestone('2026-04-12', '2026-03-29'));
        self::assertNull($calendar->reminderMilestone('2026-04-11', '2026-03-29'));
        self::assertSame(7, $calendar->reminderMilestone('2026-04-02', '2026-03-20'));
        self::assertSame(0, $calendar->reminderMilestone('2026-03-29', '2026-03-29'));
        self::assertNull($calendar->reminderMilestone('2026-03-28', '2026-03-20'));
    }

    public function testSeparateDeliveriesRetryOnlyFailedRecipientAndStopAfterReturn(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $localization = $container->get(LocalizationSettings::class);
        $clock = new MockClock('2026-04-05 11:00:00 UTC');
        $calendar = new LendingCalendar($clock, $localization);
        $inventory = new LendingInventory($db, $em, $container->get(PartLotWithdrawAddHelper::class), $calendar);
        $category = (new Category())->setName('Reminder test category');
        $part = (new Part())->setName('Reminder test item');
        $part->setCategory($category)->addPartLot((new PartLot())->setAmount(1));
        $em->persist($category);
        $em->persist($part);
        $em->flush();

        $inventory->setCategory($category->getID(), true);
        $loanId = str_repeat('f', 32);
        $inventory->checkout($part->getID(), 1, $loanId, 'Private name', 'borrower@example.org', '2026-04-05', '2026-04-12');
        $addresses = [];
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::exactly(3))->method('send')->willReturnCallback(
            static function (Email $email) use (&$addresses): null {
                $addresses[] = $email->getTo()[0]->getAddress();
                self::assertCount(1, $email->getTo());
                self::assertStringNotContainsString('Private name', (string) $email->getTextBody());
                if (count($addresses) === 1) {
                    throw new TransportException('Test failure');
                }

                return null;
            }
        );
        $reminders = new LendingReminders($db, $calendar, $container->get(TranslatorInterface::class),
            $localization, $transport, 'smtp://localhost', 'manager@example.org', 'sender@example.org');

        self::assertSame(['ready' => 2, 'sent' => 0, 'failed' => 0], $reminders->run(true));
        self::assertSame(['ready' => 2, 'sent' => 1, 'failed' => 1], $reminders->run(false));
        self::assertSame(['ready' => 1, 'sent' => 1, 'failed' => 0], $reminders->run(false));
        self::assertSame(['ready' => 0, 'sent' => 0, 'failed' => 0], $reminders->run(false));
        self::assertSame(['borrower@example.org', 'manager@example.org', 'borrower@example.org'], $addresses);

        $inventory->returnLoan($loanId, $part->getID(), 1);
        $clock->modify('+7 days');
        self::assertSame(['ready' => 0, 'sent' => 0, 'failed' => 0], $reminders->run(false));
    }
}
