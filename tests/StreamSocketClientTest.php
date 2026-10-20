<?php

use function phasync\hooked\stream_socket_client as hooked_stream_socket_client;

function ssc_listener(int $port): array
{
    $server = \stream_socket_server("tcp://127.0.0.1:{$port}");

    return [$server, "tcp://127.0.0.1:{$port}"];
}

test('outside a coroutine, a successful connect matches the native function', function () {
    [$server1, $address1] = ssc_listener(19900);
    [$server2, $address2] = ssc_listener(19901);

    $errno1 = null;
    $errstr1 = null;
    $hooked = hooked_stream_socket_client($address1, $errno1, $errstr1);

    $errno2 = null;
    $errstr2 = null;
    $native = \stream_socket_client($address2, $errno2, $errstr2);

    expect(false !== $hooked)->toBe(false !== $native);
    expect($errno1)->toBe($errno2);
    expect($errstr1)->toBe($errstr2);
    expect($errno1)->toBe(0);
    expect($errstr1)->toBe('');

    \fclose($hooked);
    \fclose($native);
    \fclose($server1);
    \fclose($server2);
});

test('outside a coroutine, a failed connect matches the native function', function () {
    $nativeWarning = null;
    \set_error_handler(function (int $errno, string $message) use (&$nativeWarning) {
        $nativeWarning = $message;

        return true;
    });
    $nativeErrno = null;
    $nativeErrstr = null;
    $nativeResult = \stream_socket_client('tcp://127.0.0.1:1', $nativeErrno, $nativeErrstr);
    \restore_error_handler();

    $hookedWarning = null;
    \set_error_handler(function (int $errno, string $message) use (&$hookedWarning) {
        $hookedWarning = $message;

        return true;
    });
    $hookedErrno = null;
    $hookedErrstr = null;
    $hookedResult = hooked_stream_socket_client('tcp://127.0.0.1:1', $hookedErrno, $hookedErrstr);
    \restore_error_handler();

    expect($hookedResult)->toBe(false);
    expect($hookedResult)->toBe($nativeResult);
    expect($hookedErrno)->toBe($nativeErrno);
    expect($hookedErrstr)->toBe($nativeErrstr);
    expect($hookedWarning)->toBe($nativeWarning);
});

test('inside a coroutine, a successful connect returns a resource with errno 0', function () {
    [$server, $address] = ssc_listener(19902);

    phasync::run(function () use ($address) {
        $errno = null;
        $errstr = null;
        $result = hooked_stream_socket_client($address, $errno, $errstr);

        expect(\is_resource($result))->toBeTrue();
        expect($errno)->toBe(0);
        expect($errstr)->toBe('');

        \fclose($result);
    });

    \fclose($server);
});

test('inside a coroutine, a failed connect returns false with the same errno/errstr as outside', function () {
    $outsideErrno = null;
    $outsideErrstr = null;
    \set_error_handler(fn () => true);
    \stream_socket_client('tcp://127.0.0.1:1', $outsideErrno, $outsideErrstr);
    \restore_error_handler();

    phasync::run(function () use ($outsideErrno, $outsideErrstr) {
        \set_error_handler(fn () => true);
        $errno = null;
        $errstr = null;
        $result = hooked_stream_socket_client('tcp://127.0.0.1:1', $errno, $errstr);
        \restore_error_handler();

        expect($result)->toBe(false);
        expect($errno)->toBe($outsideErrno);
        expect($errstr)->toBe($outsideErrstr);
    });
});

test('inside a coroutine, a connect timeout interleaves with another coroutine', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        $connector = phasync::go(function () use (&$log) {
            $log[] = 'connect_start';
            \set_error_handler(fn () => true);
            $errno = null;
            $errstr = null;
            $result = hooked_stream_socket_client('tcp://10.255.255.1:1', $errno, $errstr, 0.1);
            \restore_error_handler();
            $log[] = 'connect_end';

            return [$result, $errno, $errstr];
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        [$result, $errno, $errstr] = phasync::await($connector);
        phasync::await($progress);

        expect($result)->toBe(false);
        expect($errno)->toBe(110);
        expect($errstr)->toBe('Connection timed out');
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('connect_end', $log));
});

test('inside a coroutine, leaves a successfully connected socket in blocking mode', function () {
    [$server, $address] = ssc_listener(19903);

    phasync::run(function () use ($address) {
        $errno = null;
        $errstr = null;
        $result = hooked_stream_socket_client($address, $errno, $errstr);

        expect(\stream_get_meta_data($result)['blocked'])->toBeTrue();

        \fclose($result);
    });

    \fclose($server);
});
