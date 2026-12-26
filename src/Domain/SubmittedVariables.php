<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

final class SubmittedVariables
{
    /** Far more than any real egg has. It only stops abuse. */
    public const int MAX_ROWS = 1000;

    /**
     * A row without a value is a locked field the form did not submit, so the egg default applies.
     *
     * @return array<string, mixed>
     */
    public static function fromRepeater(mixed $rows): array
    {
        if ($rows === null) {
            return [];
        }

        if (!is_array($rows)) {
            throw new InvalidEnvironmentException();
        }

        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidEnvironmentException();
        }

        $submitted = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidEnvironmentException();
            }

            $name = $row['env_variable'] ?? null;

            // The panel's own rule for a variable name: alphaDash, which includes letters outside ASCII, with 1 to 255 characters.
            if (!is_string($name) || preg_match('/\A[\pL\pM\pN_-]{1,255}\z/u', $name) !== 1) {
                continue;
            }

            if (!array_key_exists('variable_value', $row)) {
                continue;
            }

            $submitted[$name] = $row['variable_value'];
        }

        return $submitted;
    }
}
