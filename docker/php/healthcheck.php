<?php

declare(strict_types=1);

if (! extension_loaded('pdo_pgsql') || ! extension_loaded('redis')) {
    fwrite(STDERR, "Required PHP extensions missing.\n");
    exit(1);
}

$socket = @stream_socket_client('tcp://127.0.0.1:9000', $errno, $errstr, 3);
if (! is_resource($socket)) {
    fwrite(STDERR, "PHP-FPM unreachable: {$errstr}\n");
    exit(1);
}

stream_set_timeout($socket, 3);

$packRecord = static function (int $type, string $content = ''): string {
    $len = strlen($content);
    return pack('CCnnCC', 1, $type, 1, $len, 0, 0) . $content;
};

$packLen = static function (int $len): string {
    if ($len < 128) {
        return chr($len);
    }

    return pack('N', $len | 0x80000000);
};

$paramsData = '';
foreach ([
    'SCRIPT_FILENAME' => '/var/www/html/public/index.php',
    'SCRIPT_NAME' => '/index.php',
    'REQUEST_URI' => '/up',
    'DOCUMENT_ROOT' => '/var/www/html/public',
    'REQUEST_METHOD' => 'GET',
    'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REMOTE_ADDR' => '127.0.0.1',
    'SERVER_NAME' => 'localhost',
    'SERVER_PORT' => '80',
] as $name => $value) {
    $paramsData .= $packLen(strlen($name)) . $packLen(strlen($value)) . $name . $value;
}

$request = $packRecord(1, pack('nC6', 1, 0, 0, 0, 0, 0, 0))
    . $packRecord(4, $paramsData)
    . $packRecord(4, '')
    . $packRecord(5, '');

fwrite($socket, $request);

$stdout = '';
$ended = false;
while (! feof($socket)) {
    $header = fread($socket, 8);
    if ($header === false || strlen($header) < 8) {
        break;
    }

    $unpacked = unpack('Cversion/Ctype/nrequestId/ncontentLength/CpaddingLength/Creserved', $header);
    $contentLength = $unpacked['contentLength'];
    $paddingLength = $unpacked['paddingLength'];
    $payload = '';
    while (strlen($payload) < $contentLength) {
        $chunk = fread($socket, $contentLength - strlen($payload));
        if ($chunk === false || $chunk === '') {
            break 2;
        }
        $payload .= $chunk;
    }
    if ($paddingLength > 0) {
        fread($socket, $paddingLength);
    }
    if ($unpacked['type'] === 6) {
        $stdout .= $payload;
    } elseif ($unpacked['type'] === 3) {
        $ended = true;
        break;
    }
}

fclose($socket);

if (! $ended || $stdout === '') {
    fwrite(STDERR, "Invalid FastCGI response from PHP-FPM.\n");
    exit(1);
}

if (preg_match('/^Status:\s*([45]\d\d)/mi', $stdout, $matches)) {
    fwrite(STDERR, "Unhealthy /up status: {$matches[1]}\n");
    exit(1);
}

exit(0);
