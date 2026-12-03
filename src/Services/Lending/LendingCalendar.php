<?php

declare(strict_types=1);

namespace App\Services\Lending;

use App\Settings\SystemSettings\LocalizationSettings;
use Psr\Clock\ClockInterface;

final readonly class LendingCalendar
{
    public const MILESTONES = [14, 7, 0];

    public function __construct(private ClockInterface $clock, private LocalizationSettings $localization)
    {
    }

    public function today(): \DateTimeImmutable
    {
        return $this->now()->setTimezone(new \DateTimeZone($this->localization->timezone))->setTime(0, 0);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function date(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone($this->localization->timezone));
    }

    public function reminderMilestone(string $dueOn, string $recordedOn): ?int
    {
        $today = $this->today();
        $due = $this->date($dueOn);
        if ($today > $due) {
            return null;
        }

        foreach (array_reverse(self::MILESTONES) as $days) {
            $milestone = $due->sub(new \DateInterval("P{$days}D"));
            if ($milestone <= $today && $milestone >= $this->date($recordedOn)) {
                return $days;
            }
        }

        return null;
    }
}
