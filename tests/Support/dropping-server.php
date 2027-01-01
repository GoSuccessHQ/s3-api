<?php

declare(strict_types=1);

/**
 * Keep-alive server that answers only the first request on a connection. It
 * records the second one and closes the connection without an answer, like a
 * server that fails after it has executed a request.
 *
 * `GET /log` returns the recorded requests, one per line, and clears them.
 */

$listener = stream_socket_server('tcp://127.0.0.1:' . (is_string($argv[1] ?? null) ? $argv[1] : '0'));

if ($listener === false) {
    exit(1);
}

/** @var array<int, resource> $clients */
$clients = [];
$buffers = [];
$answered = [];
$log = [];

while (true) {
    $read = [$listener, ...array_values($clients)];
    $write = null;
    $except = null;

    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }

    foreach ($read as $stream) {
        if ($stream === $listener) {
            $client = stream_socket_accept($listener);

            if ($client !== false) {
                $clients[(int) $client] = $client;
                $buffers[(int) $client] = '';
                $answered[(int) $client] = false;
            }

            continue;
        }

        $id = (int) $stream;
        $chunk = (string) fread($stream, 65536);
        $buffers[$id] .= $chunk;
        $close = $chunk === '';
        $end = strpos($buffers[$id], "\r\n\r\n");

        if (!$close && $end !== false) {
            $head = substr($buffers[$id], 0, $end);
            $length = preg_match('/^content-length:\s*(\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;

            if (strlen($buffers[$id]) < $end + 4 + $length) {
                continue;
            }

            $buffers[$id] = '';
            $line = implode(' ', array_slice(explode(' ', explode("\r\n", $head)[0]), 0, 2));
            $isLog = $line === 'GET /log';
            $body = $isLog ? implode("\n", $log) : 'ok';
            $log = $isLog ? [] : [...$log, $line];
            $close = $isLog || $answered[$id];

            if (!$answered[$id]) {
                fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}");
                $answered[$id] = true;
            }
        }

        if ($close) {
            fclose($stream);
            unset($clients[$id], $buffers[$id], $answered[$id]);
        }
    }
}
