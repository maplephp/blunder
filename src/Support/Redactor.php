<?php

namespace MaplePHP\Blunder\Support;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use stdClass;
use Throwable;

/**
 * Prepare bounded diagnostic context while hiding credentials and copies of their values.
 */
final class Redactor
{
    private const HIDDEN = '[redacted]';
    private const TRUNCATED = '[truncated]';
    private const MAX_DEPTH = 6;
    private const MAX_ENTRIES = 160;
    private const MAX_SECRETS = 128;
    private const MAX_TEXT_BYTES = 8192;
    private const MAX_KEY_BYTES = 256;

    /** @var list<string> */
    private array $patterns = [];

    /**
     * Include optional application-specific redaction rules.
     *
     * @param array<array-key, mixed> $patterns Case-insensitive key names or shell globs, in addition to default rules.
     * @return void
     * @throws InvalidArgumentException If a pattern is empty, oversized or contains a null byte.
     */
    public function __construct(array $patterns = [])
    {
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || $pattern === '' || strlen($pattern) > self::MAX_KEY_BYTES || str_contains($pattern, "\0")) {
                throw new InvalidArgumentException('A redaction pattern must be a nonempty key or glob of up to 256 bytes.');
            }
            $this->patterns[] = strtolower($pattern);
        }
    }

    /**
     * Read and sanitize the context shown by the HTML handler.
     *
     * @param ServerRequestInterface $request Current PSR-7 request.
     * @param mixed $session Array of session values, or any unavailable/non-array session representation.
     * @param array<array-key, mixed> $environment Explicitly populated environment values.
     * @param array<array-key, mixed> $context Additional diagnostic fields.
     * @param array<string, string> $processEnvironment Additional environment values for credential detection only.
     * @param list<array{name: string, rows: array<array-key, mixed>}> $tables Additional diagnostic tables.
     * @return array{
     *     sections: array<string, array<array-key, mixed>>,
     *     tables: list<array{name: string, rows: array<array-key, mixed>}>,
     *     scrub: Closure(string): string
     * }
     *     Display sections and a function that removes the same secrets from diagnostic text.
     */
    public function prepareRequest(
        ServerRequestInterface $request,
        mixed $session = [],
        array $environment = [],
        array $context = [],
        array $processEnvironment = [],
        array $tables = []
    ): array {
        $uri = $request->getUri();
        $sections = [
            'URI/GET Request' => [
                'Method' => $request->getMethod(),
                'URI' => (string) $uri,
                'SSL' => $uri->getScheme() === 'https',
                'Port' => $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80),
                'Query' => $uri->getQuery(),
                'Parameters' => $request->getQueryParams(),
            ],
            'POST Request' => $this->bodyFields($request->getParsedBody()),
            'FILE Request' => $request->getUploadedFiles(),
            'HEADERS' => $request->getHeaders(),
            'COOKIE' => $request->getCookieParams(),
            'SESSION' => is_array($session) ? $session : [],
            'SERVER' => $request->getServerParams(),
            'ENVIRONMENT' => $environment,
            'Context' => $context,
        ];

        $secrets = [];
        $complete = true;
        foreach (explode(':', $uri->getUserInfo(), 2) as $credential) {
            $this->remember(rawurldecode($credential), $secrets, $complete);
        }

        // Scan credentials before formatting any section because the server can duplicate request values.
        $remaining = self::MAX_ENTRIES;
        $this->collect($processEnvironment, '', false, 0, $remaining, $secrets, $complete);
        foreach ($sections as $section => $fields) {
            $remaining = self::MAX_ENTRIES;
            $this->collect($fields, '', $section === 'COOKIE', 0, $remaining, $secrets, $complete);
        }
        foreach ($tables as $table) {
            $remaining = self::MAX_ENTRIES;
            $this->collect($table['rows'], $table['name'], false, 0, $remaining, $secrets, $complete);
        }
        if (!$complete) {
            return [
                'sections' => ['Context' => ['Details' => '[omitted because the request exceeded diagnostic limits]']],
                'tables' => [],
                'scrub' => static fn (string $value): string => $value === '' ? '' : self::HIDDEN,
            ];
        }
        $replacements = [];
        foreach ($secrets as $secret) {
            foreach ([$secret, rawurlencode($secret), urlencode($secret)] as $spelling) {
                $replacements[$spelling] = self::HIDDEN;
            }
        }

        foreach ($sections as $section => $fields) {
            $remaining = self::MAX_ENTRIES;
            $sections[$section] = $this->sanitizeMap($fields, $section === 'COOKIE', 0, $remaining, $secrets, $replacements);
        }
        foreach ($tables as &$table) {
            $remaining = self::MAX_ENTRIES;
            $table['rows'] = $this->sanitizeMap(
                $table['rows'],
                $this->isSensitive($table['name']),
                0,
                $remaining,
                $secrets,
                $replacements
            );
            $table['name'] = $this->scrub($table['name'], $secrets, $replacements);
        }
        unset($table);

        return [
            'sections' => $sections,
            'tables' => $tables,
            'scrub' => fn (string $value): string => $this->scrub($value, $secrets, $replacements),
        ];
    }

    /**
     * Treat plain decoded objects as data and leave other request objects opaque.
     *
     * @param mixed $body Parsed request body.
     * @return array<array-key, mixed> Field map or a single Body value for an opaque object.
     */
    private function bodyFields(mixed $body): array
    {
        return match (true) {
            is_array($body) => $body,
            $body instanceof stdClass => get_object_vars($body),
            $body === null => [],
            default => ['Body' => $body],
        };
    }

    /**
     * Inspect nested values and raw URI/query fields for credentials.
     *
     * @param mixed $value Field or nested field map.
     * @param string $key Original field key.
     * @param bool $hidden Whether the section or a parent key is sensitive.
     * @param int $depth Current nesting depth.
     * @param int $remaining Remaining entries in the section.
     * @param array<array-key, string> $secrets Raw credential values keyed by their text.
     * @param bool $complete Whether the whole request remains within the diagnostic limits.
     * @return void
     */
    private function collect(
        mixed $value,
        string $key,
        bool $hidden,
        int $depth,
        int &$remaining,
        array &$secrets,
        bool &$complete
    ): void {
        if (!$complete) {
            return;
        }
        if ($depth > self::MAX_DEPTH || $remaining-- <= 0) {
            $complete = false;
            return;
        }
        $hidden = $hidden || $this->isSensitive($key);
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $name => $child) {
                $this->collect($child, is_int($name) ? $key : $name, $hidden, $depth + 1, $remaining, $secrets, $complete);
                if (!$complete) {
                    break;
                }
            }
            return;
        }
        if (!is_scalar($value)) {
            return;
        }
        $text = (string) $value;
        $uri = $this->isUriKey($key, $text);
        $query = $this->isQueryKey($key);
        if (($hidden || $uri || $query) && strlen($text) > self::MAX_TEXT_BYTES) {
            $complete = false;
            return;
        }
        if ($hidden) {
            $this->remember($text, $secrets, $complete);
            if (preg_match('/^(basic|bearer)\s+(\S+)/i', $text, $match) === 1) {
                $this->remember($match[2], $secrets, $complete);
                $decoded = strtolower($match[1]) === 'basic' ? base64_decode($match[2], true) : false;
                if ($decoded !== false) {
                    $this->remember($decoded, $secrets, $complete);
                    foreach (explode(':', $decoded, 2) as $credential) {
                        $this->remember($credential, $secrets, $complete);
                    }
                }
            }
            if (str_contains(strtolower($key), 'cookie')) {
                foreach (explode(';', $text) as $part) {
                    $this->remember(rawurldecode(trim(explode('=', $part, 2)[1] ?? '')), $secrets, $complete);
                    if (!$complete) {
                        return;
                    }
                }
            }
        }
        if ($uri) {
            [$text, $credentials] = $this->splitUri($text);
            foreach (explode(':', $credentials, 2) as $credential) {
                $this->remember(rawurldecode($credential), $secrets, $complete);
            }
            $text = explode('#', explode('?', $text, 2)[1] ?? '', 2)[0];
        } elseif (!$query) {
            return;
        }

        $pairs = $this->queryPairs($text);
        if (count($pairs) > self::MAX_ENTRIES) {
            $complete = false;
            return;
        }
        foreach ($pairs as $pair) {
            if ($this->isSensitive(rawurldecode($pair[0]))) {
                $this->remember(urldecode($pair[1]), $secrets, $complete);
                $this->remember($pair[1], $secrets, $complete);
            }
        }
    }

    /**
     * Record a bounded credential for duplicate-value redaction.
     *
     * @param string $value Sensitive value.
     * @param array<array-key, string> $secrets Current credential set.
     * @param bool $complete Whether all credentials can still be checked.
     * @return void
     */
    private function remember(string $value, array &$secrets, bool &$complete): void
    {
        if ($value === '' || isset($secrets[$value])) {
            return;
        }
        if (strlen($value) > self::MAX_TEXT_BYTES || count($secrets) >= self::MAX_SECRETS) {
            $complete = false;
            return;
        }
        $secrets[$value] = $value;
    }

    /**
     * Sanitize a bounded field map while retaining readable, non-sensitive values.
     *
     * @param array<array-key, mixed> $fields Original fields.
     * @param bool $allSensitive Whether to hide every value in this map.
     * @param int $depth Current nesting depth.
     * @param int $remaining Remaining entries in the section.
     * @param array<array-key, string> $secrets Exact credential values.
     * @param array<array-key, string> $replacements Replacements for embedded credentials and their encoded spellings.
     * @param string $parentKey Field name retained for numeric entries, such as a PSR-7 header's value list.
     * @return array<array-key, mixed> A bounded map of safe scalar values and nested maps.
     */
    private function sanitizeMap(
        array $fields,
        bool $allSensitive,
        int $depth,
        int &$remaining,
        array $secrets,
        array $replacements,
        string $parentKey = ''
    ): array {
        $result = [];
        foreach ($fields as $key => $value) {
            if ($remaining-- <= 0) {
                $result[] = self::TRUNCATED;
                break;
            }
            $name = $this->scrub((string) $key, $secrets, $replacements);
            $field = is_int($key) ? $parentKey : $key;
            $result[$name] = $allSensitive || $this->isSensitive($field)
                ? self::HIDDEN
                : $this->sanitize($value, $field, $depth, $remaining, $secrets, $replacements);
        }
        return $result;
    }

    /**
     * Sanitize a value without calling serialization or conversion methods on arbitrary objects.
     *
     * @param mixed $value Original field value.
     * @param string $key Original field name, used to identify URI and query data.
     * @param int $depth Current nesting depth.
     * @param int $remaining Remaining entries in the section.
     * @param array<array-key, string> $secrets Exact credential values.
     * @param array<array-key, string> $replacements Replacements for embedded credentials.
     * @return mixed Scalar or bounded array safe to format.
     */
    private function sanitize(
        mixed $value,
        string $key,
        int $depth,
        int &$remaining,
        array $secrets,
        array $replacements
    ): mixed {
        if ($value instanceof UploadedFileInterface) {
            try {
                $name = $value->getClientFilename();
                $value = [
                    'name' => $name === null ? null : basename(str_replace('\\', '/', $name)),
                    'mediaType' => $value->getClientMediaType(),
                    'size' => $value->getSize(),
                    'error' => $value->getError(),
                ];
            } catch (Throwable) {
                return '[upload metadata unavailable]';
            }
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            return $depth >= self::MAX_DEPTH
                ? self::TRUNCATED
                : $this->sanitizeMap($value, false, $depth + 1, $remaining, $secrets, $replacements, $key);
        }
        if (is_string($value)) {
            if ($this->isUriKey($key, $value)) {
                [$uri] = $this->splitUri($value);
                $uriParts = explode('#', $uri, 2);
                $fragment = $uriParts[1] ?? null;
                $target = explode('?', $uriParts[0], 2);
                $query = $target[1] ?? null;
                $location = $target[0];
                $uri = $this->scrub($location, $secrets, $replacements)
                    . ($query === null ? '' : '?' . $this->sanitizeQuery($query, $secrets, $replacements))
                    . ($fragment === null ? '' : '#' . $this->scrub($fragment, $secrets, $replacements));
                return strlen($uri) > self::MAX_TEXT_BYTES ? self::TRUNCATED : $uri;
            }
            if ($this->isQueryKey($key)) {
                return $this->sanitizeQuery($value, $secrets, $replacements);
            }
            return $this->scrub($value, $secrets, $replacements);
        }
        if ($value === null || is_scalar($value)) {
            return isset($secrets[(string) $value]) ? self::HIDDEN : $value;
        }

        return '[' . get_debug_type($value) . ']';
    }

    /**
     * Check default and configured case-insensitive redaction rules for each path component.
     *
     * @param string $key Original context key or decoded query parameter name.
     * @return bool Whether to redact this value and its descendants.
     */
    private function isSensitive(string $key): bool
    {
        if (strlen($key) > self::MAX_KEY_BYTES || str_contains($key, "\0")) {
            return true;
        }
        $key = strtolower($key);
        $parts = preg_split('/[\[\]]+/', $key, flags: PREG_SPLIT_NO_EMPTY);
        foreach ([$key, ...($parts === false ? [] : $parts)] as $part) {
            $compact = str_replace(['-', '_', '.', ' '], '', $part);
            if (preg_match('/password|passwd|passphrase|authorization|cookie|secret|token|credential|privatekey|apikey|accesskey|signingkey|sessionid|sessid|csrf|xsrf/', $compact) === 1
                || preg_match('/(?:^|[-_])(?:key|pin|otp)(?:$|[-_])/', $part) === 1
                || in_array($compact, ['auth', 'proxyauthenticate', 'wwwauthenticate', 'phpauthuser', 'phpauthpw', 'phpauthdigest', 'jwt'], true)) {
                return true;
            }
            foreach ($this->patterns as $pattern) {
                if (fnmatch($pattern, $part)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Identify labels typically holding a raw or duplicated URI.
     *
     * @param string $key Context field name.
     * @param string $value Field value, which can also identify an absolute or network-path URI.
     * @return bool Whether to parse the value as a URI.
     */
    private function isUriKey(string $key, string $value): bool
    {
        return preg_match('/(?:^|[_-])(?:uri|url|referer|referrer)$/i', $key) === 1
            || preg_match('~^(?:[a-z][a-z0-9+.-]*:)?//~i', $value) === 1;
    }

    /**
     * Identify labels typically holding a raw or duplicated query string.
     *
     * @param string $key Context field name.
     * @return bool Whether to split the value into query fields.
     */
    private function isQueryKey(string $key): bool
    {
        return preg_match('/(?:^|[_-])query(?:[_-]?string)?$/i', $key) === 1;
    }

    /**
     * Remove user information from a URI before using the remaining portion.
     *
     * @param string $uri Raw or stringified URI.
     * @return array{string, string} URI without credentials and the original user information.
     */
    private function splitUri(string $uri): array
    {
        if (strlen($uri) > self::MAX_TEXT_BYTES) {
            return [self::TRUNCATED, ''];
        }
        if (preg_match('~^((?:[a-z][a-z0-9+.-]*:)?//)([^/?#]*)@~i', $uri, $matches) === 1) {
            return [$matches[1] . substr($uri, strlen($matches[0])), $matches[2]];
        }
        return [$uri, ''];
    }

    /**
     * Parse raw query pairs without dropping repeated or bracketed keys.
     *
     * @param string $query Raw URI query.
     * @return list<array{string, string, bool}> Encoded names, values, and whether an equals sign was present.
     */
    private function queryPairs(string $query): array
    {
        if ($query === '' || strlen($query) > self::MAX_TEXT_BYTES) {
            return [];
        }
        $parts = preg_split('/[&;]/', $query, self::MAX_ENTRIES + 1) ?: [];
        $pairs = [];
        foreach ($parts as $part) {
            $entry = explode('=', $part, 2);
            $pairs[] = [$entry[0], $entry[1] ?? '', isset($entry[1])];
        }
        return $pairs;
    }

    /**
     * Preserve visible query fields while redacting sensitive values.
     *
     * @param string $query Raw URI query.
     * @param array<array-key, string> $secrets Exact credential values.
     * @param array<array-key, string> $replacements Replacements for embedded credentials.
     * @return string Bounded query display string.
     */
    private function sanitizeQuery(string $query, array $secrets, array $replacements): string
    {
        if (strlen($query) > self::MAX_TEXT_BYTES) {
            return self::TRUNCATED;
        }
        $parts = [];
        foreach ($this->queryPairs($query) as [$key, $value, $hasValue]) {
            $hidden = $this->isSensitive(rawurldecode($key));
            $key = $this->scrub($key, $secrets, $replacements);
            $parts[] = $hasValue ? $key . '=' . ($hidden ? self::HIDDEN : $this->scrub($value, $secrets, $replacements)) : $key;
        }
        $display = implode('&', $parts);
        return strlen($display) > self::MAX_TEXT_BYTES ? self::TRUNCATED : $display;
    }

    /**
     * Remove duplicated credentials and limit displayed text.
     *
     * @param string $value Text to check.
     * @param array<array-key, string> $secrets Exact credential values.
     * @param array<array-key, string> $replacements Replacements for embedded credentials.
     * @return string Scrubbed text or an omission marker.
     */
    private function scrub(string $value, array $secrets, array $replacements): string
    {
        if (strlen($value) > self::MAX_TEXT_BYTES) {
            return self::TRUNCATED;
        }
        if (isset($secrets[$value])) {
            return self::HIDDEN;
        }
        $scrubbed = strtr($value, $replacements);
        if (strlen($scrubbed) > self::MAX_TEXT_BYTES) {
            return self::TRUNCATED;
        }
        $encoded = $scrubbed;
        for ($round = 0; $round < 2; $round++) {
            $decoded = rawurldecode($encoded);
            if ($decoded === $encoded) {
                break;
            }
            if (strtr($decoded, $replacements) !== $decoded) {
                return self::HIDDEN;
            }
            $encoded = $decoded;
        }
        return $scrubbed;
    }
}
