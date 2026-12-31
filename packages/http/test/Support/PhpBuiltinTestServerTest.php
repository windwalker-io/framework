<?php

declare(strict_types=1);

namespace Windwalker\Http\Test\Support;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PhpBuiltinTestServerTest extends TestCase
{
    #[Test]
    public function serverKeepsRespondingAfterManyRequests(): void
    {
        $server = PhpBuiltinTestServer::create(
            documentRoot: dirname(__DIR__) . '/bin',
            routerScript: dirname(__DIR__) . '/bin/router.php',
        );
        $context = stream_context_create(['http' => ['timeout' => 2]]);

        try {
            $server->start();

            for ($i = 0; $i < 1000; $i++) {
                if (@file_get_contents($server->baseUrl() . '/__health', false, $context) !== 'ok') {
                    self::fail("Test server stopped responding after {$i} requests.");
                }
            }

            self::assertTrue($server->isRunning());
        } finally {
            $server->stop();
        }
    }
}
