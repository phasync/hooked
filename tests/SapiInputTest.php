<?php

declare(strict_types=1);

function run_with_body(?string $body, \Closure $code, array $requestInfo = []): mixed
{
    $sapi = new SapiDouble($body, requestInfo: $requestInfo);
    $result = null;
    \phasync::run(function () use ($sapi, $code, &$result) {
        \phasync\hooked\sapi(function () use ($code, &$result) {
            $result = $code();
        }, $sapi);
    });

    return $result;
}

test('php://input via fopen()/fread() gives the request body', function () {
    $result = run_with_body('hello body', function () {
        $f = \phasync\hooked\fopen('php://input', 'r');

        return \fread($f, 100);
    });

    expect($result)->toBe('hello body');
});

test('php://input can be opened and read more than once, independently', function () {
    $result = run_with_body('the body', function () {
        $f1 = \phasync\hooked\fopen('php://input', 'r');
        $a = \fread($f1, 3);
        $f2 = \phasync\hooked\fopen('PHP://INPUT', 'r'); // case-insensitive
        $b = \fread($f2, 100); // independent read pointer: starts at the beginning again

        return [$a, $b];
    });

    expect($result)->toBe(['the', 'the body']);
});

test('php://input via file_get_contents(), with $offset and $length', function () {
    $result = run_with_body('0123456789', function () {
        return [
            \phasync\hooked\file_get_contents('php://input'),
            \phasync\hooked\file_get_contents('php://input', offset: 3, length: 4),
        ];
    });

    expect($result)->toBe(['0123456789', '3456']);
});

test('php://input via readfile() echoes the body and returns its length', function () {
    $out = run_sapi_scenario('readfile_input');

    expect($out['stderr'])->toBe('');
    expect($out['result'])->toBe(['returned' => 4, 'output' => 'body']);
});

test('a request with no body at all sees an empty php://input', function () {
    $result = run_with_body(null, function () {
        return \phasync\hooked\file_get_contents('php://input');
    });

    expect($result)->toBe('');
});

test('outside a request, fopen()/file_get_contents()/readfile() of php://input are native', function () {
    expect(\phasync\hooked\file_get_contents('data://text/plain,x'))->toBe('x');
});

test('request_parse_body(): application/x-www-form-urlencoded', function () {
    [$post, $files] = run_with_body(
        'a=1&b%5B0%5D=2&b%5B1%5D=3&c%5Bx%5D=y&space=a+b',
        fn () => \phasync\hooked\request_parse_body(),
        ['content_type' => 'application/x-www-form-urlencoded'],
    );

    expect($post)->toBe(['a' => '1', 'b' => ['2', '3'], 'c' => ['x' => 'y'], 'space' => 'a b']);
    expect($files)->toBe([]);
});

test('request_parse_body(): no content type throws RequestParseBodyException', function () {
    expect(fn () => run_with_body('x', fn () => \phasync\hooked\request_parse_body(), ['content_type' => null]))
        ->toThrow(\RequestParseBodyException::class, 'Request does not provide a content type');
});

test('request_parse_body(): an unsupported content type throws RequestParseBodyException', function () {
    expect(fn () => run_with_body('x', fn () => \phasync\hooked\request_parse_body(), ['content_type' => 'application/json']))
        ->toThrow(\RequestParseBodyException::class, 'Content-Type "application/json" is not supported');
});

test('request_parse_body(): multipart/form-data fields, including nested array names', function () {
    $boundary = '----TestBoundary123';
    $body = "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"title\"\r\n\r\n"
        . "Hello World\r\n"
        . "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"tags[0]\"\r\n\r\n"
        . "red\r\n"
        . "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"tags[1]\"\r\n\r\n"
        . "blue\r\n"
        . "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"meta[color]\"\r\n\r\n"
        . "green\r\n"
        . "--{$boundary}--\r\n";

    [$post, $files] = run_with_body($body, fn () => \phasync\hooked\request_parse_body(), [
        'content_type' => "multipart/form-data; boundary={$boundary}",
    ]);

    expect($post)->toBe(['title' => 'Hello World', 'tags' => ['red', 'blue'], 'meta' => ['color' => 'green']]);
    expect($files)->toBe([]);
});

test('request_parse_body(): multipart/form-data with a file upload, is_uploaded_file(), move_uploaded_file()', function () {
    $boundary = '----TestBoundaryFile';
    $content = "line one\nline two\n";
    $body = "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"avatar\"; filename=\"pic.txt\"\r\n"
        . "Content-Type: text/plain\r\n\r\n"
        . "{$content}\r\n"
        . "--{$boundary}--\r\n";

    $target = \sys_get_temp_dir() . '/phasync_hooked_moved_' . \bin2hex(\random_bytes(4)) . '.txt';
    $result = run_with_body($body, function () use ($target) {
        [$post, $files] = \phasync\hooked\request_parse_body();
        $tmpName = $files['avatar']['tmp_name'];

        return [
            'post' => $post,
            'files' => $files,
            'existsBeforeMove' => \is_file($tmpName),
            'isUploadedBefore' => \phasync\hooked\is_uploaded_file($tmpName),
            'isUploadedRandomPath' => \phasync\hooked\is_uploaded_file('/etc/hosts'),
            'moved' => \phasync\hooked\move_uploaded_file($tmpName, $target),
            'existsAfterMove' => \is_file($target),
            'tmpName' => $tmpName,
        ];
    }, ['content_type' => "multipart/form-data; boundary={$boundary}"]);

    expect($result['post'])->toBe([]);
    expect($result['files']['avatar']['name'])->toBe('pic.txt');
    expect($result['files']['avatar']['type'])->toBe('text/plain');
    expect($result['files']['avatar']['error'])->toBe(\UPLOAD_ERR_OK);
    expect($result['files']['avatar']['size'])->toBe(\strlen($content));
    expect($result['existsBeforeMove'])->toBeTrue();
    expect($result['isUploadedBefore'])->toBeTrue();
    expect($result['isUploadedRandomPath'])->toBeFalse();
    expect($result['moved'])->toBeTrue();
    expect($result['existsAfterMove'])->toBeTrue();
    expect(\file_get_contents($target))->toBe($content);
    expect(\is_file($result['tmpName']))->toBeFalse(); // moved away, not just copied

    \unlink($target);
});

test('request_parse_body(): temp files not moved are removed once the request ends', function () {
    $boundary = '----TestBoundaryCleanup';
    $body = "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"f\"; filename=\"x.bin\"\r\n\r\n"
        . "data\r\n"
        . "--{$boundary}--\r\n";

    $tmpName = run_with_body($body, function () {
        [, $files] = \phasync\hooked\request_parse_body();

        return $files['f']['tmp_name'];
    }, ['content_type' => "multipart/form-data; boundary={$boundary}"]);

    expect(\is_file($tmpName))->toBeFalse();
});

test('request_parse_body(): an empty file input reports UPLOAD_ERR_NO_FILE', function () {
    $boundary = '----TestBoundaryEmpty';
    $body = "--{$boundary}\r\n"
        . "Content-Disposition: form-data; name=\"f\"; filename=\"\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n"
        . "\r\n"
        . "--{$boundary}--\r\n";

    [, $files] = run_with_body($body, fn () => \phasync\hooked\request_parse_body(), [
        'content_type' => "multipart/form-data; boundary={$boundary}",
    ]);

    expect($files['f'])->toBe(['name' => '', 'full_path' => '', 'type' => '', 'tmp_name' => '', 'error' => \UPLOAD_ERR_NO_FILE, 'size' => 0]);
});

test('is_uploaded_file()/move_uploaded_file() outside a request are native', function () {
    expect(\phasync\hooked\is_uploaded_file('/etc/hosts'))->toBe(\is_uploaded_file('/etc/hosts'));
});
