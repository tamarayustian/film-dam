#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * HMCC FILM ResourceSpace 11 — S3-compatible object storage validation gate.
 *
 * Pure PHP (requires PHP >= 8.1) + PHP curl/openssl (no AWS SDK).
 * Validates a private Wasabi Singapore bucket (or any S3-compatible endpoint)
 * for the production originals gate described in deploy/STORAGE_GATE.md.
 *
 * Modes:
 *   default (write)  PutObject -> HeadObject -> GetObject (SHA-256) ->
 *                    Range Get -> ListObjectsV2 -> DeleteObject ->
 *                    Head/Get after delete (expect 404).
 *   --read-only      ListObjectsV2 -> HeadObject -> GetObject on the worker
 *                    read-only key, plus (default) PUT/DELETE denial probes
 *                    on a random non-existent gate key expecting HTTP 403.
 *                    Read-only GetObject is streamed into SHA-256 (not
 *                    buffered in memory); raise --timeout for large objects.
 *   --dry-run /      Validate configuration and print a redacted plan without
 *   --check-config   any network request.
 *   --self-test      No network. Validate SigV4 against the public AWS
 *                    documentation test vectors, URI/query encoding,
 *                    config/env parsing, endpoint policy and redaction.
 *
 * Secrets are read only from environment variables S3_ACCESS_KEY and
 * S3_SECRET_KEY (never from CLI flags), and are never printed or logged.
 * TLS certificate verification is always enabled and cannot be disabled.
 * Ambient proxy environment variables are disabled for signed requests.
 */

const TOOL_NAME = 'validate_object_storage';
const TOOL_VERSION = '1.0.0';
const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

final class GateException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $exitCode = 1,
        public readonly ?array $detail = null
    ) {
        parent::__construct($message);
    }
}

function help_text(): string
{
    return <<<'TXT'
Usage: php deploy/scripts/validate_object_storage.php [options]

Validates S3-compatible object storage for the HMCC FILM ResourceSpace 11
originals gate. No AWS SDK required; uses PHP curl + AWS Signature Version 4.
Requires PHP >= 8.1 CLI with curl, hash and SimpleXML extensions (tested on
PHP 8.5 in the ResourceSpace container). See deploy/STORAGE_GATE.md for the
full production checklist.

Connection configuration (environment preferred; CLI overrides allowed):
  S3_ENDPOINT       e.g. https://s3.ap-southeast-1.wasabisys.com
  S3_REGION         e.g. ap-southeast-1
  S3_BUCKET         e.g. hmcc-film-originals
  S3_ACCESS_KEY     access key id (ENV ONLY; never pass on the command line)
  S3_SECRET_KEY     secret key (ENV ONLY; never pass on the command line)
  S3_ADDRESSING_STYLE=path|virtual (default: path; can also use --addressing-style)

Options:
  --endpoint URL            Override S3_ENDPOINT
  --region REGION           Override S3_REGION
  --bucket BUCKET           Override S3_BUCKET
  --addressing-style STYLE  path (default) or virtual (DNS hostnames only)
  --prefix PREFIX           Write: object prefix (default hmcc-storage-gate/<random>)
                            Read-only: prefix to list/discover the first object
  --key KEY                 Read-only: existing object key to Head/Get
  --read-only               Worker-key mode (List + Head + Get; no real deletes)
  --verify-read-only-denied Verify read-only key denies PUT/DELETE (default ON)
  --no-verify-read-only-denied
                            Skip the read-only denial probes (not a full gate)
  --keep, --no-delete       Write: keep the probe object (skip Delete test and
                            skip cleanup); prints the retained key for cleanup
  --dry-run, --check-config Validate config only; no network calls
  --self-test               Offline SigV4/config/redaction self-test; no network
  --timeout SECONDS         Per-request total transfer timeout (default 30,
                            max 600). Raise for large read-only GetObject:
                            read-only GET is streamed into SHA-256 (not
                            buffered in memory), but the timeout applies to
                            the whole transfer.
  --json                    Machine-readable evidence JSON (no secrets/headers)
  --help, -h                Show this help

Endpoints:
  HTTPS is required. Plain HTTP is accepted only for literal loopback hosts
  (localhost / 127.0.0.1 / ::1) for local mock tests; external HTTP and
  look-alike hostnames (e.g. 127.example.com) are rejected. TLS certificate
  verification is always enabled. Endpoint URLs must not contain userinfo,
  query strings, fragments or paths (other than /). Ambient proxy environment
  variables are disabled for signed requests (no proxy is used).
  Non-streamed responses are capped at 16 MiB; read-only GetObject streams to
  SHA-256 without retaining the full body.

Exit status:
  0 = pass / self-test pass / dry-run config valid / help
  1 = validation check or network/HTTP/XML failure
  2 = usage or configuration error

Examples (run inside a trusted environment; export secrets from a mode-600
env file, never on the command line or in shell history):

  # Offline self-test (no network):
  php deploy/scripts/validate_object_storage.php --self-test

  # Dry-run config check with redacted output:
  S3_ENDPOINT=https://s3.ap-southeast-1.wasabisys.com \
  S3_REGION=ap-southeast-1 S3_BUCKET=hmcc-film-originals \
  S3_ACCESS_KEY=... S3_SECRET_KEY=... \
    php deploy/scripts/validate_object_storage.php --dry-run

  # Application key write/read/delete gate (disposable prefix only):
  S3_ENDPOINT=https://s3.ap-southeast-1.wasabisys.com \
  S3_REGION=ap-southeast-1 S3_BUCKET=hmcc-film-originals \
  S3_ACCESS_KEY=... S3_SECRET_KEY=... \
    php deploy/scripts/validate_object_storage.php --json

  # Worker read-only key check against an existing object / prefix:
  S3_ENDPOINT=https://s3.ap-southeast-1.wasabisys.com \
  S3_REGION=ap-southeast-1 S3_BUCKET=hmcc-film-originals \
  S3_ACCESS_KEY=... S3_SECRET_KEY=... \
    php deploy/scripts/validate_object_storage.php --read-only \
      --prefix original/ --key original/<resource-key>.jpg --json

  # Container invocation (PHP 8.5 + curl/openssl/SimpleXML):
  docker cp deploy/scripts/validate_object_storage.php resourcespace11:/tmp/
  docker exec resourcespace11 php /tmp/validate_object_storage.php --self-test

TXT;
}

/** @return array<string, mixed> */
function default_opts(): array
{
    return [
        'help' => false,
        'self_test' => false,
        'json' => false,
        'dry_run' => false,
        'read_only' => false,
        'keep' => false,
        'verify_read_only_denied' => true,
        'endpoint' => null,
        'region' => null,
        'bucket' => null,
        'prefix' => null,
        'key' => null,
        'addressing_style' => null,
        'timeout' => null,
    ];
}

/**
 * @param list<string> $argv
 * @return array<string, mixed>
 */
function parse_args(array $argv): array
{
    $opts = default_opts();
    $valueFlags = [
        '--endpoint' => 'endpoint',
        '--region' => 'region',
        '--bucket' => 'bucket',
        '--prefix' => 'prefix',
        '--key' => 'key',
        '--addressing-style' => 'addressing_style',
        '--timeout' => 'timeout',
    ];
    $boolFlags = [
        '--help' => ['help', true],
        '-h' => ['help', true],
        '--self-test' => ['self_test', true],
        '--json' => ['json', true],
        '--dry-run' => ['dry_run', true],
        '--check-config' => ['dry_run', true],
        '--read-only' => ['read_only', true],
        '--keep' => ['keep', true],
        '--no-delete' => ['keep', true],
        '--verify-read-only-denied' => ['verify_read_only_denied', true],
        '--no-verify-read-only-denied' => ['verify_read_only_denied', false],
    ];

    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if (isset($boolFlags[$arg])) {
            [$name, $value] = $boolFlags[$arg];
            $opts[$name] = $value;
            continue;
        }
        $matched = false;
        foreach ($valueFlags as $flag => $name) {
            if ($arg === $flag) {
                if ($i + 1 >= $count) {
                    throw new GateException("option $flag requires a value", 2);
                }
                $opts[$name] = $argv[++$i];
                $matched = true;
                break;
            }
            if (str_starts_with($arg, $flag . '=')) {
                $opts[$name] = substr($arg, strlen($flag) + 1);
                $matched = true;
                break;
            }
        }
        if ($matched) {
            continue;
        }
        if (str_starts_with($arg, '--access-key') || str_starts_with($arg, '--secret-key')) {
            throw new GateException(
                'credentials must be provided via S3_ACCESS_KEY / S3_SECRET_KEY environment variables, not CLI flags',
                2
            );
        }
        throw new GateException("unknown option: $arg (use --help)", 2);
    }
    return $opts;
}

/** @param array<string, string|false> $env */
function env_str(array $env, string $name): ?string
{
    $value = $env[$name] ?? null;
    if ($value === false || $value === null) {
        return null;
    }
    $value = trim((string)$value);
    return $value === '' ? null : $value;
}

function truncate_utf8(string $text, int $maxChars = 500): string
{
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }
        return mb_substr($text, 0, $maxChars, 'UTF-8') . '…';
    }
    // Fallback without mbstring: cap bytes and avoid cutting a UTF-8 sequence.
    if (strlen($text) <= $maxChars) {
        return $text;
    }
    $cut = substr($text, 0, $maxChars);
    while ($cut !== '' && preg_match('//u', $cut) !== 1) {
        $cut = substr($cut, 0, -1);
    }
    return $cut . '…';
}

function redact(string $text, array $secrets): string
{
    $clean = preg_replace('/AWS4-HMAC-SHA256[^\r\n]*/', 'AWS4-HMAC-SHA256 [REDACTED]', $text) ?? $text;
    foreach ($secrets as $secret) {
        if (!is_string($secret) || $secret === '') {
            continue;
        }
        $clean = str_replace($secret, '[REDACTED]', $clean);
    }
    return truncate_utf8($clean, 500);
}

function validate_endpoint(string $endpoint): array
{
    $candidate = $endpoint;
    if (!str_contains($candidate, '://')) {
        throw new GateException('endpoint must include scheme (https://s3.ap-southeast-1.wasabisys.com)', 2);
    }
    $parsed = parse_url($candidate);
    if ($parsed === false || !isset($parsed['scheme'], $parsed['host']) || $parsed['host'] === '') {
        throw new GateException('endpoint is not a valid URL', 2);
    }
    $scheme = strtolower($parsed['scheme']);
    if ($scheme !== 'https' && $scheme !== 'http') {
        throw new GateException('endpoint scheme must be https', 2);
    }
    if (isset($parsed['user']) || isset($parsed['pass'])) {
        throw new GateException('endpoint must not include userinfo/credentials', 2);
    }
    if (isset($parsed['query']) || isset($parsed['fragment'])) {
        throw new GateException('endpoint must not include a query string or fragment', 2);
    }
    if (isset($parsed['path']) && $parsed['path'] !== '' && $parsed['path'] !== '/') {
        throw new GateException('endpoint must not include a path (only scheme://host[:port])', 2);
    }
    $host = strtolower($parsed['host']);
    // Only literal loopback hosts are allowed for plain HTTP; never a 127.*
    // hostname prefix (which would permit DNS names like 127.example.com).
    $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    if ($scheme === 'http' && !$isLoopback) {
        throw new GateException('plain HTTP endpoint is rejected for non-loopback hosts; TLS is required', 2);
    }
    $port = isset($parsed['port']) ? (int)$parsed['port'] : null;
    if ($port !== null && ($port < 1 || $port > 65535)) {
        throw new GateException('endpoint port is invalid', 2);
    }
    return [
        'scheme' => $scheme,
        'host' => $host,
        'port' => $port,
        'loopback' => $isLoopback,
    ];
}

function normalize_prefix(string $prefix): string
{
    if (preg_match('/[\x00-\x1f\x7f]/', $prefix)) {
        throw new GateException('prefix must not contain control characters', 2);
    }
    $trimmed = trim($prefix, '/');
    if (str_contains($trimmed, '//')) {
        throw new GateException('prefix must not contain empty path segments', 2);
    }
    return $trimmed;
}

function validate_key(string $key): string
{
    if ($key === '') {
        throw new GateException('key must not be empty', 2);
    }
    if (str_starts_with($key, '/')) {
        throw new GateException('key must not start with /', 2);
    }
    if (preg_match('/[\x00-\x1f\x7f]/', $key)) {
        throw new GateException('key must not contain control characters', 2);
    }
    return $key;
}

/**
 * @param array<string, mixed> $opts
 * @param array<string, string|false> $env
 * @return array<string, mixed>
 */
function resolve_config(array $opts, array $env): array
{
    if (!function_exists('curl_init')) {
        throw new GateException('PHP curl extension is required (php -m | grep curl)', 2);
    }
    if (!function_exists('hash_hmac')) {
        throw new GateException('PHP hash extension is required', 2);
    }

    $endpoint = $opts['endpoint'] ?? env_str($env, 'S3_ENDPOINT');
    $region = $opts['region'] ?? env_str($env, 'S3_REGION');
    $bucket = $opts['bucket'] ?? env_str($env, 'S3_BUCKET');
    $accessKey = env_str($env, 'S3_ACCESS_KEY');
    $secretKey = env_str($env, 'S3_SECRET_KEY');

    $missing = [];
    if (!is_string($endpoint) || trim($endpoint) === '') {
        $missing[] = 'S3_ENDPOINT/--endpoint';
    }
    if (!is_string($region) || trim($region) === '') {
        $missing[] = 'S3_REGION/--region';
    }
    if (!is_string($bucket) || trim($bucket) === '') {
        $missing[] = 'S3_BUCKET/--bucket';
    }
    if ($accessKey === null) {
        $missing[] = 'S3_ACCESS_KEY (env only)';
    }
    if ($secretKey === null) {
        $missing[] = 'S3_SECRET_KEY (env only)';
    }
    if ($missing !== []) {
        throw new GateException('missing required configuration: ' . implode(', ', $missing), 2);
    }

    $endpoint = trim((string)$endpoint);
    $region = trim((string)$region);
    $bucket = trim((string)$bucket);
    if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $region)) {
        throw new GateException('region looks invalid (expected e.g. ap-southeast-1)', 2);
    }
    if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket) || str_contains($bucket, '..')) {
        throw new GateException('bucket name looks invalid (lowercase letters, digits, dots, hyphens; 3-63 chars)', 2);
    }

    $endpointParts = validate_endpoint($endpoint);
    $style = $opts['addressing_style'] ?? env_str($env, 'S3_ADDRESSING_STYLE') ?? 'path';
    $style = strtolower((string)$style);
    if (!in_array($style, ['path', 'virtual'], true)) {
        throw new GateException('S3_ADDRESSING_STYLE must be path or virtual', 2);
    }
    if ($style === 'virtual') {
        $host = $endpointParts['host'];
        if ($endpointParts['loopback'] || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            throw new GateException('virtual addressing requires a DNS endpoint hostname; use path style for loopback/IP endpoints', 2);
        }
    }

    $timeoutRaw = $opts['timeout'];
    $timeout = 30.0;
    if ($timeoutRaw !== null) {
        if (!is_numeric($timeoutRaw)) {
            throw new GateException('--timeout must be a number of seconds', 2);
        }
        $timeout = (float)$timeoutRaw;
        if ($timeout <= 0 || $timeout > 600) {
            throw new GateException('--timeout must be between 0 and 600 seconds', 2);
        }
    }

    $readOnly = (bool)$opts['read_only'];
    $prefixOption = $opts['prefix'];
    if ($readOnly) {
        // List prefixes are matched literally (e.g. "original/" keeps its slash).
        $prefix = $prefixOption === null ? '' : ltrim((string)$prefixOption, '/');
        if (preg_match('/[\x00-\x1f\x7f]/', $prefix)) {
            throw new GateException('prefix must not contain control characters', 2);
        }
    } else {
        $prefix = $prefixOption === null ? '' : normalize_prefix((string)$prefixOption);
    }

    if ($readOnly) {
        $key = $opts['key'];
        if ($key !== null) {
            $key = validate_key((string)$key);
        }
        if ($key === null && $prefix === '') {
            throw new GateException('--read-only requires --key <existing-key> or --prefix <existing-prefix>', 2);
        }
    } else {
        if ($opts['key'] !== null) {
            throw new GateException('--key is only valid with --read-only', 2);
        }
        if ($prefix === '') {
            $prefix = 'hmcc-storage-gate/' . bin2hex(random_bytes(6));
        }
        $key = $prefix . '/probe-' . bin2hex(random_bytes(8)) . '.bin';
    }

    $portSuffix = '';
    if ($endpointParts['port'] !== null) {
        $isDefault = ($endpointParts['scheme'] === 'https' && $endpointParts['port'] === 443)
            || ($endpointParts['scheme'] === 'http' && $endpointParts['port'] === 80);
        if (!$isDefault) {
            $portSuffix = ':' . $endpointParts['port'];
        }
    }
    $endpointHost = $endpointParts['host'] . $portSuffix;
    if ($style === 'virtual') {
        $requestHost = $bucket . '.' . $endpointHost;
    } else {
        $requestHost = $endpointHost;
    }
    $endpointUrl = $endpointParts['scheme'] . '://' . $endpointHost;

    return [
        'endpoint_url' => $endpointUrl,
        'scheme' => $endpointParts['scheme'],
        'endpoint_host' => $endpointParts['host'],
        'endpoint_port' => $endpointParts['port'],
        'loopback' => $endpointParts['loopback'],
        'request_host' => $requestHost,
        'addressing_style' => $style,
        'region' => $region,
        'bucket' => $bucket,
        'access_key' => $accessKey,
        'secret_key' => $secretKey,
        'prefix' => $prefix,
        'key' => $key,
        'read_only' => $readOnly,
        'keep' => (bool)$opts['keep'],
        'verify_read_only_denied' => (bool)$opts['verify_read_only_denied'],
        'timeout' => $timeout,
    ];
}

/** @param array<string, mixed> $cfg */
function public_config(array $cfg): array
{
    return [
        'mode' => $cfg['read_only'] ? 'read-only' : 'write',
        'endpoint' => $cfg['endpoint_url'],
        'addressing_style' => $cfg['addressing_style'],
        'region' => $cfg['region'],
        'bucket' => $cfg['bucket'],
        'prefix' => $cfg['prefix'],
        'key' => $cfg['key'],
        'keep_test_object' => $cfg['keep'],
        'verify_read_only_denied' => $cfg['verify_read_only_denied'],
        'timeout_s' => $cfg['timeout'],
        'credentials' => [
            'access_key' => 'present (redacted)',
            'secret_key' => 'present (redacted)',
        ],
        'php' => [
            'version' => PHP_VERSION,
            'curl_loaded' => function_exists('curl_init'),
            'openssl_loaded' => extension_loaded('openssl'),
            'simplexml_loaded' => function_exists('simplexml_load_string'),
        ],
    ];
}

function encode_segment(string $segment): string
{
    return rawurlencode($segment);
}

/** @param list<string> $segments */
function canonical_uri(array $segments): string
{
    if ($segments === []) {
        return '/';
    }
    return '/' . implode('/', array_map('encode_segment', $segments));
}

/** @param array<string, string> $query */
function canonical_query(array $query): string
{
    if ($query === []) {
        return '';
    }
    $pairs = [];
    foreach ($query as $name => $value) {
        $pairs[] = [encode_segment((string)$name), encode_segment((string)$value)];
    }
    usort($pairs, static function (array $a, array $b): int {
        $byName = strcmp($a[0], $b[0]);
        return $byName !== 0 ? $byName : strcmp($a[1], $b[1]);
    });
    $parts = [];
    foreach ($pairs as $pair) {
        $parts[] = $pair[0] . '=' . $pair[1];
    }
    return implode('&', $parts);
}

/**
 * Sign a request with AWS Signature Version 4 (service s3).
 *
 * @param array<string, string> $headers lowercase header names => values;
 *        must include host, x-amz-content-sha256 and x-amz-date.
 * @return array<string, string>
 */
function sigv4_sign(
    string $method,
    string $canonicalUri,
    string $canonicalQuery,
    array $headers,
    string $payloadHash,
    string $region,
    string $service,
    string $accessKey,
    string $secretKey,
    string $amzDate
): array {
    $normalized = [];
    foreach ($headers as $name => $value) {
        $lower = strtolower((string)$name);
        if ($lower === 'authorization') {
            continue;
        }
        $normalized[$lower] = trim((string)preg_replace('/\s+/', ' ', trim((string)$value)));
    }
    if (!isset($normalized['host'], $normalized['x-amz-content-sha256'], $normalized['x-amz-date'])) {
        throw new GateException('internal signing error: missing required headers', 2);
    }
    ksort($normalized);
    $canonicalHeaders = '';
    foreach ($normalized as $name => $value) {
        $canonicalHeaders .= $name . ':' . $value . "\n";
    }
    $signedHeaders = implode(';', array_keys($normalized));
    $canonicalRequest = strtoupper($method) . "\n"
        . $canonicalUri . "\n"
        . $canonicalQuery . "\n"
        . $canonicalHeaders . "\n"
        . $signedHeaders . "\n"
        . $payloadHash;
    $date = substr($amzDate, 0, 8);
    $scope = $date . '/' . $region . '/' . $service . '/aws4_request';
    $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
    $kDate = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', $service, $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);
    $authorization = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope
        . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
    return [
        'authorization' => $authorization,
        'signed_headers' => $signedHeaders,
        'canonical_request' => $canonicalRequest,
        'canonical_request_sha256' => hash('sha256', $canonicalRequest),
        'string_to_sign' => $stringToSign,
        'signature' => $signature,
        'scope' => $scope,
        'headers' => $normalized,
    ];
}

/**
 * Perform one signed S3 HTTP request.
 *
 * @param array<string, mixed> $cfg
 * @param array<string, string> $query
 * @param array<string, mixed> $options stream_hash (bool): hash response
 *        chunks with SHA-256 without retaining body; max_response_bytes (int,
 *        default 16 MiB) caps non-streamed response buffering.
 * @return array<string, mixed>
 */
function s3_http(
    array $cfg,
    string $method,
    string $key,
    array $query = [],
    ?string $body = null,
    array $extraHeaders = [],
    array $options = []
): array {
    $method = strtoupper($method);
    $streamHash = !empty($options['stream_hash']);
    $maxResponseBytes = (int)($options['max_response_bytes'] ?? (16 * 1024 * 1024));
    if ($maxResponseBytes < 1) {
        throw new GateException('internal error: max_response_bytes must be positive', 2);
    }
    $payloadHash = $body === null ? EMPTY_SHA256 : hash('sha256', $body);
    $amzDate = gmdate('Ymd\THis\Z');

    $keySegments = $key === '' ? [] : explode('/', $key);
    $segments = $cfg['addressing_style'] === 'virtual'
        ? $keySegments
        : array_merge([$cfg['bucket']], $keySegments);
    $uri = canonical_uri($segments);
    $queryString = canonical_query($query);

    $headers = [
        'host' => $cfg['request_host'],
        'x-amz-content-sha256' => $payloadHash,
        'x-amz-date' => $amzDate,
    ];
    foreach ($extraHeaders as $name => $value) {
        $headers[strtolower($name)] = (string)$value;
    }
    $signed = sigv4_sign(
        $method,
        $uri,
        $queryString,
        $headers,
        $payloadHash,
        $cfg['region'],
        's3',
        $cfg['access_key'],
        $cfg['secret_key'],
        $amzDate
    );

    $url = $cfg['scheme'] . '://' . $cfg['request_host'] . $uri
        . ($queryString !== '' ? '?' . $queryString : '');

    $curlHeaders = [
        'Host: ' . $cfg['request_host'],
        'x-amz-content-sha256: ' . $payloadHash,
        'x-amz-date: ' . $amzDate,
        'Authorization: ' . $signed['authorization'],
    ];
    foreach ($extraHeaders as $name => $value) {
        $curlHeaders[] = strtolower($name) . ': ' . $value;
    }

    $responseHeaders = [];
    $status = 0;
    $responseBody = '';
    $responsePrefix = '';
    $responseBytes = 0;
    $responseTooLarge = false;
    $streamContext = $streamHash ? hash_init('sha256') : null;
    $ch = curl_init();
    if ($ch === false) {
        throw new GateException('could not initialize PHP curl', 1);
    }
    $timeoutMs = (int)ceil($cfg['timeout']);
    $writeFn = static function ($handle, string $chunk) use (
        &$responseBody,
        &$responsePrefix,
        &$responseBytes,
        &$responseTooLarge,
        $streamHash,
        $streamContext,
        $maxResponseBytes
    ): int {
        $length = strlen($chunk);
        if ($streamHash) {
            hash_update($streamContext, $chunk);
            $responseBytes += $length;
            // Keep a small prefix only for error-body diagnostics (e.g. XML 404/403).
            $remaining = 65536 - strlen($responsePrefix);
            if ($remaining > 0) {
                $responsePrefix .= substr($chunk, 0, $remaining);
            }
            return $length;
        }
        if ($responseBytes + $length > $maxResponseBytes) {
            $responseTooLarge = true;
            return 0; // abort transfer instead of buffering unbounded response
        }
        $responseBytes += $length;
        $responseBody .= $chunk;
        return $length;
    };
    $options = [
        CURLOPT_URL => $url,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        // Never route signed requests through ambient HTTP(S)_PROXY env vars.
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT => $timeoutMs,
        CURLOPT_CONNECTTIMEOUT => min(10, $timeoutMs),
        CURLOPT_HTTPHEADER => $curlHeaders,
        CURLOPT_WRITEFUNCTION => $writeFn,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders, &$status): int {
            $length = strlen($line);
            $trimmed = trim($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $trimmed, $matches)) {
                $status = (int)$matches[1];
                $responseHeaders = [];
            } elseif (str_contains($trimmed, ':')) {
                [$name, $value] = explode(':', $trimmed, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
            return $length;
        },
    ];
    if ($method === 'HEAD') {
        $options[CURLOPT_NOBODY] = true;
    }
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $options);

    $started = hrtime(true);
    $execResult = curl_exec($ch);
    $latencyMs = (hrtime(true) - $started) / 1_000_000;
    $errno = curl_errno($ch);
    $error = $errno !== 0 ? curl_error($ch) : '';
    if ($responseTooLarge) {
        $error = 'response exceeded max_response_bytes limit (' . $maxResponseBytes . ' bytes)';
    }
    unset($ch);

    if ($execResult === false && $responseBytes === 0 && $responseBody === '' && !$streamHash) {
        $responseBody = '';
    }
    $responseSha = $streamHash
        ? hash_final($streamContext)
        : hash('sha256', $responseBody);
    $bodyForResult = $streamHash
        ? ($status >= 400 ? $responsePrefix : '')
        : $responseBody;
    $requestId = $responseHeaders['x-amz-request-id'] ?? null;
    return [
        'status' => $status,
        'headers' => $responseHeaders,
        'body' => $bodyForResult,
        'response_sha256' => $responseSha,
        'response_bytes' => $responseBytes,
        'streamed' => $streamHash,
        'latency_ms' => round($latencyMs, 2),
        'curl_errno' => $errno,
        'curl_error' => $error,
        'request_id' => $requestId,
        'method' => $method,
        'key' => $key,
        'bytes_sent' => $body === null ? 0 : strlen($body),
    ];
}

function xml_text(string $xml, string $tag): ?string
{
    if (trim($xml) === '' || !function_exists('simplexml_load_string')) {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    $parsed = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($parsed === false) {
        return null;
    }
    $nodes = $parsed->xpath('//*[local-name()="' . $tag . '"]');
    if ($nodes === false || $nodes === []) {
        return null;
    }
    return trim((string)$nodes[0]);
}

/** @return list<string>|null null on XML parse failure */
function xml_list_keys(string $xml): ?array
{
    if (trim($xml) === '' || !function_exists('simplexml_load_string')) {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    $parsed = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($parsed === false) {
        return null;
    }
    $nodes = $parsed->xpath('//*[local-name()="Contents"]/*[local-name()="Key"]');
    if ($nodes === false) {
        return null;
    }
    $keys = [];
    foreach ($nodes as $node) {
        $keys[] = (string)$node;
    }
    return $keys;
}

/** @param array<string, mixed> $resp */
function describe_error(array $resp, array $secrets): string
{
    if (($resp['curl_errno'] ?? 0) !== 0) {
        return redact('transport error #' . $resp['curl_errno'] . ': ' . (string)$resp['curl_error'], $secrets);
    }
    $status = (int)($resp['status'] ?? 0);
    $body = (string)($resp['body'] ?? '');
    $code = xml_text($body, 'Code');
    $message = xml_text($body, 'Message');
    $requestId = xml_text($body, 'RequestId') ?? ($resp['headers']['x-amz-request-id'] ?? null);
    if ($code !== null || $message !== null) {
        $detail = 'HTTP ' . $status;
        if ($code !== null) {
            $detail .= ' ' . $code;
        }
        if ($message !== null) {
            $detail .= ': ' . $message;
        }
        if ($requestId !== null && $requestId !== '') {
            $detail .= ' (request_id=' . $requestId . ')';
        }
        return redact($detail, $secrets);
    }
    $detail = 'HTTP ' . $status;
    if ($requestId !== null && $requestId !== '') {
        $detail .= ' (request_id=' . $requestId . ')';
    }
    if ($body !== '') {
        $detail .= ' (non-XML error body, ' . strlen($body) . ' bytes)';
    }
    return redact($detail, $secrets);
}

/**
 * Record one operation in the evidence log.
 *
 * @param list<array<string, mixed>> $ops
 * @param array<string, mixed> $resp
 * @param int|list<int> $expected
 * @param array<string, mixed> $fields
 * @return array<string, mixed> updated response (with 'ok' = bool)
 */
function record_op(
    array &$ops,
    string $name,
    array $resp,
    int|array $expected,
    array $cfg,
    array $fields = []
): bool {
    $expectedList = is_array($expected) ? array_values($expected) : [$expected];
    $status = (int)$resp['status'];
    $ok = $resp['curl_errno'] === 0 && in_array($status, $expectedList, true);
    $entry = [
        'name' => $name,
        'ok' => $ok,
        'method' => $resp['method'],
        'expected_status' => implode('|', array_map('strval', $expectedList)),
        'http_status' => $status,
        'latency_ms' => $resp['latency_ms'],
        'bytes_sent' => $resp['bytes_sent'],
        'bytes_received' => (int)($resp['response_bytes'] ?? strlen($resp['body'])),
        'request_id' => $resp['request_id'],
        'key' => $resp['key'] !== '' ? $resp['key'] : null,
    ];
    foreach ($fields as $field => $value) {
        if ($value !== null && $value !== '') {
            $entry[$field] = $value;
        }
    }
    if (!$ok) {
        $entry['error'] = describe_error($resp, [$cfg['access_key'], $cfg['secret_key']]);
    }
    $ops[] = $entry;
    return $ok;
}

/**
 * @param list<array<string, mixed>> $checks
 */
function add_check(array &$checks, string $name, bool $ok, string $detail = ''): void
{
    $entry = ['name' => $name, 'ok' => $ok];
    if (!$ok && $detail !== '') {
        $entry['detail'] = $detail;
    }
    $checks[] = $entry;
    if (!$ok) {
        throw new GateException($detail !== '' ? "$name: $detail" : "check failed: $name", 1, $entry);
    }
}

/** @return array<string, mixed> */
function base_result(array $cfg, string $mode): array
{
    return [
        'tool' => TOOL_NAME,
        'version' => TOOL_VERSION,
        'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'mode' => $mode,
        'pass' => false,
        'config' => public_config($cfg),
        'operations' => [],
        'checks' => [],
    ];
}

function finalize_result(array $result): array
{
    $ops = $result['operations'];
    $checks = $result['checks'];
    $failedOps = 0;
    $totalLatency = 0.0;
    foreach ($ops as $op) {
        if (!$op['ok']) {
            $failedOps++;
        }
        $totalLatency += (float)$op['latency_ms'];
    }
    $failedChecks = 0;
    foreach ($checks as $check) {
        if (!$check['ok']) {
            $failedChecks++;
        }
    }
    if (empty($result['error'])) {
        $result['pass'] = $failedOps === 0
            && $failedChecks === 0
            && ($ops !== [] || ($result['mode'] ?? '') === 'dry-run');
    }
    $result['summary'] = [
        'operations' => count($ops),
        'failed_operations' => $failedOps,
        'checks' => count($checks),
        'failed_checks' => $failedChecks,
        'total_latency_ms' => round($totalLatency, 2),
    ];
    return $result;
}

/** @return array<string, mixed> */
function run_write_mode(array $cfg): array
{
    $result = base_result($cfg, 'write');
    $ops = &$result['operations'];
    $checks = &$result['checks'];
    $key = $cfg['key'];
    $payload = 'hmcc-storage-gate probe ' . bin2hex(random_bytes(16)) . ' ' . gmdate('c') . "\n";
    $payloadSha = hash('sha256', $payload);
    $payloadMd5 = md5($payload);
    $result['probe'] = [
        'payload_bytes' => strlen($payload),
        'payload_sha256' => $payloadSha,
        'payload_md5' => $payloadMd5,
    ];

    $created = false;
    $deleteOk = false;
    $postDeleteOk = false;
    $failure = null;
    $cleanupAttempted = false;
    $cleanupOk = null;
    $putAmbiguous = false;
    if ($cfg['keep']) {
        // Make the retained key visible even if an early operation fails.
        $result['retained_key'] = $key;
        $result['note'] = '--keep/--no-delete set: delete step skipped; probe object will be retained if PUT created it — remove manually after review';
    }

    try {
        // 1. PutObject
        $put = s3_http($cfg, 'PUT', $key, [], $payload, ['content-type' => 'application/octet-stream']);
        $putStatus = (int)$put['status'];
        $putEtag = $put['headers']['etag'] ?? null;
        $putOk = record_op($ops, 'PutObject', $put, 200, $cfg, [
            'content_type' => 'application/octet-stream',
            'etag' => $putEtag,
        ]);
        if (!$putOk) {
            // A timed-out / transport-interrupted / 5xx / unexpected 2xx PUT may
            // still have created the object; best-effort cleanup the random probe
            // key in finally (unless --keep). Plain 4xx responses normally did not
            // create it, so do not issue a pointless DELETE for those.
            $putAmbiguous = $put['curl_errno'] !== 0
                || $putStatus === 0
                || $putStatus === 408
                || $putStatus >= 500
                || ($putStatus >= 200 && $putStatus < 300);
            if ($putAmbiguous) {
                $result['put_ambiguous'] = true;
            }
            throw new GateException('PutObject failed: ' . describe_error($put, [$cfg['access_key'], $cfg['secret_key']]), 1);
        }
        $created = true;
        add_check($checks, 'put_etag_present', $putEtag !== null && $putEtag !== '', 'PutObject must return an ETag');
        $putEtagNormalized = trim((string)$putEtag, "\" ");

        // 2. HeadObject: length + ETag
        $head = s3_http($cfg, 'HEAD', $key);
        $headLen = $head['headers']['content-length'] ?? null;
        $headEtag = $head['headers']['etag'] ?? null;
        $headOk = record_op($ops, 'HeadObject', $head, 200, $cfg, [
            'content_length' => $headLen,
            'etag' => $headEtag,
        ]);
        if (!$headOk) {
            throw new GateException('HeadObject failed: ' . describe_error($head, [$cfg['access_key'], $cfg['secret_key']]), 1);
        }
        add_check(
            $checks,
            'head_content_length',
            $headLen !== null && ctype_digit((string)$headLen) && (int)$headLen === strlen($payload),
            'expected ' . strlen($payload) . ' bytes, got ' . var_export($headLen, true)
        );
        add_check(
            $checks,
            'head_etag_matches_put',
            $headEtag !== null && trim((string)$headEtag, "\" ") === $putEtagNormalized,
            'HeadObject ETag must match PutObject ETag'
        );

        // 3. GetObject: SHA-256 byte comparison
        $get = s3_http($cfg, 'GET', $key);
        $getSha = hash('sha256', $get['body']);
        $getOk = record_op($ops, 'GetObject', $get, 200, $cfg, [
            'sha256' => $getSha,
            'content_length' => $get['headers']['content-length'] ?? null,
        ]);
        if (!$getOk) {
            throw new GateException('GetObject failed: ' . describe_error($get, [$cfg['access_key'], $cfg['secret_key']]), 1);
        }
        add_check(
            $checks,
            'get_sha256_matches_put',
            $get['body'] === $payload && hash_equals($payloadSha, $getSha),
            'GetObject bytes/SHA-256 differ from uploaded payload'
        );

        // 4. Range GET (partial read)
        $rangeLength = min(16, strlen($payload));
        $range = s3_http($cfg, 'GET', $key, [], null, ['range' => 'bytes=0-' . ($rangeLength - 1)]);
        $rangeOk = record_op($ops, 'RangeGetObject', $range, 206, $cfg, [
            'content_range' => $range['headers']['content-range'] ?? null,
            'sha256' => hash('sha256', $range['body']),
        ]);
        if (!$rangeOk) {
            throw new GateException('Range GET failed: ' . describe_error($range, [$cfg['access_key'], $cfg['secret_key']]), 1);
        }
        add_check(
            $checks,
            'range_get_matches_prefix',
            $range['body'] === substr($payload, 0, $rangeLength),
            'Range GET body must match first ' . $rangeLength . ' payload bytes'
        );

        // 5. ListObjectsV2 contains the probe key
        $list = s3_http($cfg, 'GET', '', ['list-type' => '2', 'max-keys' => '1000', 'prefix' => $key]);
        $keys = xml_list_keys($list['body']);
        $listOk = record_op($ops, 'ListObjectsV2', $list, 200, $cfg, [
            'list_prefix' => $key,
            'keys_returned' => $keys === null ? null : count($keys),
            'key_found' => $keys === null ? null : in_array($key, $keys, true),
        ]);
        if (!$listOk) {
            throw new GateException('ListObjectsV2 failed: ' . describe_error($list, [$cfg['access_key'], $cfg['secret_key']]), 1);
        }
        add_check($checks, 'list_xml_parsed', $keys !== null, 'ListObjectsV2 response is not valid XML');
        add_check($checks, 'list_contains_key', in_array($key, $keys, true), 'ListObjectsV2 did not return the probe key');

        // 6. DeleteObject + verify HEAD/GET now return 404
        if (!$cfg['keep']) {
            $delete = s3_http($cfg, 'DELETE', $key);
            $deleteOpOk = record_op($ops, 'DeleteObject', $delete, [200, 204], $cfg);
            if (!$deleteOpOk) {
                throw new GateException('DeleteObject failed: ' . describe_error($delete, [$cfg['access_key'], $cfg['secret_key']]), 1);
            }
            $deleteOk = true;

            $headAfter = s3_http($cfg, 'HEAD', $key);
            $headAfterOk = record_op($ops, 'HeadObjectAfterDelete', $headAfter, 404, $cfg);
            $getAfter = s3_http($cfg, 'GET', $key);
            $getAfterOk = record_op($ops, 'GetObjectAfterDelete', $getAfter, 404, $cfg);
            add_check($checks, 'post_delete_head_404', $headAfterOk, 'HeadObject after delete must return HTTP 404');
            add_check($checks, 'post_delete_get_404', $getAfterOk, 'GetObject after delete must return HTTP 404');
            $deleteOk = $deleteOk && $headAfterOk && $getAfterOk;
            $postDeleteOk = true;
        }
    } catch (Throwable $e) {
        $failure = $e;
    } finally {
        if (($created || $putAmbiguous) && !$cfg['keep'] && !($deleteOk && $postDeleteOk)) {
            $cleanupAttempted = true;
            $result['cleanup_reason'] = $created ? 'failure_after_put' : 'ambiguous_put';
            try {
                $cleanup = s3_http($cfg, 'DELETE', $key);
                $cleanupOk = record_op($ops, 'CleanupDeleteObject', $cleanup, [200, 204], $cfg);
                if (!$cleanupOk) {
                    $result['cleanup_error'] = describe_error($cleanup, [$cfg['access_key'], $cfg['secret_key']]);
                    $result['retained_key'] = $key;
                }
            } catch (Throwable $cleanupError) {
                $cleanupOk = false;
                $result['cleanup_error'] = redact($cleanupError->getMessage(), [$cfg['access_key'], $cfg['secret_key']]);
                $result['retained_key'] = $key;
            }
            $result['cleanup_attempted'] = true;
            $result['cleanup_ok'] = $cleanupOk;
        }
    }

    if ($failure !== null) {
        $result['error'] = redact($failure->getMessage(), [$cfg['access_key'], $cfg['secret_key']]);
    }
    if ($cleanupAttempted) {
        $result['cleanup_attempted'] = true;
        $result['cleanup_ok'] = $cleanupOk;
    }
    return finalize_result($result);
}

/** @return array<string, mixed> */
function run_read_only_mode(array $cfg): array
{
    $result = base_result($cfg, 'read-only');
    $ops = &$result['operations'];
    $checks = &$result['checks'];
    $secrets = [$cfg['access_key'], $cfg['secret_key']];
    $failure = null;
    $targetKey = $cfg['key'];

    try {
        // 1. ListObjectsV2 (prefix or single-object permission check)
        $query = ['list-type' => '2', 'max-keys' => $targetKey === null ? '5' : '1'];
        if ($cfg['prefix'] !== '') {
            $query['prefix'] = $cfg['prefix'];
        }
        $list = s3_http($cfg, 'GET', '', $query);
        $keys = xml_list_keys($list['body']);
        $listOk = record_op($ops, 'ListObjectsV2', $list, 200, $cfg, [
            'list_prefix' => $cfg['prefix'],
            'keys_returned' => $keys === null ? null : count($keys),
        ]);
        if (!$listOk) {
            throw new GateException('ListObjectsV2 failed: ' . describe_error($list, $secrets), 1);
        }
        add_check($checks, 'list_xml_parsed', $keys !== null, 'ListObjectsV2 response is not valid XML');
        if ($targetKey === null) {
            if ($keys === []) {
                throw new GateException('no objects found under prefix ' . var_export($cfg['prefix'], true), 1);
            }
            $targetKey = $keys[0];
            add_check($checks, 'discovered_key', true, 'discovered key: ' . $targetKey);
        }
        $result['target_key'] = $targetKey;

        // 2. HeadObject on existing original
        $head = s3_http($cfg, 'HEAD', $targetKey);
        $headLen = $head['headers']['content-length'] ?? null;
        $headEtag = $head['headers']['etag'] ?? null;
        $headOk = record_op($ops, 'HeadObject', $head, 200, $cfg, [
            'content_length' => $headLen,
            'etag' => $headEtag,
        ]);
        if (!$headOk) {
            throw new GateException('HeadObject failed: ' . describe_error($head, $secrets), 1);
        }
        add_check(
            $checks,
            'head_content_length_present',
            $headLen !== null && ctype_digit((string)$headLen),
            'HeadObject must return a numeric Content-Length'
        );

        // 3. GetObject full read (streamed into SHA-256; never buffers large originals)
        $get = s3_http($cfg, 'GET', $targetKey, [], null, [], ['stream_hash' => true]);
        $getSha = (string)($get['response_sha256'] ?? '');
        $getLen = (int)($get['response_bytes'] ?? 0);
        $getOk = record_op($ops, 'GetObject', $get, 200, $cfg, [
            'sha256' => $getSha,
            'streamed_hash' => 'sha256',
            'content_length' => $get['headers']['content-length'] ?? null,
        ]);
        if (!$getOk) {
            throw new GateException('GetObject failed: ' . describe_error($get, $secrets), 1);
        }
        add_check(
            $checks,
            'get_length_matches_head',
            $headLen !== null && $getLen === (int)$headLen,
            'GetObject byte length must match HeadObject Content-Length'
        );

        // 4. Read-only credential denial probes (random non-existent gate key)
        if ($cfg['verify_read_only_denied']) {
            $probeKey = 'hmcc-storage-gate/ro-probe-' . bin2hex(random_bytes(8)) . '.bin';
            $putProbe = s3_http(
                $cfg,
                'PUT',
                $probeKey,
                [],
                "hmcc read-only denial probe\n",
                ['content-type' => 'application/octet-stream']
            );
            $putDenied = $putProbe['curl_errno'] === 0 && (int)$putProbe['status'] === 403;
            record_op($ops, 'ReadOnlyPutDeniedProbe', $putProbe, 403, $cfg, [
                'probe_key' => $probeKey,
                'probe_object_created' => $putProbe['curl_errno'] === 0 && (int)$putProbe['status'] >= 200 && (int)$putProbe['status'] < 300,
            ]);
            if (!$putDenied) {
                $critical = '';
                if ($putProbe['curl_errno'] === 0 && (int)$putProbe['status'] >= 200 && (int)$putProbe['status'] < 300) {
                    $critical = 'CRITICAL: read-only credential created probe object ' . $probeKey
                        . '; script did NOT delete it in read-only mode. Remove it manually and revoke/replace the key.';
                }
                add_check(
                    $checks,
                    'read_only_put_denied',
                    false,
                    $critical !== '' ? $critical : 'expected HTTP 403, got ' . describe_error($putProbe, $secrets)
                );
            } else {
                add_check($checks, 'read_only_put_denied', true, 'PUT returned HTTP 403 as expected');
            }

            // The probe key was never created (PUT was 403); DELETE it expecting 403.
            $deleteProbe = s3_http($cfg, 'DELETE', $probeKey);
            $deleteDenied = $deleteProbe['curl_errno'] === 0 && (int)$deleteProbe['status'] === 403;
            record_op($ops, 'ReadOnlyDeleteDeniedProbe', $deleteProbe, 403, $cfg, [
                'probe_key' => $probeKey,
            ]);
            if (!$deleteDenied) {
                add_check(
                    $checks,
                    'read_only_delete_denied',
                    false,
                    'expected HTTP 403 for DELETE of non-existent probe key, got ' . describe_error($deleteProbe, $secrets)
                );
            } else {
                add_check($checks, 'read_only_delete_denied', true, 'DELETE returned HTTP 403 as expected');
            }
        } else {
            $result['note'] = '--no-verify-read-only-denied set: write/delete denial was NOT verified';
            $result['write_denied_probe'] = 'skipped';
        }
    } catch (Throwable $e) {
        $failure = $e;
    }

    if ($failure !== null) {
        $result['error'] = redact($failure->getMessage(), $secrets);
    }
    return finalize_result($result);
}

/**
 * @return array<string, mixed>
 */
function output_dry_run(array $cfg): array
{
    $result = base_result($cfg, 'dry-run');
    $result['pass'] = true;
    $result['config']['addressing_style'] = $cfg['addressing_style'];
    $result['planned'] = $cfg['read_only']
        ? [
            'operations' => $cfg['verify_read_only_denied']
                ? ['ListObjectsV2', 'HeadObject', 'GetObject', 'ReadOnlyPutDeniedProbe', 'ReadOnlyDeleteDeniedProbe']
                : ['ListObjectsV2', 'HeadObject', 'GetObject'],
            'key' => $cfg['key'],
            'prefix' => $cfg['prefix'],
        ]
        : [
            'operations' => $cfg['keep']
                ? ['PutObject', 'HeadObject', 'GetObject', 'RangeGetObject', 'ListObjectsV2']
                : ['PutObject', 'HeadObject', 'GetObject', 'RangeGetObject', 'ListObjectsV2', 'DeleteObject', 'HeadObjectAfterDelete', 'GetObjectAfterDelete'],
            'probe_key' => $cfg['key'],
            'prefix' => $cfg['prefix'],
            'keep' => $cfg['keep'],
        ];
    return finalize_result($result);
}

function expect_throws(callable $fn): bool
{
    try {
        $fn();
        return false;
    } catch (GateException) {
        return true;
    }
}

function sigv4_self_test_checks(array &$checks): void
{
    // Public AWS SigV4 documentation test vector (GET Object):
    // https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html
    $headers = [
        'host' => 'examplebucket.s3.amazonaws.com',
        'range' => 'bytes=0-9',
        'x-amz-content-sha256' => EMPTY_SHA256,
        'x-amz-date' => '20130524T000000Z',
    ];
    $signed = sigv4_sign(
        'GET',
        '/test.txt',
        '',
        $headers,
        EMPTY_SHA256,
        'us-east-1',
        's3',
        'AKIAIOSFODNN7EXAMPLE',
        'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        '20130524T000000Z'
    );
    add_check(
        $checks,
        'sigv4_aws_get_object_vector',
        hash_equals('7344ae5b7ee6c3e7e6b0fe0640412a37625d1fbfff95c48bbb2dc43964946972', $signed['canonical_request_sha256'])
            && hash_equals('f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $signed['signature'])
            && $signed['signed_headers'] === 'host;range;x-amz-content-sha256;x-amz-date',
        'canonical request hash / signature / signed headers must match AWS documentation vector'
    );

    // Public AWS SigV4 documentation test vector (GET Bucket / ListObjects):
    $listHeaders = [
        'host' => 'examplebucket.s3.amazonaws.com',
        'x-amz-content-sha256' => EMPTY_SHA256,
        'x-amz-date' => '20130524T000000Z',
    ];
    $listSigned = sigv4_sign(
        'GET',
        '/',
        canonical_query(['max-keys' => '2', 'prefix' => 'J']),
        $listHeaders,
        EMPTY_SHA256,
        'us-east-1',
        's3',
        'AKIAIOSFODNN7EXAMPLE',
        'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        '20130524T000000Z'
    );
    add_check(
        $checks,
        'sigv4_aws_list_objects_vector',
        hash_equals('34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $listSigned['signature']),
        'ListObjects vector signature must match AWS documentation vector'
    );

    add_check(
        $checks,
        'uri_encoding_path',
        canonical_uri(['bucket', 'folder', 'a b+ü.jpg']) === '/bucket/folder/a%20b%2B%C3%BC.jpg',
        'segments must be RFC 3986 percent-encoded and preserve /'
    );
    add_check(
        $checks,
        'query_canonicalization',
        canonical_query(['prefix' => 'a b/', 'list-type' => '2', 'max-keys' => '1'])
            === 'list-type=2&max-keys=1&prefix=a%20b%2F',
        'query parameters must be encoded and sorted by key'
    );
    add_check(
        $checks,
        'virtual_host_canonical_uri',
        canonical_uri(['folder', 'photo 1.jpg']) === '/folder/photo%201.jpg',
        'virtual-host style excludes bucket from canonical URI'
    );

    $phpVersionOk = version_compare(PHP_VERSION, '8.1.0', '>=');
    add_check($checks, 'php_version', $phpVersionOk, 'PHP ' . PHP_VERSION . ' (requires >= 8.1 for readonly properties)');
    add_check($checks, 'curl_extension', function_exists('curl_init'), 'PHP curl extension is required');
    add_check($checks, 'hash_hmac', function_exists('hash_hmac'), 'PHP hash extension is required');
}

function self_test_config_checks(array &$checks): void
{
    $baseEnv = [
        'S3_ENDPOINT' => 'https://s3.ap-southeast-1.wasabisys.com',
        'S3_REGION' => 'ap-southeast-1',
        'S3_BUCKET' => 'hmcc-film-originals',
        'S3_ACCESS_KEY' => 'SELFTESTACCESSKEY',
        'S3_SECRET_KEY' => 'SELFTESTSECRETVALUE',
    ];
    $opts = default_opts();
    $cfg = resolve_config($opts, $baseEnv);
    add_check(
        $checks,
        'config_from_env',
        $cfg['endpoint_url'] === 'https://s3.ap-southeast-1.wasabisys.com'
            && $cfg['region'] === 'ap-southeast-1'
            && $cfg['bucket'] === 'hmcc-film-originals'
            && $cfg['addressing_style'] === 'path'
            && str_starts_with($cfg['key'], 'hmcc-storage-gate/')
            && str_ends_with($cfg['key'], '.bin'),
        'write-mode config must derive defaults and random gate prefix'
    );

    $overrideOpts = $opts;
    $overrideOpts['prefix'] = '/tenant/gate/';
    $overrideOpts['bucket'] = 'override-bucket';
    $overrideCfg = resolve_config($overrideOpts, $baseEnv);
    add_check(
        $checks,
        'config_cli_overrides',
        $overrideCfg['prefix'] === 'tenant/gate'
            && str_starts_with($overrideCfg['key'], 'tenant/gate/probe-')
            && $overrideCfg['bucket'] === 'override-bucket',
        'CLI options must override env and normalize prefix'
    );

    $publicJson = json_encode(public_config($cfg), JSON_UNESCAPED_SLASHES);
    add_check(
        $checks,
        'public_config_redacts_secrets',
        is_string($publicJson)
            && !str_contains($publicJson, 'SELFTESTACCESSKEY')
            && !str_contains($publicJson, 'SELFTESTSECRETVALUE')
            && !str_contains($publicJson, $cfg['secret_key']),
        'public config/evidence must not contain credentials'
    );

    $redacted = redact(
        'access=SELFTESTACCESSKEY secret=SELFTESTSECRETVALUE Authorization: AWS4-HMAC-SHA256 Credential=abc',
        ['SELFTESTACCESSKEY', 'SELFTESTSECRETVALUE']
    );
    add_check(
        $checks,
        'redaction',
        !str_contains($redacted, 'SELFTESTACCESSKEY')
            && !str_contains($redacted, 'SELFTESTSECRETVALUE')
            && !str_contains($redacted, 'Credential=abc'),
        'redaction must remove secrets and authorization material'
    );
    $utf8Text = str_repeat('é', 600) . 'SELFTESTSECRETVALUE';
    $utf8Redacted = redact($utf8Text, ['SELFTESTSECRETVALUE']);
    add_check(
        $checks,
        'redaction_utf8_truncation',
        !str_contains($utf8Redacted, 'SELFTESTSECRETVALUE')
            && preg_match('//u', $utf8Redacted) === 1
            && str_ends_with($utf8Redacted, '…'),
        'redaction must truncate UTF-8 safely without leaking secrets or invalid bytes'
    );

    add_check(
        $checks,
        'external_http_rejected',
        expect_throws(static function () use ($baseEnv, $opts): void {
            $env = $baseEnv;
            $env['S3_ENDPOINT'] = 'http://s3.ap-southeast-1.wasabisys.com';
            resolve_config($opts, $env);
        }),
        'plain HTTP must be rejected for external hosts'
    );
    add_check(
        $checks,
        'loopback_http_allowed',
        (static function () use ($baseEnv, $opts): bool {
            $env = $baseEnv;
            $env['S3_ENDPOINT'] = 'http://127.0.0.1:9000';
            $cfg = resolve_config($opts, $env);
            return $cfg['endpoint_url'] === 'http://127.0.0.1:9000';
        })(),
        'loopback HTTP is allowed for local mock tests'
    );
    add_check(
        $checks,
        'loopback_lookalike_host_rejected',
        expect_throws(static function () use ($baseEnv, $opts): void {
            $env = $baseEnv;
            $env['S3_ENDPOINT'] = 'http://127.example.com:9000';
            resolve_config($opts, $env);
        }),
        'plain HTTP must be rejected for hostnames that merely start with 127.'
    );
    add_check(
        $checks,
        'missing_config_rejected',
        expect_throws(static function () use ($opts): void {
            resolve_config($opts, []);
        }),
        'missing required env/values must fail configuration validation'
    );
    add_check(
        $checks,
        'read_only_requires_key_or_prefix',
        expect_throws(static function () use ($baseEnv): void {
            $ro = default_opts();
            $ro['read_only'] = true;
            resolve_config($ro, $baseEnv);
        }),
        'read-only mode must require --key or --prefix'
    );
    add_check(
        $checks,
        'read_only_key_config',
        (static function () use ($baseEnv): bool {
            $ro = default_opts();
            $ro['read_only'] = true;
            $ro['key'] = 'original/123_abcdef.jpg';
            $cfg = resolve_config($ro, $baseEnv);
            return $cfg['read_only'] === true
                && $cfg['key'] === 'original/123_abcdef.jpg'
                && $cfg['verify_read_only_denied'] === true;
        })(),
        'read-only config with --key must preserve key and enable denial probes'
    );
    add_check(
        $checks,
        'virtual_addressing_loopback_rejected',
        expect_throws(static function () use ($baseEnv): void {
            $env = $baseEnv;
            $env['S3_ENDPOINT'] = 'http://localhost:9000';
            $opts = default_opts();
            $opts['addressing_style'] = 'virtual';
            resolve_config($opts, $env);
        }),
        'virtual addressing with loopback/IP host must be rejected'
    );
    add_check(
        $checks,
        'credential_cli_flags_rejected',
        expect_throws(static function (): void {
            parse_args(['validate_object_storage.php', '--access-key', 'x']);
        }),
        'credentials must not be accepted as CLI flags'
    );
}

/** @return array<string, mixed> */
function run_self_test(bool $json): array
{
    $checks = [];
    $failure = null;
    try {
        sigv4_self_test_checks($checks);
        self_test_config_checks($checks);
    } catch (Throwable $e) {
        $failure = $e->getMessage();
    }
    $pass = $failure === null;
    foreach ($checks as $check) {
        if (!$check['ok']) {
            $pass = false;
        }
    }
    $result = [
        'tool' => TOOL_NAME,
        'version' => TOOL_VERSION,
        'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'mode' => 'self-test',
        'network' => false,
        'pass' => $pass,
        'checks' => $checks,
        'php' => [
            'version' => PHP_VERSION,
            'curl_loaded' => function_exists('curl_init'),
            'openssl_loaded' => extension_loaded('openssl'),
            'simplexml_loaded' => function_exists('simplexml_load_string'),
        ],
    ];
    if ($failure !== null) {
        $result['error'] = redact($failure, []);
    }
    return $result;
}

function print_human_result(array $result): void
{
    $mode = (string)($result['mode'] ?? 'unknown');
    $pass = !empty($result['pass']);
    if ($mode === 'self-test') {
        echo "== HMCC object storage validator — self-test ==\n";
        foreach ($result['checks'] as $check) {
            $status = !empty($check['ok']) ? 'PASS' : 'FAIL';
            $detail = isset($check['detail']) && $check['detail'] !== '' ? ' — ' . $check['detail'] : '';
            echo "[$status] {$check['name']}$detail\n";
        }
        echo 'PHP: ' . $result['php']['version']
            . ' curl=' . ($result['php']['curl_loaded'] ? 'loaded' : 'missing')
            . ' openssl=' . ($result['php']['openssl_loaded'] ? 'loaded' : 'missing')
            . "\n";
        if (!empty($result['error'])) {
            echo 'ERROR: ' . $result['error'] . "\n";
        }
        echo 'RESULT: ' . ($pass ? 'PASS' : 'FAIL') . " (offline self-test, no network)\n";
        return;
    }

    echo "== HMCC object storage validation gate ==\n";
    echo "mode: $mode\n";
    if ($mode === 'dry-run') {
        $cfg = $result['config'];
        echo 'endpoint: ' . $cfg['endpoint'] . "\n";
        echo 'region: ' . $cfg['region'] . '  bucket: ' . $cfg['bucket']
            . '  addressing: ' . $cfg['addressing_style'] . "\n";
        echo 'prefix: ' . ($cfg['prefix'] !== '' ? $cfg['prefix'] : '(none)') . "\n";
        if ($cfg['key'] !== null) {
            echo 'key: ' . $cfg['key'] . "\n";
        }
        echo "credentials: access_key=present (redacted), secret_key=present (redacted)\n";
        echo 'planned operations: ' . implode(', ', $result['planned']['operations'] ?? []) . "\n";
        echo "RESULT: PASS (configuration valid; dry-run made no network calls)\n";
        return;
    }
    $cfg = $result['config'];
    echo 'endpoint: ' . $cfg['endpoint'] . "\n";
    echo 'region: ' . $cfg['region'] . '  bucket: ' . $cfg['bucket']
        . '  addressing: ' . $cfg['addressing_style'] . "\n";
    echo 'prefix: ' . ($cfg['prefix'] !== '' ? $cfg['prefix'] : '(none)') . "\n";
    if (isset($result['target_key'])) {
        echo 'target_key: ' . $result['target_key'] . "\n";
    } elseif ($cfg['key'] !== null) {
        echo 'key: ' . $cfg['key'] . "\n";
    }
    echo "credentials: access_key=present (redacted), secret_key=present (redacted)\n\n";
    foreach ($result['operations'] as $op) {
        $status = !empty($op['ok']) ? 'PASS' : 'FAIL';
        $line = sprintf(
            '[%s] %-26s http=%s expected=%s latency=%.2fms',
            $status,
            $op['name'],
            $op['http_status'] !== 0 ? (string)$op['http_status'] : 'ERR',
            $op['expected_status'],
            $op['latency_ms']
        );
        if (!empty($op['key'])) {
            $line .= ' key=' . $op['key'];
        }
        if (!empty($op['sha256'])) {
            $line .= ' sha256=' . $op['sha256'];
        }
        if (!empty($op['request_id'])) {
            $line .= ' request_id=' . $op['request_id'];
        }
        if (isset($op['error'])) {
            $line .= ' error=' . $op['error'];
        }
        echo $line . "\n";
    }
    if ($result['checks'] !== []) {
        echo "\nchecks:\n";
        foreach ($result['checks'] as $check) {
            $status = !empty($check['ok']) ? 'PASS' : 'FAIL';
            $detail = isset($check['detail']) && $check['detail'] !== '' ? ' — ' . $check['detail'] : '';
            echo "[$status] {$check['name']}$detail\n";
        }
    }
    if (!empty($result['retained_key'])) {
        echo "\nretained_key (manual cleanup required): {$result['retained_key']}\n";
    }
    if (!empty($result['note'])) {
        echo 'note: ' . $result['note'] . "\n";
    }
    if (!empty($result['cleanup_attempted'])) {
        echo 'cleanup: attempted=' . (!empty($result['cleanup_ok']) ? 'ok' : 'failed') . "\n";
    }
    if (!empty($result['error'])) {
        echo 'ERROR: ' . $result['error'] . "\n";
    }
    $summary = $result['summary'] ?? [];
    echo "\nRESULT: " . ($pass ? 'PASS' : 'FAIL')
        . " (mode=$mode operations=" . ($summary['operations'] ?? 0)
        . ' failed_operations=' . ($summary['failed_operations'] ?? 0)
        . ' checks=' . ($summary['checks'] ?? 0)
        . ' failed_checks=' . ($summary['failed_checks'] ?? 0)
        . ' total_latency_ms=' . ($summary['total_latency_ms'] ?? 0) . ")\n";
}

function emit_json(array $payload): bool
{
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $encoded = json_encode($payload, $flags);
    if ($encoded === false) {
        $fallback = [
            'tool' => TOOL_NAME,
            'version' => TOOL_VERSION,
            'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'pass' => false,
            'error' => 'JSON encoding failed: ' . json_last_error_msg(),
        ];
        $encodedFallback = json_encode($fallback, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        echo ($encodedFallback !== false ? $encodedFallback : '{"pass":false,"error":"JSON encoding failed"}') . "\n";
        return false;
    }
    echo $encoded . "\n";
    return true;
}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $json = in_array('--json', $argv, true);
    $env = getenv();
    $env = is_array($env) ? $env : [];
    $secrets = [];
    foreach (['S3_ACCESS_KEY', 'S3_SECRET_KEY'] as $name) {
        $value = env_str($env, $name);
        if ($value !== null) {
            $secrets[] = $value;
        }
    }
    try {
        $opts = parse_args($argv);
        $json = (bool)$opts['json'];
        if ($opts['help']) {
            echo help_text();
            return 0;
        }
        if ($opts['self_test']) {
            $result = run_self_test($json);
            if ($json) {
                $jsonOk = emit_json($result);
            } else {
                print_human_result($result);
                $jsonOk = true;
            }
            return (!empty($result['pass']) && $jsonOk) ? 0 : 1;
        }
        $cfg = resolve_config($opts, $env);
        if ($opts['dry_run']) {
            $result = output_dry_run($cfg);
        } elseif ($cfg['read_only']) {
            $result = run_read_only_mode($cfg);
        } else {
            $result = run_write_mode($cfg);
        }
        if ($json) {
            $jsonOk = emit_json($result);
        } else {
            print_human_result($result);
            $jsonOk = true;
        }
        return (!empty($result['pass']) && $jsonOk) ? 0 : 1;
    } catch (GateException $e) {
        $message = redact($e->getMessage(), $secrets);
        if ($json) {
            $jsonOk = emit_json([
                'tool' => TOOL_NAME,
                'version' => TOOL_VERSION,
                'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'mode' => 'error',
                'pass' => false,
                'error' => $message,
            ]);
            return $jsonOk ? $e->exitCode : 1;
        }
        fwrite(STDERR, 'ERROR: ' . $message . "\n");
        return $e->exitCode;
    } catch (Throwable $e) {
        $message = redact($e->getMessage(), $secrets);
        if ($json) {
            emit_json([
                'tool' => TOOL_NAME,
                'version' => TOOL_VERSION,
                'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'mode' => 'error',
                'pass' => false,
                'error' => 'internal error: ' . $message,
            ]);
            return 1;
        }
        fwrite(STDERR, 'ERROR: internal error: ' . $message . "\n");
        return 1;
    }
}

exit(main($argv));
