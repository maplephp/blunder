<?php

/**
 * Class XmlHandler
 *
 * Handles exceptions by generating an XML-formatted response that includes
 * status, message, file, line number, code, and a detailed stack trace.
 *
 * Ideal for systems or APIs that expect XML output, or for logging purposes
 * in integrations where JSON or HTML is not suitable.
 *
 * @package    MaplePHP\Blunder\Handlers
 * @author     Daniel Ronkainen
 * @license    Apache-2.0 license, Copyright © Daniel Ronkainen
 *             Don't delete this comment, it's part of the license.
 */

namespace MaplePHP\Blunder\Handlers;

use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Interfaces\HandlerInterface;
use SimpleXMLElement;

final class XmlHandler extends AbstractHandler implements HandlerInterface
{
    protected const CONTENT_TYPE = 'application/xml; charset=utf-8';

    /**
     * Format the exception as XML without emitting it.
     * @param ExceptionItem $exception Error data to format.
     * @return string XML error document.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        $throwable = $exception->getException();
        $trace = $this->enabledTraceLines ? $exception->getTrace($this->getMaxTraceLevel()) : [];

        $xml = new SimpleXMLElement('<xml/>');
        $xml->addChild('status', $exception->getStatus());
        $xml->addChild('message', $throwable->getMessage());
        $xml->addChild('flag', $exception->getSeverityConstant());
        $xml->addChild('file', $throwable->getFile());
        $xml->addChild('line', (string)$throwable->getLine());
        $xml->addChild('code', (string)$throwable->getCode());

        $xmlTrace = $xml->addChild('trace');
        if ($xmlTrace !== null) {
            foreach ($trace as $row) {
                $xmlTrace->addChild("file", $row['file'] ?? "");
                $xmlTrace->addChild("line", (string)($row['line'] ?? ""));
                $xmlTrace->addChild("class", $row['class'] ?? "");
                $xmlTrace->addChild("function", $row['function'] ?? "");
            }
        }
        return (string)$xml->asXML();
    }
}
