<?php

/**
 * Enum BlunderErrorType
 *
 * Defines all supported PHP error types in a structured, strongly-typed way.
 * Each enum case maps to a PHP error constant, including its numeric value,
 * name (e.g. E_WARNING), and a user-friendly title.
 *
 * Provides utility methods for retrieving metadata, matching error codes to enum cases,
 * and listing all known error levels for use in severity filtering and error reporting.
 *
 * @package    MaplePHP\Blunder\Enums
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Enums;

enum BlunderErrorType
{
    case FALLBACK;
    case ERROR;
    case WARNING;
    case PARSE;
    case NOTICE;
    case CORE_ERROR;
    case CORE_WARNING;
    case COMPILE_ERROR;
    case COMPILE_WARNING;
    case USER_ERROR;
    case USER_WARNING;
    case USER_NOTICE;
    case RECOVERABLE_ERROR;
    case DEPRECATED;
    case USER_DEPRECATED;
    case STRICT;

    // PHP 8.4 deprecated E_STRICT and removed it from E_ALL.
    private const LEGACY_STRICT_LEVEL = 2048;

    /**
     * A single source of truth for constant value, constant name, and title.
     *
     * @var array<string, array{int, string, string}>
     */
    private const MAP = [
        'FALLBACK' => [0, 'E_USER_ERROR', 'Fallback error'],
        'ERROR' => [E_ERROR, 'E_ERROR', 'Fatal error'],
        'WARNING' => [E_WARNING, 'E_WARNING', 'Warning'],
        'PARSE' => [E_PARSE, 'E_PARSE', 'Parse error'],
        'NOTICE' => [E_NOTICE, 'E_NOTICE', 'Notice'],
        'CORE_ERROR' => [E_CORE_ERROR, 'E_CORE_ERROR', 'Core fatal error'],
        'CORE_WARNING' => [E_CORE_WARNING, 'E_CORE_WARNING', 'Core warning'],
        'COMPILE_ERROR' => [E_COMPILE_ERROR, 'E_COMPILE_ERROR', 'Compile-time fatal error'],
        'COMPILE_WARNING' => [E_COMPILE_WARNING, 'E_COMPILE_WARNING', 'Compile-time warning'],
        'USER_ERROR' => [E_USER_ERROR, 'E_USER_ERROR', 'User fatal error'],
        'USER_WARNING' => [E_USER_WARNING, 'E_USER_WARNING', 'User warning'],
        'USER_NOTICE' => [E_USER_NOTICE, 'E_USER_NOTICE', 'User notice'],
        'RECOVERABLE_ERROR' => [E_RECOVERABLE_ERROR, 'E_RECOVERABLE_ERROR', 'Recoverable fatal error'],
        'DEPRECATED' => [E_DEPRECATED, 'E_DEPRECATED', 'Deprecated notice'],
        'USER_DEPRECATED' => [E_USER_DEPRECATED, 'E_USER_DEPRECATED', 'User deprecated notice'],
        'E_ALL' => [E_ALL, 'E_ALL', 'All'],
        'STRICT' => [self::LEGACY_STRICT_LEVEL, 'E_STRICT', 'Strict standards'],
    ];


    /**
     * List the severities in this PHP version's E_ALL mask, plus E_ALL itself.
     *
     * @param bool $preserveKeys If true, key each value by its enum name or the E_ALL selector.
     * @return array<array-key, int> PHP error constants keyed by name or indexed from zero.
     * @psalm-return ($preserveKeys is true ? array<string, int> : list<int>)
     */
    public static function getAllErrorLevels(bool $preserveKeys = false): array
    {
        $levels = [];
        foreach (self::MAP as $name => [$level]) {
            if ($level !== 0 && ($level & E_ALL) === $level) {
                $levels[$name] = $level;
            }
        }

        return $preserveKeys ? $levels : array_values($levels);
    }

    /**
     * Get the PHP constant value associated with this error type.
     *
     * @return int The constant value corresponding to the enum case.
     */
    public function getErrorLevel(): int
    {
        return self::MAP[$this->name][0];
    }


    /**
     * Get the PHP constant key (name) associated with this error type.
     *
     * @return string The constant key corresponding to the enum case.
     */
    public function getErrorLevelKey(): string
    {
        return self::MAP[$this->name][1];
    }


    /**
     * Get the user-friendly title for this error type.
     * If the error type is `FALLBACK`, a custom fallback title is returned.
     *
     * @param string $fallback Custom fallback title used if the error type is `FALLBACK`. Defaults to 'Error'.
     * @return string The user-friendly title associated with this error type.
     */
    public function getErrorLevelTitle(string $fallback = 'Error'): string
    {
        return $this === self::FALLBACK ? $fallback : self::MAP[$this->name][2];
    }

    /**
     * Get the enum instance corresponding to the specified error number.
     *
     * If the error number does not match any predefined case, it returns the default fallback case.
     *
     * @param int $errno The error number to find the corresponding enum case for.
     * @return self The matching enum case, or the fallback case if no match is found.
     */
    public static function fromErrorLevel(int $errno): self
    {
        if (($errno & E_ALL) !== $errno) {
            return self::FALLBACK;
        }
        foreach (self::cases() as $case) {
            if ($case->getErrorLevel() === $errno) {
                return $case;
            }
        }
        return self::FALLBACK;
    }

    /**
     * Check if PHP's native handling of this severity aborts execution.
     *
     * @param int $level One PHP error constant, as reported by an error handler or error_get_last().
     * @return bool Whether the severity is fatal when PHP handles it.
     */
    public static function isFatalLevel(int $level): bool
    {
        return in_array($level, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
    }
}
