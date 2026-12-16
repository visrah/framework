<?php

namespace Illuminate\Support;

use Carbon\Carbon as BaseCarbon;
use Carbon\CarbonImmutable as BaseCarbonImmutable;
use Carbon\FactoryImmutable;
use DateTime;
use DateTimeImmutable;
use Illuminate\Support\Traits\Conditionable;
use Illuminate\Support\Traits\Dumpable;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Uid\Ulid;

use function checkdate;
use function count;
use function date_default_timezone_get;
use function gmdate;
use function is_array;
use function is_string;
use function preg_match;
use function spl_object_id;
use function strlen;
use function strncmp;
use function substr;

class Carbon extends BaseCarbon
{
    use Conditionable, Dumpable;

    /**
     * Native dates parsed from "Y-m-d H:i:s" strings in the default timezone, keyed by string.
     *
     * These are never handed out, so they always hold the parsed value.
     *
     * @var array<string, \DateTime>
     */
    private static array $databaseDates = [];

    /**
     * The default timezone the parsed database dates belong to.
     */
    private static ?string $databaseDatesTimezone = null;

    /**
     * {@inheritdoc}
     */
    public static function setTestNow(mixed $testNow = null): void
    {
        BaseCarbon::setTestNow($testNow);
        BaseCarbonImmutable::setTestNow($testNow);
    }

    /**
     * Determine whether formatting a valid UTC database date can leave Carbon's state unchanged.
     */
    public static function canSerializeDatabaseDates(): bool
    {
        return ! static::$createFromFormatFunction &&
            FactoryImmutable::getCurrentClock() === null &&
            ! static::hasTestNow() &&
            (($errors = static::getLastErrors()) === false ||
                (is_array($errors) && $errors['warning_count'] === 0 && $errors['error_count'] === 0)) &&
            DateTimeImmutable::getLastErrors() === false;
    }

    /**
     * Create an instance from a valid "Y-m-d H:i:s" string in the default timezone, exactly as
     * createFromFormat() would, or return null when Carbon has to handle the value itself.
     *
     * @internal
     */
    public static function createFromDatabaseFormat(string $value): ?static
    {
        if (static::class !== self::class ||
            strlen($value) !== 19 ||
            static::$createFromFormatFunction ||
            FactoryImmutable::getCurrentClock() !== null ||
            static::hasTestNow()) {
            return null;
        }

        // A value that was already parsed in this timezone is not parsed again, as long as no
        // parser error state is pending that parsing it would have cleared.
        if (isset(self::$databaseDates[$value]) &&
            self::$databaseDatesTimezone === date_default_timezone_get() &&
            DateTime::getLastErrors() === false) {
            $date = static::createFromInterface(self::$databaseDates[$value]);
        } elseif (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/', $value) &&
            checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            $date = static::createFromInterface($parsed = DateTime::createFromFormat('Y-m-d H:i:s', $value));

            if (self::$databaseDatesTimezone !== ($timezone = date_default_timezone_get()) ||
                count(self::$databaseDates) >= 256) {
                self::$databaseDates = [];
                self::$databaseDatesTimezone = $timezone;
            }

            self::$databaseDates[$value] = $parsed;
        } else {
            return null;
        }

        // Carbon hands back a clone of the parsed date, which records its own object ID.
        $date->constructedObjectId = spl_object_id($date);

        static::$lastErrors = DateTime::getLastErrors();

        return $date;
    }

    /**
     * {@inheritdoc}
     */
    public function toISOString(bool $keepOffset = false): ?string
    {
        // Years 1 to 9999 use the plain four digit layout, which the native formatter
        // can produce directly from the timestamp without cloning the instance.
        if (! $keepOffset && static::class === self::class) {
            $tail = parent::rawFormat('Y.u\Z');

            if (strlen($tail) === 12 && $tail[0] !== '-' && strncmp($tail, '0000', 4) !== 0) {
                return gmdate('Y-m-d\TH:i:s', parent::getTimestamp()).substr($tail, 4);
            }
        }

        return parent::toISOString($keepOffset);
    }

    /**
     * Create a Carbon instance from a given ordered UUID or ULID.
     */
    public static function createFromId(Uuid|Ulid|string $id): static
    {
        if (is_string($id)) {
            $id = Ulid::isValid($id) ? Ulid::fromString($id) : Uuid::fromString($id);
        }

        return static::createFromInterface($id->getDateTime());
    }

    /**
     * Get the current date / time plus a given amount of time.
     */
    public function plus(
        int $years = 0,
        int $months = 0,
        int $weeks = 0,
        int $days = 0,
        int $hours = 0,
        int $minutes = 0,
        int $seconds = 0,
        int $microseconds = 0,
        ?bool $overflow = null
    ): static {
        return $this->add('years', $years, $overflow)
            ->add('months', $months, $overflow)
            ->add("
                $weeks weeks $days days
                $hours hours $minutes minutes $seconds seconds $microseconds microseconds
            ");
    }

    /**
     * Get the current date / time minus a given amount of time.
     */
    public function minus(
        int $years = 0,
        int $months = 0,
        int $weeks = 0,
        int $days = 0,
        int $hours = 0,
        int $minutes = 0,
        int $seconds = 0,
        int $microseconds = 0,
        ?bool $overflow = null
    ): static {
        return $this->sub('years', $years, $overflow)
            ->sub('months', $months, $overflow)
            ->sub("
                $weeks weeks $days days
                $hours hours $minutes minutes $seconds seconds $microseconds microseconds
            ");
    }
}
