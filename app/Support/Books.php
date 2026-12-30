<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Guards the dates of everything that reaches the ledger or the stock book:
 *  - closed days: nothing dated on or before the "closed through" date can be added, changed or deleted;
 *  - the back-date window: staff without books.backdate can only work up to N days back.
 * Called from LedgerService and StockService, so every module (screens, API, offline sync, imports) is covered.
 */
class Books
{
    /** Set while an offline device's bills are being saved: they keep their real date even outside the back-date window. */
    private static bool $device = false;

    /** Lets trusted system steps (demo reset, restore) skip the checks. */
    private static bool $off = false;

    public static function closedThrough(): ?CarbonImmutable
    {
        $d = Tenant::business()?->setting('closed_through');

        return $d ? CarbonImmutable::parse($d)->startOfDay() : null;
    }

    public static function isClosed(string|\DateTimeInterface $date): bool
    {
        $closed = self::closedThrough();

        return $closed !== null && CarbonImmutable::parse($date)->startOfDay()->lte($closed);
    }

    /** First date that can still be used. */
    public static function firstOpenDate(): ?CarbonImmutable
    {
        return self::closedThrough()?->addDay();
    }

    /** Days back staff may enter or change entries; null = no limit. */
    public static function backdateDays(): ?int
    {
        $n = Tenant::business()?->setting('backdate_days');

        return $n === null || $n === '' ? null : max(0, (int) $n);
    }

    /** Earliest date the signed-in user may use, from the back-date window (null = no limit for them). */
    public static function earliestForUser(): ?CarbonImmutable
    {
        $days = self::backdateDays();
        $user = auth()->user();
        if ($days === null || ! $user || self::$device || $user->can('books.backdate')) {
            return null;
        }

        return CarbonImmutable::today()->subDays($days);
    }

    /**
     * @param  bool  $changing  true when an existing entry on this date is being edited or deleted
     *
     * @throws ValidationException
     */
    public static function check(string|\DateTimeInterface|null $date, bool $changing = false): void
    {
        if (self::$off || $date === null || ! Tenant::id()) {
            return;
        }
        $day = CarbonImmutable::parse($date)->startOfDay();

        if (self::isClosed($day)) {
            throw ValidationException::withMessages(['date' => $changing
                ? __('This entry is dated :date and the books are closed up to :closed. Ask the owner to reopen them to change it.', ['date' => $day->format('d-m-Y'), 'closed' => self::closedThrough()->format('d-m-Y')])
                : __('The books are closed up to :closed. Choose a later date, or ask the owner to reopen them.', ['closed' => self::closedThrough()->format('d-m-Y')])]);
        }

        if (($earliest = self::earliestForUser()) && $day->lt($earliest)) {
            throw ValidationException::withMessages(['date' => $changing
                ? __('This entry is dated :date. You can change entries from :earliest onwards; ask a manager for older ones.', ['date' => $day->format('d-m-Y'), 'earliest' => $earliest->format('d-m-Y')])
                : __('You can enter dates from :earliest onwards (:n days back). Ask a manager for older entries.', ['earliest' => $earliest->format('d-m-Y'), 'n' => self::backdateDays()])]);
        }
    }

    /** Run an offline device's sync: the back-date window doesn't apply (the bill really was made on that day). */
    public static function asDevice(callable $callback): mixed
    {
        $was = self::$device;
        self::$device = true;
        try {
            return $callback();
        } finally {
            self::$device = $was;
        }
    }

    public static function unguarded(callable $callback): mixed
    {
        $was = self::$off;
        self::$off = true;
        try {
            return $callback();
        } finally {
            self::$off = $was;
        }
    }
}
