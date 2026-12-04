<?php

namespace App\Domain\People;

/**
 * Logins created directly by an administrator (the alternative to invitation links): the
 * administrator chooses or generates the password and hands it to the employee, who is asked to
 * change it after signing in.
 */
final class Accounts
{
    /** No 0/o, 1/l/i: easy to read aloud or copy by hand. */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public const MIN_PASSWORD = 12;

    /** A readable random password such as "k7mq-x3fbr-p9wte" (14 random characters, about 69 bits). */
    public static function generatePassword(): string
    {
        $groups = [];
        foreach ([4, 5, 5] as $length) {
            $group = '';
            for ($i = 0; $i < $length; $i++) {
                $group .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $groups[] = $group;
        }

        return implode('-', $groups);
    }

    /** Where the employee signs in with the email and password they were given. */
    public static function signInUrl(): string
    {
        return rtrim((string) config('portal.portal_url'), '/').'/login/';
    }
}
