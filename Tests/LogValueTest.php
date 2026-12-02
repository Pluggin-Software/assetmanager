<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

require_once Paths::web() . '/core/scripts/base_functions.php';

/**
 * A posted custom-field value, as the column it is bound for will take it.
 *
 * This module's whole premise is that an admin defines the fields, so what
 * arrives at the database is only as well-formed as the form somebody built in
 * the field editor. The storage column is picked from the field's TYPE, and the
 * columns are not all strings: `boolean` is int NOT NULL, `date_logged` is the
 * row's own "when logged" stamp, and `date_value` — new in 1.9 — is the answer
 * to a date field and is the one column here allowed to be null.
 */
final class LogValueTest extends TestCase
{
    private function call(string $column, mixed $data): mixed
    {
        $am = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();

        $m = new ReflectionMethod(AssetManager::class, 'log_value_for_column');
        $m->setAccessible(true);

        return $m->invoke($am, $column, $data);
    }

    /* ===================================================================== */

    /**
     * The one that was storing 1970.
     *
     * strtotime() answers false for anything it cannot read, and false is not
     * null, so `mysql_timestamp(strtotime($data))` date()'d it to the epoch and
     * stored that — a log entry dated 1 January 1970, with nothing raised.
     */
    #[DataProvider('unreadableDates')]
    public function testAnUnreadableDateFallsBackToNowNotTheEpoch(mixed $data): void
    {
        $stored = $this->call('date_logged', $data);

        self::assertNotSame('1970-01-01 00:00:00', $stored);
        self::assertSame(
            date('Y-m-d'),
            substr((string) $stored, 0, 10),
            'an unreadable date records when it was logged, which is the honest answer'
        );
    }

    public static function unreadableDates(): array
    {
        return [
            'left blank'        => [''],
            'whitespace'        => ['   '],
            'not a date at all' => ['sometime next week-ish'],
            'null'              => [null],
        ];
    }

    /** A date that can be read is kept, in the format the column stores. */
    public function testAReadableDateIsKept(): void
    {
        self::assertSame('2026-08-03 00:00:00', $this->call('date_logged', '08/03/2026'));
        self::assertSame('2026-08-03 14:30:00', $this->call('date_logged', '2026-08-03 14:30:00'));
    }

    /* ===================================================================== */

    /**
     * The point of 1.9: an unanswered date field records nothing.
     *
     * Before it, a date_picker's answer WAS date_logged, which can never be
     * null — so Forms::date_picker()'s default of today stood, and a field
     * nobody filled in claimed the work had been done today. Not one of the
     * seven date fields is marked required, so blank was always meant to be a
     * legal answer.
     */
    #[DataProvider('unansweredDates')]
    public function testAnUnansweredDateIsStoredAsNull(mixed $data): void
    {
        self::assertNull(
            $this->call('date_value', $data),
            'a date nobody gave must not silently become today'
        );
    }

    public static function unansweredDates(): array
    {
        return [
            'left blank'        => [''],
            'whitespace'        => ['   '],
            'cleared by the X'  => [null],
            'not a date at all' => ['sometime next week-ish'],
        ];
    }

    /** An answered one is kept, in the format the column stores. */
    public function testAnAnsweredDateIsKept(): void
    {
        self::assertSame('2026-08-03 00:00:00', $this->call('date_value', '2026-08-03'));
        self::assertSame('2026-08-03 00:00:00', $this->call('date_value', '08/03/2026'));
    }

    /**
     * date_value is nullable and date_logged is not, and the same blank input
     * has to land differently in each. This is the whole reason they are two
     * columns rather than one.
     */
    public function testTheTwoDateColumnsTreatABlankDifferently(): void
    {
        self::assertNull($this->call('date_value', ''));
        self::assertSame(date('Y-m-d'), substr((string) $this->call('date_logged', ''), 0, 10));
    }

    /**
     * A date outside a timestamp's 1970–2038 range survives, which is why the
     * column is datetime. "Date Purchased" is exactly the field that would want
     * one.
     */
    public function testADateOutsideTheTimestampRangeIsKept(): void
    {
        self::assertSame('1968-04-11 00:00:00', $this->call('date_value', '1968-04-11'));
        self::assertSame('2044-01-06 00:00:00', $this->call('date_value', '2044-01-06'));
    }

    /* ===================================================================== */

    /**
     * `boolean` is int(11) NOT NULL. An empty string reaching it fails the
     * WHOLE insert under strict mode and silently stores 0 without it — the
     * same split that made the Checkout account dropdown look like a local-only
     * problem for as long as it did.
     */
    #[DataProvider('booleans')]
    public function testTheBooleanColumnAlwaysReceivesAnInteger(mixed $data, int $expected): void
    {
        $value = $this->call('boolean', $data);

        self::assertIsInt($value);
        self::assertSame($expected, $value);
    }

    public static function booleans(): array
    {
        return [
            'checked'           => ['1', 1],
            'the hidden zero'   => ['0', 0],
            'empty string'      => ['', 0],
            'null'              => [null, 0],
            'already an int'    => [1, 1],
        ];
    }

    /**
     * The `checkboxes` field type is offered in the field editor and posts an
     * array, while its storage column is varchar(255). No such field exists
     * yet, which is the only reason this has never been seen — the first one an
     * admin creates would have stored the literal string "Array", or failed.
     */
    public function testSeveralPostedValuesBecomeOneReadableString(): void
    {
        self::assertSame(
            'Windows, Office, Antivirus',
            $this->call('text', ['Windows', 'Office', 'Antivirus'])
        );
    }

    /** Blank entries in that array are dropped rather than punctuated. */
    public function testBlanksInAMultipleValueFieldAreDropped(): void
    {
        self::assertSame('Windows, Office', $this->call('text', ['Windows', '', '  ', 'Office']));
        self::assertSame('', $this->call('text', ['', '   ']));
    }

    /** An array reaching the boolean column still lands as an int. */
    public function testAnArrayReachingTheBooleanColumnIsStillAnInteger(): void
    {
        self::assertIsInt($this->call('boolean', ['1']));
    }

    /**
     * text and long_text are nullable strings and are passed through, because
     * an empty answer to a text field is a real answer and not an error.
     */
    #[DataProvider('passthrough')]
    public function testTextColumnsArePassedThrough(string $column): void
    {
        self::assertSame('Serviced at Horn Point', $this->call($column, 'Serviced at Horn Point'));
        self::assertSame('', $this->call($column, ''));
    }

    public static function passthrough(): array
    {
        return [['text'], ['long_text']];
    }
}
