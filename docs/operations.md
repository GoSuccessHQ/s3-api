# Operations

## Signing

Every request is signed with Signature Version 4: the SHA-256 of the body as
payload hash, `x-amz-date` from the `Clock`, the headers `Host`, `User-Agent`,
`x-amz-*` and any given header. Path segments are percent-encoded (RFC 3986) with
`/` kept; query parameters are encoded and sorted by encoded name. The tests pin
the five worked examples of AWS's documentation (2013-05-24): GET with `Range`,
PUT, lifecycle, list and a presigned GET.

## Reading answers

XML is read with `LIBXML_NONET`; external entities are not resolved. An answer
must have the expected root element; an `<Error>` raises even with HTTP 200.
Times are UTC, ETags lose their quotes. Keys, prefixes and key markers are kept
exactly as sent, including whitespace at their ends.

## Listings

Listings ask for `encoding-type=url`, since XML 1.0 cannot carry every key S3
accepts (e.g. one with U+0001). Keys, prefixes and the next key marker are decoded
if the answer says `<EncodingType>url</EncodingType>`, else taken as sent. Some
servers (Ceph before 19) say so but do not encode the marker; one that equals the
page's last key is taken as sent. Continuation tokens go back unchanged.

`objects()` follows `NextContinuationToken`, `versions()` follows
`NextKeyMarker`/`NextVersionIdMarker`; both stop when the next value is missing,
even if `IsTruncated` is true, so a broken server cannot cause an endless loop.

Some providers do not implement ListObjectVersions: they ignore the `versions`
subresource and answer with a plain `<ListBucketResult>`. `listVersions()` then
treats the bucket as unversioned and lists the page again with ListObjectsV2,
`start-after` set to the key marker. Every object is its only version: version
ID `"null"` (`Bucket::NULL_VERSION`, as AWS reports unversioned objects),
`isLatest` true, size, ETag and `LastModified` from the listing, no delete
markers. A truncated page sets `nextKeyMarker` to its last key and
`nextVersionIdMarker` to `"null"`. Such a page costs two requests. If the
provider ignores `start-after` as well and a page does not lie after the key
marker, the listing raises `SerializationException` instead of repeating objects.

## Empty keys

Every operation on an object refuses an empty key with `InvalidArgumentException`
before sending; the request would otherwise address the bucket itself.

## Writes

`putObject()`, `uploadPart()`, `putRetention()` and `deleteObjects()` send
`Content-MD5`; S3 requires it for Multi-Object Delete and for retention. Keys in
XML bodies are escaped. `deleteObjects()` sends nothing for an empty list, and
refuses before sending: more than 1000 entries, and a key that XML 1.0 cannot
carry (invalid UTF-8, most control characters). `deleteObject()` has no such
limit, since it names the key in the URL.

## Retention and bypass

`putObject(retention:)` sets `x-amz-object-lock-mode` and
`x-amz-object-lock-retain-until-date` (UTC). `getRetention()` is null for a
version without retention, whether the server says so with 404
`NoSuchObjectLockConfiguration` (AWS) or an empty `<Retention/>` (RustFS 1.0.1).
The bypass header goes out only with `bypassGovernanceRetention: true`.

## Presigned URLs

The endpoint's host is signed and written in lower case, as browsers send it.
Valid for 1 to 604800 seconds (a week, S3's limit); outside that range
`InvalidArgumentException`. With `downloadName`, `response-content-disposition`
is `attachment; filename="<ASCII fallback>"; filename*=UTF-8''<encoded name>`.

`presignedPutUrl()` presigns a `PUT` of the key. Without a content type it signs
only the host. With one, `content-type` is signed as well
(`X-Amz-SignedHeaders=content-type;host`): the upload must send exactly that
`Content-Type`, or S3 rejects it with 403, so the URL cannot store another type.
The body is never signed (`UNSIGNED-PAYLOAD`); an empty content type or one with
control characters raises `InvalidArgumentException`.

## Retries

libcurl repeats a request on its own when a reused connection closes before an
answer arrives. The server may have executed it already, so `CurlHttpClient` sends
`POST`, `PUT` and `DELETE` over a fresh connection, where this cannot happen; `GET`
and `HEAD` reuse connections.

Network failures and 5xx for `GET`, `HEAD`, `PUT`, `DELETE` with exponential
backoff; never `POST`. `429` and `503 SlowDown` only with `retryOnThrottle`.
