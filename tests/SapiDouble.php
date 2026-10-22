<?php

declare(strict_types=1);

/**
 * The `$sapi` object every `sapi()` test passes to {@see \phasync\hooked\sapi()}: a socket pair for
 * `output()` (what the request writes is read back from `$server` end, as a real client would),
 * and, when a body is given, a socket pair for `input()` too -- the same shape Swerve's own `Sapi`
 * uses (`stream_socket_pair()` for both, see `swerve-modes/src/Util/Sapi.php`), simplified: no
 * output pump of its own, since these tests read `drain()`'s bytes directly, synchronously, after
 * `sapi()` returns (or, for the interleaving tests, from another coroutine while it is still
 * running).
 *
 * @internal
 */
final class SapiDouble
{
    /** @var resource the request's end, handed back by output() */
    public $outputRequestEnd;

    /** @var resource this end: read with drain() */
    public $outputServerEnd;

    /** @var resource|null the request's end of the body pair, handed back by input() */
    public $inputRequestEnd;

    /** @var list<array{int, ?string, list<string>}> every send_headers() call, in order */
    public array $headersSent = [];

    public int $flushCount = 0;
    private bool $aborted = false;

    /** @var array{method: string, content_type: ?string, content_length: ?int, query_string: string, request_uri: string} */
    private array $requestInfo;

    public function __construct(?string $body = null, private readonly string $sapiName = 'test', array $requestInfo = [])
    {
        [$this->outputRequestEnd, $this->outputServerEnd] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        \stream_set_blocking($this->outputServerEnd, false);
        if (null !== $body) {
            [$this->inputRequestEnd, $bodyServerEnd] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
            \fwrite($bodyServerEnd, $body);
            \stream_socket_shutdown($bodyServerEnd, \STREAM_SHUT_WR);
            \fclose($bodyServerEnd);
        }
        $this->requestInfo = $requestInfo + [
            'method' => 'GET',
            'content_type' => null,
            'content_length' => null,
            'query_string' => '',
            'request_uri' => '/',
        ];
    }

    public function name(): string
    {
        return $this->sapiName;
    }

    public function output()
    {
        return $this->outputRequestEnd;
    }

    public function input()
    {
        return $this->inputRequestEnd;
    }

    public function send_headers(int $status, ?string $statusLine, array $headers): void
    {
        $this->headersSent[] = [$status, $statusLine, $headers];
    }

    public function request_info(): array
    {
        return $this->requestInfo;
    }

    public function flush(): void
    {
        ++$this->flushCount;
    }

    public function connection_aborted(): bool
    {
        return $this->aborted;
    }

    /** Simulates the client leaving: the next write to output() fails. */
    public function breakConnection(): void
    {
        $this->aborted = true;
        \fclose($this->outputServerEnd);
    }

    /** Everything written to output() so far, drained non-blockingly. */
    public function drain(): string
    {
        $data = '';
        while ('' !== ($chunk = @\fread($this->outputServerEnd, 65536)) && false !== $chunk) {
            $data .= $chunk;
        }

        return $data;
    }
}
