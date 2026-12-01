<?php

/**
 * Selects Blunder's automatic error handler for the current SAPI and request.
 *
 * @package    MaplePHP\Blunder\Support
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Support;

use MaplePHP\Blunder\Handlers\CliHandler;
use MaplePHP\Blunder\Handlers\HtmlHandler;
use MaplePHP\Blunder\Handlers\JsonHandler;
use MaplePHP\Blunder\Handlers\NotAcceptableHandler;
use MaplePHP\Blunder\Handlers\PlainTextHandler;
use MaplePHP\Blunder\Handlers\XmlHandler;
use MaplePHP\Blunder\Interfaces\AbstractHandlerInterface;
use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Http\ServerRequest;
use Psr\Http\Message\ResponseInterface;

/** @internal */
final class HandlerFactory
{
    /**
     * Select a terminal handler or negotiate an HTTP handler for the PSR-7 request.
     * @param HttpMessagingInterface|null $http HTTP context, or null to read the current request.
     * @return AbstractHandlerInterface Selected handler, including an empty HTTP 406 handler when no type matches.
     */
    public static function create(?HttpMessagingInterface $http): AbstractHandlerInterface
    {
        if (!self::isWeb()) {
            return new CliHandler();
        }

        return match (AcceptNegotiator::select(self::accept($http))) {
            'text/html' => new HtmlHandler(),
            'application/json' => new JsonHandler(),
            'application/vnd.api+json' => (new JsonHandler())->useJsonApi(),
            'application/xml' => new XmlHandler(),
            'text/plain' => new PlainTextHandler(),
            default => new NotAcceptableHandler(),
        };
    }

    /**
     * Check whether automatic handling should use HTTP negotiation.
     * @return bool False for CLI and phpdbg, true for web SAPIs including cli-server and CGI/FPM.
     */
    public static function isWeb(): bool
    {
        return PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg';
    }

    /**
     * Read the actual Accept field without flattening quoted parameters or repeated field lines.
     * @param HttpMessagingInterface|null $http HTTP context, or null to read the current request environment.
     * @return string|null Joined Accept field values, or null when the field is absent.
     */
    private static function accept(?HttpMessagingInterface $http): ?string
    {
        if ($http === null) {
            $accept = $_SERVER['HTTP_ACCEPT'] ?? null;
            return is_string($accept) ? $accept : null;
        }

        $request = $http->request();
        $fields = $request->getHeader('Accept');
        if ($request instanceof ServerRequest) {
            $original = $request->getServerParams()['HTTP_ACCEPT'] ?? null;
            // MaplePHP Http through 2.2.1 splits incoming header strings at semicolons on import.
            if (is_string($original) && $fields === array_map('trim', explode(';', $original))) {
                return $original;
            }
        }

        return $fields === [] ? null : implode(',', $fields);
    }

    /**
     * Add Accept to Vary while retaining the configured fields and wildcard.
     * @param ResponseInterface $response Prepared HTTP response to vary by Accept.
     * @return ResponseInterface Response with the existing Vary or one that includes Accept.
     */
    public static function varyByAccept(ResponseInterface $response): ResponseInterface
    {
        $values = $response->getHeader('Vary');
        foreach (explode(',', implode(',', $values)) as $field) {
            $field = strtolower(trim($field));
            if ($field === 'accept' || $field === '*') {
                return $response;
            }
        }

        // Supply all values because MaplePHP Http through 2.2.1 replaces fields in withAddedHeader().
        return $response->withHeader('Vary', [...$values, 'Accept']);
    }
}
