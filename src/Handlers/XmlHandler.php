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
use RuntimeException;
use SimpleXMLElement;

final class XmlHandler extends AbstractHandler implements HandlerInterface
{
    protected const CONTENT_TYPE = 'application/xml; charset=utf-8';

    /**
     * Format the exception as XML without emitting it.
     * @param ExceptionItem $exception Error data to format.
     * @return string XML error document.
     * @throws RuntimeException If the XML document could not be serialized.
     */
    #[\Override]
    protected function formatException(ExceptionItem $exception): string
    {
        $throwable = $exception->getException();
        $trace = $this->enabledTraceLines ? $exception->getTrace($this->getMaxTraceLevel()) : [];

        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><xml/>');
        $this->addFields($xml, [
            'status' => $exception->getStatus(),
            'message' => $throwable->getMessage(),
            'flag' => $exception->getSeverityConstant() ?? '',
            'file' => $throwable->getFile(),
            'line' => (string)$throwable->getLine(),
            'code' => (string)$throwable->getCode(),
        ]);

        $xmlTrace = $xml->addChild('trace');
        if ($xmlTrace !== null) {
            foreach ($trace as $row) {
                $frame = $xmlTrace->addChild('frame');
                if ($frame !== null) {
                    $this->addFields($frame, [
                        'file' => $row['file'] ?? '',
                        'line' => (string)($row['line'] ?? ''),
                        'class' => $row['class'] ?? '',
                        'function' => $row['function'] ?? '',
                    ]);
                }
            }
        }

        $causes = $exception->getPreviousExceptions();
        $previous = $causes !== [] ? $xml->addChild('previous') : null;
        if ($previous !== null) {
            foreach ($causes as $cause) {
                $entry = $previous->addChild('exception');
                if ($entry !== null) {
                    $this->addFields($entry, [
                        'type' => $cause::class,
                        'message' => $cause->getMessage(),
                        'file' => $cause->getFile(),
                        'line' => (string)$cause->getLine(),
                        'code' => (string)$cause->getCode(),
                    ]);
                }
            }
        }

        $result = $xml->asXML();
        if (!is_string($result)) {
            throw new RuntimeException('Could not serialize the Blunder XML error document.');
        }
        return $result;
    }

    /**
     * Encode dynamic XML text and substitute invalid XML 1.0 characters and UTF-8 bytes.
     * @param SimpleXMLElement $parent Element receiving fields.
     * @param array<string, string> $fields Fixed element names and literal text values.
     * @return void
     */
    private function addFields(SimpleXMLElement $parent, array $fields): void
    {
        foreach ($fields as $name => $value) {
            $parent->addChild($name, htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8'));
        }
    }
}
