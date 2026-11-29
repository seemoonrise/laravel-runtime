<?php

// Router for `php -S`: a local stand-in for every AWS endpoint a Moonrise worker or moonrise-env talks to, so tests
// never reach a real account. State lives in the directory named by FAKE_AWS_STATE:
//   creds.json   the container credentials it serves at GET /creds (default ASIAFAKEROLE)
//   ssm.json     parameter name => value for SSM GetParameters / GetParameter (POST /, X-Amz-Target)
//   ecs.json     {"mode": "ok"|"blocked", "busy_dir": "..."} for the ECS agent's PUT /agent/task-protection/v1/state
//   s3.json      "bucket/key" => {body (base64), headers} for S3 PutObject (PUT /{bucket}/{key}, path style): a
//                PUT with If-None-Match: * on an existing key gets 412 and changes nothing, and a PUT whose
//                x-amz-checksum-sha256 does not match its body gets 400 BadDigest, as S3 answers
//                HEAD /{bucket}/{key} answers 404 or the object's headers, its x-amz-checksum-sha256 only with
//                x-amz-checksum-mode: ENABLED, as S3 does
//   s3-denied.json  bucket => the operations (PutObject, HeadObject) refused with 403 AccessDenied
//   requests.jsonl  one line per request handled: what was asked and which access key signed it
// When the agent is asked to drop protection while a busy flock in busy_dir is held, it records a violation.

$state = (string) getenv('FAKE_AWS_STATE');
$method = $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = (string) file_get_contents('php://input');

/** @return array<string, mixed> */
function fake_state(string $state, string $file, array $default = []): array
{
    $path = "{$state}/{$file}";

    return is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : $default;
}

function fake_record(string $state, array $entry): void
{
    $entry['at'] = microtime(true);
    file_put_contents("{$state}/requests.jsonl", json_encode($entry).PHP_EOL, FILE_APPEND | LOCK_EX);
}

function fake_reply(int $status, array $body, string $type = 'application/json'): void
{
    http_response_code($status);
    header("Content-Type: {$type}");
    echo json_encode($body);
}

function fake_signing_key(): ?string
{
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

    return preg_match('#Credential=([^/]+)/#', $authorization, $matches) === 1 ? $matches[1] : null;
}

/** @return list<string> busy markers whose flock someone else holds right now */
function fake_held_busy_markers(?string $directory): array
{
    $held = [];

    foreach (glob(($directory ?? '/nonexistent').'/*.lock') ?: [] as $file) {
        $handle = fopen($file, 'c');

        if (flock($handle, LOCK_EX | LOCK_NB)) {
            flock($handle, LOCK_UN);
        } else {
            $held[] = basename($file);
        }

        fclose($handle);
    }

    return $held;
}

function fake_s3_error(int $status, string $code): void
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Error><Code>{$code}</Code><Message>{$code}</Message></Error>";
}

function fake_s3_put(string $state, string $bucket, string $key, string $body): void
{
    $headers = array_filter([
        'if-none-match' => $_SERVER['HTTP_IF_NONE_MATCH'] ?? null,
        'cache-control' => $_SERVER['HTTP_CACHE_CONTROL'] ?? null,
        'content-type' => $_SERVER['CONTENT_TYPE'] ?? null,
        'x-amz-checksum-sha256' => $_SERVER['HTTP_X_AMZ_CHECKSUM_SHA256'] ?? null,
        'x-amz-acl' => $_SERVER['HTTP_X_AMZ_ACL'] ?? null,
    ], fn (?string $value) => $value !== null);
    $objects = fake_state($state, 's3.json');
    $address = "{$bucket}/{$key}";
    $outcome = match (true) {
        fake_s3_denied($state, $bucket, 'PutObject') => 'denied',
        ($headers['if-none-match'] ?? null) === '*' && isset($objects[$address]) => 'precondition-failed',
        isset($headers['x-amz-checksum-sha256']) && $headers['x-amz-checksum-sha256'] !== base64_encode(hash('sha256', $body, true)) => 'bad-digest',
        default => 'stored',
    };

    fake_record($state, ['service' => 's3', 'operation' => 'PutObject', 'bucket' => $bucket, 'key' => $key, 'headers' => $headers, 'outcome' => $outcome, 'signedWith' => fake_signing_key()]);

    match ($outcome) {
        'denied' => fake_s3_error(403, 'AccessDenied'),
        'precondition-failed' => fake_s3_error(412, 'PreconditionFailed'),
        'bad-digest' => fake_s3_error(400, 'BadDigest'),
        'stored' => fake_s3_store($state, $objects, $address, $body, $headers),
    };
}

function fake_s3_denied(string $state, string $bucket, string $operation): bool
{
    return in_array($operation, (array) (fake_state($state, 's3-denied.json')[$bucket] ?? []), true);
}

function fake_s3_head(string $state, string $bucket, string $key): void
{
    $object = fake_state($state, 's3.json')["{$bucket}/{$key}"] ?? null;
    $withChecksum = strcasecmp($_SERVER['HTTP_X_AMZ_CHECKSUM_MODE'] ?? '', 'ENABLED') === 0;
    $outcome = match (true) {
        fake_s3_denied($state, $bucket, 'HeadObject') => 'denied',
        $object === null => 'not-found',
        default => 'found',
    };

    fake_record($state, ['service' => 's3', 'operation' => 'HeadObject', 'bucket' => $bucket, 'key' => $key, 'headers' => ['x-amz-checksum-mode' => $_SERVER['HTTP_X_AMZ_CHECKSUM_MODE'] ?? null], 'outcome' => $outcome, 'signedWith' => fake_signing_key()]);

    http_response_code(match ($outcome) {
        'denied' => 403,
        'not-found' => 404,
        'found' => 200,
    });

    if ($outcome === 'found' && $withChecksum && isset($object['headers']['x-amz-checksum-sha256'])) {
        header('x-amz-checksum-sha256: '.$object['headers']['x-amz-checksum-sha256']);
    }
}

/** @param array<string, mixed> $objects */
function fake_s3_store(string $state, array $objects, string $address, string $body, array $headers): void
{
    $objects[$address] = ['body' => base64_encode($body), 'headers' => $headers];
    file_put_contents("{$state}/s3.json", json_encode($objects, JSON_FORCE_OBJECT), LOCK_EX);

    http_response_code(200);
    header('ETag: "'.md5($body).'"');
}

if ($method === 'GET' && $path === '/creds') {
    fake_record($state, ['service' => 'credentials']);
    fake_reply(200, fake_state($state, 'creds.json', [
        'AccessKeyId' => 'ASIAFAKEROLE',
        'SecretAccessKey' => 'fake-secret',
        'Token' => 'fake-token',
        'Expiration' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    ]));

    return true;
}

if ($method === 'GET' && $path === '/metadata/task') {
    fake_reply(200, ['TaskARN' => 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-fake/0123456789abcdef']);

    return true;
}

if ($method === 'PUT' && $path === '/agent/task-protection/v1/state') {
    $wanted = (array) json_decode($body, true);
    $ecs = fake_state($state, 'ecs.json', ['mode' => 'ok']);
    $enabled = (bool) ($wanted['ProtectionEnabled'] ?? false);
    $held = $enabled ? [] : fake_held_busy_markers($ecs['busy_dir'] ?? null);

    fake_record($state, ['service' => 'ecs-agent', 'protection' => $enabled, 'minutes' => $wanted['ExpiresInMinutes'] ?? null, 'violation' => $held]);

    if (($ecs['mode'] ?? 'ok') === 'blocked') {
        fake_reply(200, ['failure' => ['Arn' => 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-fake/0123456789abcdef', 'Reason' => 'DEPLOYMENT_BLOCKED']]);

        return true;
    }

    fake_reply(200, ['protection' => [
        'ExpirationDate' => $enabled ? gmdate('Y-m-d\TH:i:s\Z', time() + 60 * (int) $wanted['ExpiresInMinutes']) : null,
        'ProtectionEnabled' => $enabled,
        'TaskArn' => 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-fake/0123456789abcdef',
    ]]);

    return true;
}

if ($method === 'PUT' && preg_match('#^/([^/]+)/(.+)$#', $path, $object) === 1) {
    fake_s3_put($state, $object[1], rawurldecode($object[2]), $body);

    return true;
}

if ($method === 'HEAD' && preg_match('#^/([^/]+)/(.+)$#', $path, $object) === 1) {
    fake_s3_head($state, $object[1], rawurldecode($object[2]));

    return true;
}

$target = $_SERVER['HTTP_X_AMZ_TARGET'] ?? '';
$request = (array) json_decode($body, true);
$parameters = fake_state($state, 'ssm.json');

if ($target === 'AmazonSSM.GetParameters') {
    $names = (array) ($request['Names'] ?? []);
    fake_record($state, ['service' => 'ssm', 'target' => $target, 'names' => $names, 'signedWith' => fake_signing_key()]);

    $found = array_values(array_filter($names, fn (string $name) => array_key_exists($name, $parameters)));
    fake_reply(200, [
        'Parameters' => array_map(fn (string $name) => ['Name' => $name, 'Type' => 'SecureString', 'Value' => $parameters[$name], 'Version' => 1], $found),
        'InvalidParameters' => array_values(array_diff($names, $found)),
    ], 'application/x-amz-json-1.1');

    return true;
}

if ($target === 'AmazonSSM.GetParameter') {
    $name = (string) ($request['Name'] ?? '');
    fake_record($state, ['service' => 'ssm', 'target' => $target, 'names' => [$name], 'signedWith' => fake_signing_key()]);

    array_key_exists($name, $parameters)
        ? fake_reply(200, ['Parameter' => ['Name' => $name, 'Type' => 'String', 'Value' => $parameters[$name], 'Version' => 1]], 'application/x-amz-json-1.1')
        : fake_reply(400, ['__type' => 'ParameterNotFound', 'message' => 'not found'], 'application/x-amz-json-1.1');

    return true;
}

fake_record($state, ['service' => 'unknown', 'method' => $method, 'path' => $path, 'target' => $target]);
fake_reply(404, ['message' => 'the fake AWS server does not know this request']);

return true;
