<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\Lending\LendingReminders;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'partdb:lending:send-reminders', description: 'Send lending reminders')]
final class LendingRemindersCommand extends Command
{
    public function __construct(
        private readonly LendingReminders $reminders,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count eligible deliveries without sending mail or changing state');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $counts = $this->reminders->run((bool) $input->getOption('dry-run'));
        } catch (\InvalidArgumentException $exception) {
            $output->writeln($this->translator->trans($exception->getMessage()));

            return self::FAILURE;
        }
        $output->writeln($this->translator->trans('lending.reminder.summary', [
            '%ready%' => $counts['ready'],
            '%sent%' => $counts['sent'],
            '%failed%' => $counts['failed'],
        ]));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
