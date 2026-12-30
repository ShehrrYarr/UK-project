<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** A week from Monday to Sunday in the brand's own time, and the way times are read from forms and apps. */
final class Week
{
    private function __construct(public readonly CarbonImmutable $monday) {}

    /** The week that a date is in; this week without one. */
    public static function of(?string $date = null): self
    {
        $day = $date ? CarbonImmutable::parse($date, tenant_timezone()) : CarbonImmutable::now(tenant_timezone());

        return new self($day->startOfDay()->startOfWeek(CarbonInterface::MONDAY));
    }

    public function from(): string
    {
        return $this->monday->toDateString();
    }

    public function to(): string
    {
        return $this->monday->addDays(6)->toDateString();
    }

    /** @return list<string> */
    public function days(): array
    {
        return array_map(fn (int $i) => $this->monday->addDays($i)->toDateString(), range(0, 6));
    }

    public function shift(int $weeks): self
    {
        return new self($this->monday->addWeeks($weeks));
    }

    public function label(): string
    {
        return $this->monday->format('j M').' to '.$this->monday->addDays(6)->format('j M Y');
    }

    public static function today(): string
    {
        return CarbonImmutable::now(tenant_timezone())->toDateString();
    }

    /** "2026-12-31T09:00" on the branch's clock, as the moment it is stored. */
    public static function moment(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, tenant_timezone())->utc();
    }

    /** The branch's date at that moment. */
    public static function dateOf(CarbonInterface $moment): string
    {
        return $moment->toImmutable()->setTimezone(tenant_timezone())->toDateString();
    }

    /** "7h 05m" */
    public static function hours(int $minutes): string
    {
        return intdiv($minutes, 60).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m';
    }
}
