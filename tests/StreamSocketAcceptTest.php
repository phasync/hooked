<?php

use function phasync\hooked\stream_socket_accept as hooked_stream_socket_accept;

test('outside a coroutine, matches the native function', function () {
    $server1 = \stream_socket_server('tcp://127.0.0.1:19920');
    $client1 = \stream_socket_client('tcp://127.0.0.1:19920');
    $peer1 = null;
    $hooked = hooked_stream_socket_accept($server1, 1, $peer1);

    $server2 = \stream_socket_server('tcp://127.0.0.1:19921');
    $client2 = \stream_socket_client('tcp://127.0.0.1:19921');
    $peer2 = null;
    $native = \stream_socket_accept($server2, 1, $peer2);

    expect(\is_resource($hooked))->toBe(\is_resource($native));
    expect(\preg_match('/^127\.0\.0\.1:\d+$/', $peer1))->toBe(1);
    expect(\preg_match('/^127\.0\.0\.1:\d+$/', $peer2))->toBe(1);

    \fclose($hooked);
    \fclose($client1);
    \fclose($server1);
    \fclose($native);
    \fclose($client2);
    \fclose($server2);
});

test('inside a coroutine, accepts immediately when a connection is already pending', function () {
    $server = \stream_socket_server('tcp://127.0.0.1:19922');
    $client = \stream_socket_client('tcp://127.0.0.1:19922');

    phasync::run(function () use ($server) {
        $peer = null;
        $start = \microtime(true);
        $result = hooked_stream_socket_accept($server, 1, $peer);
        $elapsed = \microtime(true) - $start;

        expect(\is_resource($result))->toBeTrue();
        expect($elapsed)->toBeLessThan(0.1);

        \fclose($result);
    });

    \fclose($client);
    \fclose($server);
});

test('inside a coroutine, waits cooperatively for a connection that arrives later', function () {
    $log = [];
    $server = \stream_socket_server('tcp://127.0.0.1:19923');

    phasync::run(function () use (&$log, $server) {
        $acceptor = phasync::go(function () use (&$log, $server) {
            $log[] = 'accept_start';
            $peer = null;
            $result = hooked_stream_socket_accept($server, 5, $peer);
            $log[] = 'accept_end';

            return $result;
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        $connector = phasync::go(function () use (&$log) {
            phasync::sleep(0.05);
            $client = \stream_socket_client('tcp://127.0.0.1:19923');
            $log[] = 'connected';

            return $client;
        });

        $result = phasync::await($acceptor);
        phasync::await($progress);
        $client = phasync::await($connector);

        expect(\is_resource($result))->toBeTrue();

        \fclose($result);
        \fclose($client);
    });

    \fclose($server);

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('accept_end', $log));
    expect(\array_search('connected', $log))->toBeLessThan(\array_search('accept_end', $log));
});

test('inside a coroutine, a timeout returns false with peer_name left untouched', function () {
    $server = \stream_socket_server('tcp://127.0.0.1:19924');

    phasync::run(function () use ($server) {
        $nativeWarning = null;
        \set_error_handler(function (int $errno, string $message) use (&$nativeWarning) {
            $nativeWarning = $message;

            return true;
        });

        $peer = 'unchanged';
        $result = hooked_stream_socket_accept($server, 0.1, $peer);

        \restore_error_handler();

        expect($result)->toBe(false);
        expect($peer)->toBe('unchanged');
        expect($nativeWarning)->toBe('stream_socket_accept(): Accept failed: Connection timed out');
    });

    \fclose($server);
});

test('inside a coroutine, leaves the listening socket in blocking mode afterwards', function () {
    $server = \stream_socket_server('tcp://127.0.0.1:19925');
    $client = \stream_socket_client('tcp://127.0.0.1:19925');

    phasync::run(function () use ($server) {
        $peer = null;
        $result = hooked_stream_socket_accept($server, 1, $peer);

        expect(\stream_get_meta_data($server)['blocked'])->toBeTrue();

        \fclose($result);
    });

    \fclose($client);
    \fclose($server);
});

test('inside a coroutine, a non-blocking listener with timeout 0 accepts a pending connection, as natively', function () {
    $server = \stream_socket_server('tcp://127.0.0.1:19930');
    \stream_set_blocking($server, false);
    $client = \stream_socket_client('tcp://127.0.0.1:19930');

    phasync::run(function () use ($server) {
        \phasync::readable($server);
        $peer   = null;
        $result = hooked_stream_socket_accept($server, 0, $peer);
        expect(\is_resource($result))->toBeTrue();
        // and nothing more pending: false at once with native's warning, without waiting
        $warning = null;
        \set_error_handler(function (int $errno, string $message) use (&$warning) {
            $warning = $message;

            return true;
        });
        $start = \microtime(true);
        $again = hooked_stream_socket_accept($server, 0);
        \restore_error_handler();
        expect($again)->toBeFalse()
            ->and(\microtime(true) - $start)->toBeLessThan(0.05)
            ->and($warning)->toBe('stream_socket_accept(): Accept failed: Connection timed out');
        \fclose($result);
    });
    \fclose($client);
    \fclose($server);
});

test('inside a coroutine, timeout 0 on a blocking listener accepts a pending connection', function () {
    $server = \stream_socket_server('tcp://127.0.0.1:19931');
    $client = \stream_socket_client('tcp://127.0.0.1:19931');
    \usleep(10000);

    phasync::run(function () use ($server) {
        $result = hooked_stream_socket_accept($server, 0);
        expect(\is_resource($result))->toBeTrue();
        \fclose($result);
    });
    \fclose($client);
    \fclose($server);
});
