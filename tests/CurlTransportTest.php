<?php

declare(strict_types=1);

namespace Liddie\Tests;

use Liddie\Http\CurlTransport;
use Liddie\Http\TransportException;
use PHPUnit\Framework\TestCase;

/**
 * Exercise the real cURL transport against PHP's built-in web server.
 */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $process = null;
    private static string $base = '';
    private static string $captureFile = '';

    public static function setUpBeforeClass(): void
    {
        $port = random_int(20_000, 40_000);
        self::$captureFile = sys_get_temp_dir() . '/liddie-capture-' . $port;
        @unlink(self::$captureFile);
        $router = __DIR__ . '/fixtures/router.php';
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router];
        $env = ['LIDDIE_CAPTURE_FILE' => self::$captureFile, 'LIDDIE_TEST_PORT' => (string) $port];
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        if (!\is_resource($process)) {
            self::markTestSkipped('Could not start the built-in server');
        }
        self::$process = $process;
        self::$base = 'http://127.0.0.1:' . $port;
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(100_000);
        }
        self::markTestSkipped('The built-in server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$process !== null) {
            proc_terminate(self::$process);
            proc_close(self::$process);
        }
        @unlink(self::$captureFile);
    }

    public function testShouldReturnStatusAndBodyForSuccessAndErrors(): void
    {
        $transport = new CurlTransport(httpsOnly: false);
        [$status, $body] = $transport->send('POST', self::$base . '/echo', ['Content-Type' => 'application/json'], '{"amount":1}', 5);
        self::assertSame(200, $status);
        self::assertSame(['method' => 'POST', 'body' => '{"amount":1}'], json_decode($body, true));

        [$status] = $transport->send('GET', self::$base . '/missing', [], null, 5);
        self::assertSame(404, $status);
    }

    public function testShouldNeverFollowARedirectWithTheAuthorizationHeader(): void
    {
        [$status] = (new CurlTransport(httpsOnly: false))->send('GET', self::$base . '/redirect', ['Authorization' => 'Bearer secret'], null, 5);
        self::assertSame(302, $status);
        self::assertFileDoesNotExist(self::$captureFile);
    }

    public function testShouldTimeOutASlowResponse(): void
    {
        $this->expectException(TransportException::class);
        (new CurlTransport(httpsOnly: false))->send('GET', self::$base . '/slow', [], null, 0.3);
    }

    public function testShouldRefusePlainHttpByDefault(): void
    {
        $this->expectException(TransportException::class);
        (new CurlTransport())->send('GET', self::$base . '/echo', [], null, 5);
    }
}
