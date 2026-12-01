<?php

/**
 * Class SeverityLevelPool
 *
 * Manages and filters supported PHP error severity levels within Blunder.
 * Provides utilities to allow or exclude error types, define custom redirection
 * for removed severities, and calculate error masks for error handling setup.
 *
 * Supports validation, dynamic configuration, and compatibility with PSR-based
 * error handlers and logging mechanisms.
 *
 * @package    MaplePHP\Blunder
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder;

use Closure;
use InvalidArgumentException;
use MaplePHP\Blunder\Enums\BlunderErrorType;

final class SeverityLevelPool
{
    /** @var array<array-key, int> */
    private array $allowedSeverityTypes = [];

    /** @var array<array-key, int> */
    private array $removedSeverityTypes = [];

    /** @var list<array{pattern: string, levels: int}> */
    private array $silenceRules = [];

    private ?Closure $redirectCall = null;

    /**
     * Initialize a pool of severities to handle.
     *
     * @param array<array-key, int>|null $allowedSeverityTypes PHP error constants. Null selects all by default.
     * @return void
     * @throws InvalidArgumentException If a supplied value is not a supported PHP error constant.
     */
    public function __construct(?array $allowedSeverityTypes = null)
    {
        if ($allowedSeverityTypes === null) {
            $this->allowedSeverityTypes = BlunderErrorType::getAllErrorLevels();
        } else {
            $this->setSeverityLevels($allowedSeverityTypes);
        }
    }

    /**
     * Get the PHP constant name for a severity.
     *
     * @param int $level One PHP error constant, such as E_WARNING.
     * @param string|null $fallback Value to return for an unknown severity. Defaults to null.
     * @return string|null PHP constant name or the supplied fallback.
     */
    public static function getSeverityLevel(int $level, ?string $fallback = null): ?string
    {
        $error = BlunderErrorType::fromErrorLevel($level);
        return $error === BlunderErrorType::FALLBACK ? $fallback : $error->getErrorLevelKey();
    }

    /**
     * List the available severity selectors for this PHP version.
     *
     * @return array<int, string> Enum names keyed by PHP error constant, including E_ALL.
     */
    public static function listAll(): array
    {
        $list = BlunderErrorType::getAllErrorLevels(true);
        return array_flip($list);
    }

    /**
     * Replace the allowed severity list and remove any previous exclusions.
     *
     * @param array<array-key, int> $allowedSeverityTypes PHP error constants. E_ALL selects every supported level.
     * @return self The updated severity pool.
     * @throws InvalidArgumentException If a supplied value is not a supported PHP error constant.
     */
    public function setSeverityLevels(array $allowedSeverityTypes): self
    {
        $this->validate($allowedSeverityTypes);
        $allowedSeverityTypes = array_unique($allowedSeverityTypes, SORT_REGULAR);

        // Keep individual levels available so an exclusion can narrow an E_ALL selection.
        if (in_array(E_ALL, $allowedSeverityTypes, true)) {
            $index = 0;
            foreach (array_diff(BlunderErrorType::getAllErrorLevels(), $allowedSeverityTypes) as $level) {
                while (isset($allowedSeverityTypes[$index])) {
                    $index++;
                }
                $allowedSeverityTypes[$index] = $level;
            }
        }

        $this->allowedSeverityTypes = $allowedSeverityTypes;
        $this->removedSeverityTypes = [];
        return $this;
    }

    /**
     * Replace the allowed levels with a PHP error reporting mask.
     *
     * @param int $levels Bitwise combination of supported PHP error levels. E_ALL is the default and zero disables all levels.
     * @return self The updated severity pool. PHP's error_reporting() still applies when an error is dispatched.
     * @throws InvalidArgumentException If the mask contains unsupported bits.
     */
    public function strict(int $levels = E_ALL): self
    {
        if (($levels & ~E_ALL) !== 0) {
            throw new InvalidArgumentException('Severity selection requires a mask of supported PHP error levels.');
        }

        return $this->setSeverityLevels(array_filter(
            BlunderErrorType::getAllErrorLevels(),
            static fn (int $level): bool => ($levels & $level) === $level
        ));
    }

    /**
     * Set or clear the redirect for excluded severities.
     *
     * @param (Closure(int, string, string, int, array<array-key, mixed>): mixed)|null $call
     *     Receives the severity, message, file, line and context. Return true to suppress the diagnostic,
     *     false for PHP's native handler, null to use Blunder's current handler or a HandlerInterface to replace it.
     *     A null callback clears redirection and leaves excluded levels to PHP.
     * @return self The updated severity pool.
     */
    public function redirectTo(?Closure $call): self
    {
        $this->redirectCall = $call === null ? null : static function (
            int $errNo,
            string $errStr,
            string $errFile,
            int $errLine = 0,
            array $context = []
        ) use ($call): mixed {
            return $call($errNo, $errStr, $errFile, $errLine, $context);
        };
        return $this;
    }

    /**
     * Return the closure dispatching an excluded diagnostic to the configured callback.
     *
     * @return Closure|null The redirect closure, or null if no redirect is configured.
     */
    public function getRedirectCall(): ?Closure
    {
        return $this->redirectCall;
    }

    /**
     * Check if a severity was explicitly excluded from the allowed set.
     *
     * @param int $level PHP error constant to look up.
     * @return bool Whether the exclusion was recorded.
     */
    public function hasRemovedSeverity(int $level): bool
    {
        return $this->has($level, true) !== false;
    }

    /**
     * Exclude selected severities from the allowed list.
     *
     * @param array<array-key, int> $exclude PHP error constants to exclude. E_ALL excludes the entire allowed list.
     * @return self The updated severity pool.
     * @throws InvalidArgumentException If a supplied value is not a supported PHP error constant.
     */
    public function excludeSeverityLevels(array $exclude): self
    {
        $this->validate($exclude);
        foreach ($exclude as $severityLevel) {
            $this->deleteSeverityLevel($severityLevel);
        }
        return $this;
    }

    /**
     * Delete a severity level and record it for redirection.
     *
     * @param int $flag PHP error constant to remove. E_ALL removes the entire allowed list.
     * @return bool Whether the allowed list changed.
     */
    public function deleteSeverityLevel(int $flag): bool
    {
        if ($flag === E_ALL) {
            $allKey = $this->has(E_ALL);
            if ($allKey !== false) {
                unset($this->allowedSeverityTypes[$allKey]);
            }
            $changed = $this->allowedSeverityTypes !== [];
            $this->removedSeverityTypes += $this->allowedSeverityTypes;
            $this->allowedSeverityTypes = [];
            return $changed;
        }

        $key = $this->has($flag);
        if ($key === false) {
            return false;
        }

        $this->removedSeverityTypes[$key] = $flag;
        unset($this->allowedSeverityTypes[$key]);

        // The group selector would otherwise keep the excluded bit active in the mask.
        $allKey = $this->has(E_ALL);
        if ($allKey !== false) {
            unset($this->allowedSeverityTypes[$allKey]);
        }
        return true;
    }

    /**
     * Look up the original key of a severity in the allowed or excluded list.
     *
     * @param int $flag PHP error constant to look up.
     * @param bool $deleted Search the excluded list when true, or the allowed list by default.
     * @return false|int|string The original key, or false if the severity is absent from that list.
     */
    public function has(int $flag, bool $deleted = false): false|int|string
    {
        $type = $deleted ? $this->removedSeverityTypes : $this->allowedSeverityTypes;
        return array_search($flag, $type, true);
    }

    /**
     * Get the PHP handler mask, including excluded levels when redirection is configured.
     *
     * @return int Bitwise union of the levels to register with PHP.
     */
    public function getSeverityLevelMask(): int
    {
        $mask = 0;
        foreach ($this->listAllSupported() as $level) {
            $mask |= $level;
        }
        return $mask;
    }

    /**
     * List the levels registered with PHP, including excluded levels when there is a redirect.
     *
     * @return array<array-key, int> PHP error constants with their original list keys.
     */
    public function listAllSupported(): array
    {
        return $this->redirectCall === null
            ? $this->allowedSeverityTypes
            : $this->allowedSeverityTypes + $this->removedSeverityTypes;
    }

    /**
     * Check if PHP's native handling of this severity aborts execution.
     *
     * @param int $level One PHP error constant.
     * @return bool Whether the severity is fatal when PHP handles it.
     */
    final public function isLevelFatal(int $level): bool
    {
        return BlunderErrorType::isFatalLevel($level);
    }

    /**
     * Silence specific PHP severities reported from files matching a path glob.
     * PHP handles its native fatal error output independently.
     *
     * @param string $pattern Case-sensitive glob matched against the full file path. Use * to match across directories.
     * @param int $levels Nonzero bitmask of PHP error levels. Defaults to E_ALL.
     * @return self The updated severity pool.
     * @throws InvalidArgumentException If the glob is empty, contains a null byte or exceeds PHP's path length limit,
     *     or the mask is zero or contains unsupported bits.
     */
    public function silence(string $pattern, int $levels = E_ALL): self
    {
        if ($pattern === '' || str_contains($pattern, "\0") || strlen($pattern) >= PHP_MAXPATHLEN) {
            throw new InvalidArgumentException('A silence rule requires a nonempty glob within PHP\'s path length limit and without null bytes.');
        }
        if ($levels <= 0 || ($levels & ~E_ALL) !== 0) {
            throw new InvalidArgumentException('A silence rule requires a nonzero mask of supported PHP error levels.');
        }

        $this->silenceRules[] = ['pattern' => str_replace('\\', '/', $pattern), 'levels' => $levels];
        return $this;
    }

    /**
     * Check if the file and severity match a configured silence rule.
     *
     * @param string $file PHP's reported file path. Backslashes and slashes are equivalent separators.
     * @param int $level One PHP error constant from the diagnostic.
     * @return bool Whether at least one path rule includes the reported severity.
     */
    public function isSilenced(string $file, int $level): bool
    {
        // fnmatch raises another PHP warning for paths at or beyond this limit.
        if ($this->silenceRules === [] || $file === '' || str_contains($file, "\0") || strlen($file) >= PHP_MAXPATHLEN) {
            return false;
        }
        if ($level <= 0 || ($level & ($level - 1)) !== 0 || ($level & E_ALL) !== $level) {
            return false;
        }

        $path = str_replace('\\', '/', $file);
        foreach ($this->silenceRules as $rule) {
            if (($level & $rule['levels']) !== 0 && fnmatch($rule['pattern'], $path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate a list of individual severity selectors before changing the pool.
     *
     * @param array<array-key, mixed> $levels PHP error constants supplied by the caller.
     * @return void
     * @throws InvalidArgumentException If a value is not an integer PHP error constant or E_ALL.
     */
    private function validate(array $levels): void
    {
        $supported = BlunderErrorType::getAllErrorLevels();
        foreach ($levels as $level) {
            if (!in_array($level, $supported, true)) {
                throw new InvalidArgumentException('Severity lists accept only individual PHP error constants and E_ALL.');
            }
        }
    }
}
