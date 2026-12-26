<?php

namespace Samples\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Samples\Security\SafeUrl;

class SafeUrlTest extends TestCase
{
    #[DataProvider('addresses')]
    public function test_only_public_web_addresses_pass(string $url, bool $expected): void
    {
        $safe = new SafeUrl(fn (string $host) => match ($host) {
            'example.com' => ['93.184.215.14'],
            'mixed.example.com' => ['93.184.215.14', '10.0.0.5'],
            default => [],
        });

        $this->assertSame($expected, $safe->check($url));
    }

    public static function addresses(): array
    {
        return [
            'public host' => ['https://example.com/page', true],
            'public IP' => ['http://93.184.215.14', true],
            'one private record' => ['https://mixed.example.com', false],
            'unknown host' => ['https://nowhere.example.com', false],
            'other scheme' => ['file:///etc/passwd', false],
            'other port' => ['http://example.com:3306', false],
            'credentials' => ['http://user:pass@example.com', false],
            'localhost' => ['http://localhost', false],
            'loopback' => ['http://127.0.0.1', false],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data', false],
            'IPv6 loopback' => ['http://[::1]/', false],
            'IPv4 mapped in IPv6' => ['http://[::ffff:127.0.0.1]/', false],
            'carrier NAT' => ['http://100.64.0.1', false],
            'private range' => ['http://192.168.1.1', false],
            'internal name' => ['http://db.internal', false],
        ];
    }
}
