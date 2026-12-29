<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Marketing;

use App\Infrastructure\Marketing\Http\DeviceContext;
use HttpSoft\Message\ServerRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(DeviceContext::class)]
final class DeviceContextTest
{
    #[DataProvider('browserProvider')]
    public function theBrowserSaysWhatItIs(string $userAgent, string $device): void
    {
        $context = new DeviceContext()->getContext(new ServerRequest(method: 'GET', uri: '/', headers: ['User-Agent' => $userAgent]));

        Assert::same($context->getAttributes(), ['device' => $device]);
    }

    public static function browserProvider(): iterable
    {
        yield 'Android phone' => ['Mozilla/5.0 (Linux; Android 16) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36', 'phone'];
        yield 'iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1', 'phone'];
        yield 'desktop' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36', 'desktop'];
        yield 'nothing' => ['', 'desktop'];
    }
}
