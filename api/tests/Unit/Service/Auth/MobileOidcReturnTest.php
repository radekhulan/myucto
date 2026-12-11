<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Auth;

use MyInvoice\Service\Auth\MobileOidcReturn;
use PHPUnit\Framework\TestCase;

final class MobileOidcReturnTest extends TestCase
{
    private const STATE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static function returnTo(array $params, string $path = MobileOidcReturn::AUTHORIZE_PATH, string $outer = MobileOidcReturn::CONTINUE_PATH): string
    {
        return $outer . '?' . http_build_query(['target' => $path . '?' . http_build_query($params)]);
    }

    public function testMobileAuthorizeReturnYieldsAppTarget(): void
    {
        foreach (MobileOidcReturn::REDIRECTS as $redirect) {
            self::assertSame(
                ['redirect_uri' => $redirect, 'state' => self::STATE, 'code_challenge' => null],
                MobileOidcReturn::fromReturnTo(self::returnTo(['provider' => 'google', 'state' => self::STATE, 'redirect_uri' => $redirect])),
            );
        }
    }

    public function testCodeChallengeIsReturnedOnlyInPkceShape(): void
    {
        $params = ['provider' => 'google', 'state' => self::STATE, 'redirect_uri' => 'myucto://oauth/callback'];
        $challenge = str_repeat('Ab0_-', 8) . 'xyz';
        self::assertSame($challenge, MobileOidcReturn::fromReturnTo(self::returnTo($params + ['code_challenge' => $challenge]))['code_challenge']);
        foreach (['', substr($challenge, 1), $challenge . 'a', str_repeat('a', 42) . '=', [$challenge]] as $invalid) {
            $target = MobileOidcReturn::fromReturnTo(self::returnTo($params + ['code_challenge' => $invalid]));
            self::assertNotNull($target);
            self::assertNull($target['code_challenge'], (string) json_encode($invalid));
        }
    }

    public function testForeignOrMalformedReturnIsIgnored(): void
    {
        $valid = ['state' => self::STATE, 'redirect_uri' => 'myucto://oauth/callback'];
        $cases = [
            null, '', '/invoices', '/oauth/continue', '/oauth/continue?target=',
            self::returnTo(['state' => 'abc'] + $valid),
            self::returnTo(['state' => strtoupper(self::STATE)] + $valid),
            self::returnTo(['redirect_uri' => 'https://example.test/callback'] + $valid),
            self::returnTo(['redirect_uri' => 'myucto://oauth/callback?x=1'] + $valid),
            self::returnTo(['redirect_uri' => ['myucto://oauth/callback']] + $valid),
            self::returnTo($valid, '/api/auth/mcp/authorize'),
            self::returnTo($valid, 'https://example.test' . MobileOidcReturn::AUTHORIZE_PATH),
            self::returnTo($valid, '//example.test' . MobileOidcReturn::AUTHORIZE_PATH),
            self::returnTo($valid, MobileOidcReturn::AUTHORIZE_PATH, '/oauth/continue/x'),
            'https://example.test' . self::returnTo($valid),
            self::returnTo($valid) . str_repeat('a', 4096),
        ];
        foreach ($cases as $case) {
            self::assertNull(MobileOidcReturn::fromReturnTo($case), (string) json_encode($case));
        }
    }

    public function testErrorLocationEncodesParameters(): void
    {
        self::assertSame(
            'myucto://oauth/callback?state=' . self::STATE . '&error=account_not_found',
            MobileOidcReturn::errorLocation('myucto://oauth/callback', self::STATE, 'account_not_found'),
        );
        self::assertSame(
            'myucto://oauth/callback?state=' . self::STATE . '&error=account_not_found&identity_code=' . str_repeat('f', 64),
            MobileOidcReturn::errorLocation('myucto://oauth/callback', self::STATE, 'account_not_found', str_repeat('f', 64)),
        );
        self::assertFalse(MobileOidcReturn::isAllowedTarget('myucto://oauth/callback', self::STATE . "\n"));
        self::assertTrue(MobileOidcReturn::isAllowedTarget('myucto-dev://oauth/callback', self::STATE));
    }
}
