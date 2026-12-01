<?php

/**
 * Class HtmlHandler
 *
 * Handles exceptions by rendering a detailed, styled HTML error page with
 * trace navigation, code previews, and HTTP request context for debugging.
 *
 * Utilizes templates, assets, and PSR-7 HTTP message interfaces to output
 * readable and informative error documents for use in development mode.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use ErrorException;
use InvalidArgumentException;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Support\Redactor;
use MaplePHP\Blunder\Templates\HtmlHelperTrait;
use Psr\Http\Message\ResponseInterface;

final class HtmlHandler extends AbstractHandler implements HandlerInterface
{
    use HtmlHelperTrait;

    public const CSS_FILE = 'main.css';
    public const JS_FILE = 'main.js';

    private ?Redactor $redactor = null;

    /** @var array<array-key, mixed> */
    private array $context = [];

    private ?string $configuredNonce = null;
    private ?string $responseNonce = null;

    /**
     * Add application-specific key and glob rules to the default redaction rules.
     *
     * @param list<string> $patterns Extra case-insensitive field names or shell globs.
     * @return self The handler with the updated redaction rules.
     * @throws InvalidArgumentException If a rule is empty, oversized or contains a null byte.
     */
    public function setRedactionPatterns(array $patterns): self
    {
        $this->redactor = new Redactor($patterns);
        return $this;
    }

    /**
     * Supply additional fields for the diagnostic context.
     *
     * @param array<array-key, mixed> $fields Custom fields subject to the same bounds and redaction as request data.
     * @return self The handler with the updated context.
     */
    public function setContext(array $fields): self
    {
        $this->context = $fields;
        return $this;
    }

    /**
     * Use the nonce already selected for the host's Content-Security-Policy.
     *
     * @param string $nonce Nonempty base64 or base64url nonce, without the nonce- prefix.
     * @return self The handler with the configured nonce.
     * @throws InvalidArgumentException If the nonce is invalid or longer than 128 bytes.
     */
    public function setCspNonce(string $nonce): self
    {
        if (strlen($nonce) > 128 || preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/D', $nonce) !== 1) {
            throw new InvalidArgumentException('Use a base64 or base64url CSP nonce of up to 128 bytes.');
        }
        $this->configuredNonce = $nonce;
        return $this;
    }

    /**
     * Format the HTML document without emitting it.
     *
     * @param ExceptionItem $exception Error data to display.
     * @return string The error document.
     * @throws ErrorException If an asset cannot be rendered.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        $nonce = $this->configuredNonce ?? base64_encode(random_bytes(18));
        $document = $this->document($exception, $nonce);
        $this->responseNonce = $nonce;
        return $document;
    }

    /**
     * Attach a content policy matching the rendered assets when the host has not supplied one.
     *
     * @param ResponseInterface $response Prepared error response with the HTML body.
     * @return ResponseInterface Response with the existing policy or a new restrictive content policy.
     */
    #[\Override]
    protected function prepareResponse(ResponseInterface $response): ResponseInterface
    {
        $nonce = $this->responseNonce;
        $this->responseNonce = null;
        if ($nonce === null || $response->hasHeader('Content-Security-Policy')) {
            return $response;
        }

        foreach (headers_list() as $header) {
            if (str_starts_with(strtolower($header), 'content-security-policy:')) {
                return $response;
            }
        }

        return $response->withHeader(
            'Content-Security-Policy',
            ["default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'"]
        );
    }

    /**
     * Render escaped exception details, optional code previews, and sanitized request context.
     *
     * @param ExceptionItem $exception Error data and earlier causes.
     * @param string|null $nonce Nonce for the bundled assets. A fresh nonce is selected when omitted.
     * @return string The complete HTML document.
     * @throws ErrorException If an asset cannot be rendered.
     */
    protected function document(ExceptionItem $exception, ?string $nonce = null): string
    {
        $request = ($this->redactor ?? new Redactor())->prepareRequest(
            $this->getHttp()->request(),
            $_SESSION ?? [],
            $_ENV,
            $this->context
        );
        $scrub = $request['scrub'];
        $details = '';
        foreach ($request['sections'] as $name => $rows) {
            $details .= $this->getRows($name, $rows);
        }

        $trace = $this->enabledTraceLines
            ? $exception->getFrames($this->getMaxTraceLevel(), $this->projectRoot)
            : [];
        $codeBlocks = implode("\n", $this->getTraceCodeBlock($trace, $scrub));
        $nonce = $this->escapeHtml($nonce ?? $this->configuredNonce ?? base64_encode(random_bytes(18)));
        $severity = $this->escapeHtml($exception->getSeverityTitle());
        $message = $this->escapeHtml($scrub($exception->getMessage()));

        return '
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>MaplePHP / Blunder</title>
                <style nonce="' . $nonce . '">' . $this->getAssetContent(static::CSS_FILE) . '</style>
                <script nonce="' . $nonce . '">' . $this->getAssetContent(static::JS_FILE) . '</script>
            </head>
            <body>
                <main id="main">
                    <article>
                        <header id="breadcrumb" class="vcard-1 border-bottom">
                            ' . $this->getSeverityBreadcrumb($exception, $scrub) . '
                            <h1 class="headline-2"><strong>' . $severity . ':</strong> ' . $message . '</h1>
                            <button id="smart-nav-btn" class="hide" type="button" aria-controls="nav"
                                aria-expanded="false" aria-label="Toggle trace navigation"></button>
                        </header>
                        ' . $this->getCauseBlock($exception, $scrub) . '
                        ' . $codeBlocks . '
                        <div class="vcard-1">
                            <h2 class="headline-1 color-green pb-15 mb-20 border-bottom">Details</h2>
                            ' . $details . '
                        </div>
                    </article>
                    <aside id="nav">
                        <header class="vcard-2 bg-white border-bottom flex items-center">
                            <figure class="logo">' . $this->getLogo() . '</figure>
                            <h2 class="headline-2 bold"><span class="color-green">MaplePHP</span><span class="px-4">/</span>Blunder</h2>
                        </header>
                        <nav aria-label="Stack trace">
                            ' . $this->getTraceNavBlock($trace, $scrub) . '
                        </nav>
                    </aside>
                </main>
            </body>
            </html>';
    }
}
