<?php

/**
 * Negotiates a supported error representation from an HTTP Accept field.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

/** @internal */
final class AcceptNegotiator
{
    private const TOKEN = '[!#$%&\'*+.^_\x60|~0-9A-Za-z-]+';
    private const JSON_API = 'application/vnd.api+json';
    private const MEDIA_TYPES = [
        'text/html',
        'application/json',
        self::JSON_API,
        'application/xml',
        'text/plain',
    ];

    /**
     * Choose the best available media type using quality, specificity, and client order.
     * @param string|null $accept Combined Accept field, or null when the field is absent.
     * @return string|null Selected media type, or null when the field accepts none of the available types.
     */
    public static function select(?string $accept): ?string
    {
        if ($accept === null) {
            return self::MEDIA_TYPES[0];
        }

        $ranges = [];
        foreach (self::split($accept, ',') as $order => $value) {
            $range = self::parse($value);
            if ($range !== null) {
                $ranges[$order] = $range;
            }
        }

        $selectedType = null;
        $bestRank = null;
        foreach (self::MEDIA_TYPES as $mediaType) {
            $rank = self::rank($mediaType, $ranges);
            if ($rank !== null && ($bestRank === null || $rank > $bestRank)) {
                $selectedType = $mediaType;
                $bestRank = $rank;
            }
        }

        return $selectedType;
    }

    /**
     * Split a field where delimiters inside quoted parameter values are part of the value.
     * @param string $value Field or media range to split.
     * @param string $delimiter Single-character separator.
     * @return list<string> Parts in their original order.
     */
    private static function split(string $value, string $delimiter): array
    {
        $parts = [];
        $quoted = false;
        $start = 0;
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];
            if ($quoted && $character === '\\') {
                $index++;
            } elseif ($character === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && $character === $delimiter) {
                $parts[] = substr($value, $start, $index - $start);
                $start = $index + 1;
            }
        }
        $parts[] = substr($value, $start);
        return $parts;
    }

    /**
     * Read a media range and its parameters, treating malformed members as unusable.
     * @param string $value One member of the Accept field.
     * @return array{type: string, subtype: string, quality: int, parameters: array<string, string>}|null
     *     Media range and quality measured in thousandths, or null if the member is invalid.
     */
    private static function parse(string $value): ?array
    {
        $parts = self::split($value, ';');
        $mediaRange = strtolower(trim($parts[0], " \t"));
        $token = self::TOKEN;
        if (preg_match("@\A($token)/($token)\z@", $mediaRange, $matches) !== 1) {
            return null;
        }
        [, $type, $subtype] = $matches;
        if ($type === '*' && $subtype !== '*') {
            return null;
        }

        $parameters = [];
        $quality = null;
        foreach (array_slice($parts, 1) as $part) {
            $part = trim($part, " \t");
            if ($part === '') {
                continue;
            }
            if (preg_match("@\A($token)=(.*)\z@s", $part, $matches) !== 1) {
                return null;
            }

            $name = strtolower($matches[1]);
            $parameter = $matches[2];
            if ($name === 'q') {
                if ($quality !== null || preg_match('/\A(?:0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)\z/', $parameter) !== 1) {
                    return null;
                }
                $quality = str_starts_with($parameter, '1') ? 1000 : (int) str_pad(substr($parameter, 2), 3, '0');
                continue;
            }

            $parameter = self::parseParameter($parameter);
            if ($parameter === null || isset($parameters[$name])) {
                return null;
            }
            $parameters[$name] = $parameter;
        }

        return ['type' => $type, 'subtype' => $subtype, 'quality' => $quality ?? 1000, 'parameters' => $parameters];
    }

    /**
     * Read a token or a quoted HTTP parameter value.
     * @param string $value Raw parameter value.
     * @return string|null Unquoted value with quoted pairs resolved, or null if the syntax is invalid.
     */
    private static function parseParameter(string $value): ?string
    {
        if (preg_match('@\A' . self::TOKEN . '\z@', $value) === 1) {
            return $value;
        }
        if (preg_match('/\A"(?:[\t\x20-\x21\x23-\x5b\x5d-\x7e\x80-\xff]|\\\\[\t\x20-\x7e\x80-\xff])*"\z/', $value) !== 1) {
            return null;
        }
        return preg_replace('/\\\\(.)/s', '$1', substr($value, 1, -1));
    }

    /**
     * Find the controlling media range and rank an offered representation.
     * @param string $mediaType One supported representation.
     * @param array<int, array{type: string, subtype: string, quality: int, parameters: array<string, string>}> $ranges
     *     Valid ranges indexed by their position in the Accept field.
     * @return array{int, int, int, int}|null Quality, specificity, matched parameter count, and reverse client order.
     *     Null means this representation is unacceptable.
     */
    private static function rank(string $mediaType, array $ranges): ?array
    {
        $bestPrecedence = null;
        $quality = 0;
        foreach ($ranges as $order => $range) {
            $typePrefix = $range['type'] . '/';
            $specificity = match (true) {
                $range['type'] === '*' => 0,
                $range['subtype'] === '*' && str_starts_with($mediaType, $typePrefix) => 1,
                $mediaType === $typePrefix . $range['subtype'] => 2,
                default => null,
            };
            if ($specificity === null) {
                continue;
            }
            $parameterCount = self::matchParameters($mediaType, $range['parameters']);
            if ($parameterCount === null) {
                continue;
            }

            // A specific q=0 controls the representation even if a wildcard has a positive weight.
            $precedence = [$specificity, $parameterCount, -$order];
            if ($bestPrecedence === null || $precedence > $bestPrecedence) {
                $bestPrecedence = $precedence;
                $quality = $range['quality'];
            }
        }

        return $quality === 0 || $bestPrecedence === null ? null : [$quality, ...$bestPrecedence];
    }

    /**
     * Compare requested parameters with those applied to a representation.
     * @param string $mediaType Available representation.
     * @param array<string, string> $parameters Media range parameters excluding the quality weight.
     * @return int|null Number of matched parameters, or null if the representation cannot satisfy the range.
     */
    private static function matchParameters(string $mediaType, array $parameters): ?int
    {
        if ($mediaType === self::JSON_API) {
            // JSON:API allows unknown profiles to be ignored. This renderer applies no extensions.
            unset($parameters['profile']);
            return $parameters === [] ? 0 : null;
        }
        if ($parameters === []) {
            return 0;
        }

        return count($parameters) === 1 && strtolower($parameters['charset'] ?? '') === 'utf-8' ? 1 : null;
    }
}
