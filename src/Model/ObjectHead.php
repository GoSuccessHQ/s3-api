<?php

declare(strict_types=1);

namespace GoSuccess\S3\Model;

use DateTimeImmutable;
use DateTimeZone;
use GoSuccess\S3\Http\Response;

/**
 * What the headers of an object answer tell about it.
 */
final readonly class ObjectHead
{
    /**
     * @param int                   $size     `Content-Length`, or without it the bytes received;
     *                                        0 if a `HEAD` answer does not tell it.
     * @param string                $etag     Without its quotes.
     * @param array<string, string> $metadata The `x-amz-meta-*` headers without the prefix.
     */
    public function __construct(
        public int $size,
        public string $etag,
        public ?DateTimeImmutable $lastModified,
        public ?string $versionId,
        public ?string $contentType,
        public array $metadata,
    ) {}

    /**
     * @param int $received The size of the received body, for an answer without `Content-Length`.
     *
     * @internal
     */
    public static function fromResponse(Response $response, int $received = 0): self
    {
        $metadata = [];

        foreach ($response->headers as $name => $value) {
            if (str_starts_with($name, 'x-amz-meta-')) {
                $metadata[substr($name, 11)] = $value;
            }
        }

        $length = $response->header('content-length');
        $lastModified = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $response->header('last-modified'), new DateTimeZone('UTC'));

        return new self(
            size: $length === '' ? $received : (int) $length,
            etag: trim($response->header('etag'), '" '),
            lastModified: $lastModified === false ? null : $lastModified,
            versionId: self::optional($response->header('x-amz-version-id')),
            contentType: self::optional($response->header('content-type')),
            metadata: $metadata,
        );
    }

    private static function optional(string $value): ?string
    {
        return $value === '' || $value === 'null' ? null : $value;
    }
}
