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
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use MaplePHP\Blunder\Templates\HtmlHelperTrait;

final class HtmlHandler extends AbstractHandler implements HandlerInterface
{
    use HtmlHelperTrait;

    /** @var string */
    public const CSS_FILE = 'main.css';
    /** @var string */
    public const JS_FILE = 'main.js';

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
        return $this->document($exception);
    }

    /**
     * The pretty output template
     *
     * @param ExceptionItem $exception
     * @return string
     * @throws ErrorException
     */
    protected function document(ExceptionItem $exception): string
    {
        $request = $this->getHttp()->request();
        $uri = $request->getUri();
        $trace = $this->enabledTraceLines ? $exception->getFrames($this->getMaxTraceLevel()) : [];
        $codeBlockArr = $this->getTraceCodeBlock($trace);
        $port = $uri->getPort();
        if ($port === null) {
            $port = 80;
        }

        return '
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>MaplePHP / Blunder</title>
                <style>' . $this->getAssetContent(static::CSS_FILE) . '</style>
                <script>
                    ' . $this->getAssetContent(static::JS_FILE) . '
                </script>
            </head>
            <body>
                <main id="main">
                    <article>
                        <header id="breadcrumb" class="vcard-1 border-bottom">
                            <div>
                            ' . $this->getSeverityBreadcrumb($exception) . '
                            </div>
                            <h1 class="headline-2">' .
                                "<strong>" . $exception->getSeverityTitle() . ":</strong>" . " " .
                                $exception->getMessage() .
                            '</h1>
                            <a id="smart-nav-btn" class="hide" onclick="return openNavigation(this)" href="#"></a>
                        </header>
                        ' . implode("\n", $codeBlockArr) . '
                        <div class="vcard-1">
                            <h2 class="headline-1 color-green pb-15 mb-20 border-bottom">Details</h2>
                            
                            ' . $this->getRows("URI/GET Request", [
                                'Method' => $request->getMethod(),
                                'URI' => (string)$uri,
                                'SSL' => ($uri->getScheme() === "https") ? "true" : "false",
                                'Port' => $port,
                                'Query' => $uri->getQuery()
                            ]) . '
                            ' . $this->getRows("POST Request", (array)$request->getParsedBody()) . '
                            ' . $this->getRows("FILE Request", $request->getUploadedFiles()) . '
                            ' . $this->getRows("COOKIE", $request->getCookieParams()) . '
                            ' . $this->getRows("SESSION", ($_SESSION ?? null)) . '
                            ' . $this->getRows("SERVER", $request->getServerParams()) . '
                        </div>
                    </article>
                    <aside id="nav">
                        <header class="vcard-2 bg-white border-bottom flex items-center">
                            <figure class="logo">' . $this->getLogo() . '</figure>
                            <h2 class="headline-2 bold"><span class="color-green">MaplePHP</span><span class="px-4">/</span>Blunder</h2>         
                        </header>
                        <nav>
                            ' . $this->getTraceNavBlock($trace) . '
                        </nav>
                    </aside>
                </main>
            </body>
            </html>
        ';
    }
}
