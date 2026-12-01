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

use Closure;
use ErrorException;
use InvalidArgumentException;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Interfaces\HttpMessagingInterface;
use MaplePHP\Blunder\Interfaces\SolutionInterface;
use MaplePHP\Blunder\Interfaces\SolutionProviderInterface;
use MaplePHP\Blunder\Support\EditorLink;
use MaplePHP\Blunder\Support\LocalSolutionProvider;
use MaplePHP\Blunder\Support\Redactor;
use MaplePHP\Blunder\Templates\HtmlHelperTrait;
use MaplePHP\Blunder\Trace\Frame;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class HtmlHandler extends AbstractHandler implements HandlerInterface
{
    use HtmlHelperTrait;

    public const CSS_FILE = 'main.css';
    public const JS_FILE = 'main.js';

    private ?Redactor $redactor = null;

    /** @var array<array-key, mixed> */
    private array $context = [];

    /** @var list<array{name: string, rows: array<array-key, mixed>|Closure(ExceptionItem, HttpMessagingInterface): mixed}> */
    private array $dataTables = [];

    /** @var list<SolutionProviderInterface> */
    private array $solutionProviders = [];

    private ?EditorLink $editorLink = null;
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
     * Add an escaped, redacted table to development error pages.
     *
     * @param string $name Table heading.
     * @param array<array-key, mixed>|(Closure(ExceptionItem, HttpMessagingInterface): array<array-key, mixed>) $rows Table values or a lazy callback.
     *     The callback receives the exception and original HTTP context once per development render. Callbacks that fail
     *     or return a non-array value leave out their table.
     * @return self The handler with the additional table.
     */
    public function addDataTable(string $name, array|Closure $rows): self
    {
        $this->dataTables[] = ['name' => $name, 'rows' => $rows];
        return $this;
    }

    /**
     * Add a solution provider to try after an exception's own solution.
     *
     * @param SolutionProviderInterface $provider Provider called in registration order until one supplies a solution.
     * @return self The handler with the additional provider.
     */
    public function addSolutionProvider(SolutionProviderInterface $provider): self
    {
        $this->solutionProviders[] = $provider;
        return $this;
    }

    /**
     * Configure editor links shown for project files in debug traces.
     *
     * @param string|(Closure(string, int): (string|null))|null $editor Preset (vscode, vscode-insiders, phpstorm,
     *     or textmate), URI template with {file} and {line}, or a callback receiving the mapped absolute path
     *     and line and returning an absolute editor URI or null. Null disables the links.
     * @return self The handler with the updated editor.
     * @throws InvalidArgumentException If a string is neither a supported preset nor a safe editor template.
     */
    public function setEditor(string|Closure|null $editor): self
    {
        ($this->editorLink ??= new EditorLink())->setEditor($editor);
        return $this;
    }

    /**
     * Map local project paths to editor-side paths.
     *
     * @param array<string, string> $mappings Absolute project-side prefixes keyed to absolute editor-side prefixes.
     *     The longest matching directory prefix takes precedence.
     * @return self The handler with the updated mappings.
     * @throws InvalidArgumentException If any prefix is invalid or relative.
     */
    public function setPathMappings(array $mappings): self
    {
        ($this->editorLink ??= new EditorLink())->setPathMappings($mappings);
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
     * @throws \Random\RandomException If PHP cannot generate a nonce and none was supplied.
     * @throws \RuntimeException If the bundled asset cannot be opened or read.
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
     * @throws \Random\RandomException If PHP cannot generate a nonce and none was supplied.
     * @throws \RuntimeException If the bundled asset cannot be opened or read.
     */
    protected function document(ExceptionItem $exception, ?string $nonce = null): string
    {
        $http = $this->getHttp();
        $request = ($this->redactor ?? new Redactor())->prepareRequest(
            $http->request(),
            $_SESSION ?? [],
            $_ENV,
            $this->context,
            getenv(),
            $this->resolveDataTables($exception, $http)
        );
        $scrub = $request['scrub'];
        $details = '';
        foreach ($request['sections'] as $name => $rows) {
            $details .= $this->getRows($name, $rows);
        }
        foreach ($request['tables'] as $table) {
            $details .= $this->getRows($table['name'], $table['rows']);
        }

        $trace = $this->enabledTraceLines
            ? $exception->getFrames($this->getMaxTraceLevel(), $this->projectRoot)
            : [];
        $editorLink = $this->editorLink === null ? null : fn (Frame $frame): ?string => $this->getEditorUri($frame, $scrub);
        $codeBlocks = implode("\n", $this->getTraceCodeBlock($trace, $scrub, $editorLink));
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
                        ' . $this->getSolutionBlock($this->resolveSolution($exception), $scrub) . '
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

    /**
     * Resolve each configured table once while the original request is in scope.
     *
     * @param ExceptionItem $exception Current exception.
     * @param HttpMessagingInterface $http Original message context.
     * @return list<array{name: string, rows: array<array-key, mixed>}> Available tables in registration order.
     */
    private function resolveDataTables(ExceptionItem $exception, HttpMessagingInterface $http): array
    {
        $tables = [];
        foreach ($this->dataTables as $table) {
            $rows = $table['rows'];
            if ($rows instanceof Closure) {
                $rows = $this->tryEnrichment(static fn (): mixed => $rows($exception, $http));
            }
            if (is_array($rows)) {
                $tables[] = ['name' => $table['name'], 'rows' => $rows];
            }
        }
        return $tables;
    }

    /**
     * Resolve the first useful hint, falling through unavailable or failing providers.
     *
     * @param ExceptionItem $exception Current exception.
     * @return string|null First nonempty suggestion from the throwable, configured providers, or built-in matcher.
     */
    private function resolveSolution(ExceptionItem $exception): ?string
    {
        $error = $exception->getException();
        if ($error instanceof SolutionInterface) {
            $solution = $this->tryEnrichment(static fn (): ?string => $error->getSolution());
            if ($solution !== null && trim($solution) !== '') {
                return $solution;
            }
        }

        foreach ($this->solutionProviders as $provider) {
            $solution = $this->tryEnrichment(static fn (): ?string => $provider->getSolution($exception));
            if ($solution !== null && trim($solution) !== '') {
                return $solution;
            }
        }

        return (new LocalSolutionProvider())->getSolution($exception);
    }

    /**
     * Resolve an editor link without disclosing any redacted part of its address.
     *
     * @param Frame $frame Trace location to open.
     * @param Closure(string): string $scrub Removes request credentials from diagnostic text.
     * @return string|null Safe editor URI, or null when the editor or target is unavailable.
     */
    private function getEditorUri(Frame $frame, Closure $scrub): ?string
    {
        $uri = $this->tryEnrichment(fn (): ?string => $this->editorLink?->forFrame($frame, $this->projectRoot));
        return $uri !== null && $scrub($uri) === $uri ? $uri : null;
    }

    /**
     * Run optional debug enrichment without letting failures or emitted bytes replace the error page.
     *
     * @template T
     * @param Closure(): T $callback Optional enrichment returning its display data.
     * @return T|null The callback's result or null if it throws.
     */
    private function tryEnrichment(Closure $callback): mixed
    {
        $level = ob_get_level();
        try {
            ob_start(static fn (): string => '', 4096);
            return $callback();
        } catch (Throwable) {
            return null;
        } finally {
            // Preserve any application buffer that was active before the callback.
            while (ob_get_level() > $level && @ob_end_clean()) {
            }
        }
    }
}
