<?php

namespace App\Domain\Workforce\Concerns;

use Illuminate\Support\Carbon;

/**
 * Business dates are separate values from timestamps (specification section 8). Models using this
 * trait keep the DATE columns named in their PLAIN_DATES constant as plain "YYYY-MM-DD" text — the
 * same value the demo seeder writes — so equality, range filters and unique (employee, date) keys
 * behave identically on SQLite and PostgreSQL. Reading still goes through the model's date cast.
 */
trait StoresPlainDates
{
    public function setAttribute($key, $value)
    {
        if ($value !== null && $value !== '' && in_array($key, static::PLAIN_DATES, true)) {
            $date = $value instanceof \DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value, 'UTC');
            $this->attributes[$key] = $date->toDateString();

            return $this;
        }

        return parent::setAttribute($key, $value);
    }
}
