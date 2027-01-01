<?php

declare(strict_types=1);

namespace GoSuccess\S3;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use GoSuccess\S3\Exception\ApiException;
use GoSuccess\S3\Exception\SerializationException;
use GoSuccess\S3\Http\Connection;
use GoSuccess\S3\Http\Response;
use InvalidArgumentException;
use SensitiveParameter;
use SimpleXMLElement;

/**
 * Reads S3's XML answers without network access or external entities.
 *
 * @internal
 */
final class Xml
{
    /**
     * The document of a successful answer with the expected root.
     *
     * @throws ApiException           for an error response, also an `<Error>` with HTTP 200
     *                                (e.g. CompleteMultipartUpload)
     * @throws SerializationException for a body that is not XML or has another root
     */
    public static function parse(Response $response, string $root, #[SensitiveParameter] Connection $connection): SimpleXMLElement
    {
        $xml = self::load($response->body);

        if (!$response->isSuccessful || $xml?->getName() === 'Error') {
            throw $connection->failure($response);
        }

        if ($xml === null) {
            throw new SerializationException("The S3 answer (HTTP {$response->statusCode}) is not XML.");
        }

        if ($xml->getName() !== $root) {
            throw new SerializationException("The S3 answer has an unexpected root: expected {$root}, found {$xml->getName()}.");
        }

        return $xml;
    }

    /**
     * The XML document, or null when the body is not XML.
     */
    public static function load(string $body): ?SimpleXMLElement
    {
        if (trim($body) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, options: \LIBXML_NONET | \LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    /**
     * The trimmed text of an element; null when it is missing or empty.
     */
    public static function text(?SimpleXMLElement $element): ?string
    {
        $text = $element === null ? '' : trim((string) $element);

        return $text === '' ? null : $text;
    }

    /**
     * A required text, else a SerializationException naming the field.
     */
    public static function required(?SimpleXMLElement $element, string $field): string
    {
        return self::text($element) ?? throw new SerializationException("The S3 answer lacks {$field}.");
    }

    /**
     * The text of an element exactly as sent, whitespace included, e.g. a key
     * marker; null when it is missing or empty.
     */
    public static function raw(?SimpleXMLElement $element): ?string
    {
        $text = (string) $element;

        return $text === '' ? null : $text;
    }

    /**
     * An object key or prefix exactly as sent: whitespace at its ends is part of it.
     *
     * @param bool $urlEncoded See {@see isUrlEncoded()}.
     */
    public static function key(?SimpleXMLElement $element, string $field, bool $urlEncoded = false): string
    {
        $key = self::raw($element) ?? throw new SerializationException("The S3 answer lacks {$field}.");

        return $urlEncoded ? urldecode($key) : $key;
    }

    /**
     * Whether a listing followed `encoding-type=url` and encoded its keys; a server
     * that ignores the parameter does not say so and sends them as they are.
     */
    public static function isUrlEncoded(SimpleXMLElement $listing): bool
    {
        return strtolower(self::text($listing->EncodingType) ?? '') === 'url';
    }

    /**
     * An ISO 8601 time as S3 writes it (`2026-10-18T10:00:00.000Z`), in UTC.
     */
    public static function date(?SimpleXMLElement $element, string $field): DateTimeImmutable
    {
        $text = self::required($element, $field);

        return self::parseDate($text) ?? throw new SerializationException("The S3 answer has an unreadable {$field}.");
    }

    /**
     * Like {@see date()}, but null when the time is missing or unreadable, so one
     * odd entry does not make a whole listing unreadable.
     */
    public static function nullableDate(?SimpleXMLElement $element): ?DateTimeImmutable
    {
        $text = self::text($element);

        return $text === null ? null : self::parseDate($text);
    }

    /**
     * An ISO 8601 time, only if it names a real moment (no 30 February, no hour 25).
     */
    private static function parseDate(string $text): ?DateTimeImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $text, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59) {
            return null;
        }

        try {
            return new DateTimeImmutable((string) preg_replace('/(\.\d{6})\d+/', '$1', $text))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Whether an element says `true`.
     */
    public static function bool(?SimpleXMLElement $element): bool
    {
        return strtolower(self::text($element) ?? '') === 'true';
    }

    /**
     * An ETag without the quotes S3 puts around it.
     */
    public static function etag(?string $etag): string
    {
        return trim((string) $etag, '" ');
    }

    /**
     * Escapes text for an XML request body, so that the server reads exactly it.
     * A carriage return needs a reference; a parser would read a line feed.
     *
     * @throws InvalidArgumentException for text XML 1.0 cannot carry: invalid UTF-8 or control characters
     */
    public static function escape(string $text): string
    {
        if (preg_match('/^[\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*+$/Du', $text) !== 1) {
            throw new InvalidArgumentException('XML cannot carry this text: it has control characters or is not valid UTF-8.');
        }

        return str_replace("\r", '&#13;', htmlspecialchars($text, \ENT_XML1 | \ENT_QUOTES, 'UTF-8'));
    }
}
