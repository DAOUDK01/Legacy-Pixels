<?php

namespace Database\Seeders;

use Ramsey\Uuid\Uuid;

/**
 * Deterministic identifiers for the demo dataset, so tests and documentation can refer to records by
 * a readable key: Demo::id('tsk-home'), Demo::emp('ali'), Demo::usr('zara').
 */
final class Demo
{
    public const ORG = 'org-legacy-pixels';

    /** Persona keys available for development sign-in (see README). */
    public const PERSONAS = ['ayesha', 'bilal', 'sana', 'omar', 'hamza', 'zara', 'ali', 'fatima', 'usman', 'hira', 'kamran', 'nadia'];

    public static function id(string $key): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'https://legacypixels.test/demo/'.$key)->toString();
    }

    public static function org(): string
    {
        return self::id(self::ORG);
    }

    public static function emp(string $persona): string
    {
        return self::id('emp-'.$persona);
    }

    public static function usr(string $persona): string
    {
        return self::id('usr-'.$persona);
    }
}
