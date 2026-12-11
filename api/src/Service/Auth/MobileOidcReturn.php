<?php

declare(strict_types=1);

namespace MyInvoice\Service\Auth;

/**
 * Návrat do mobilní aplikace MyÚčto z webového přihlášení přes Google a Apple.
 *
 * Aplikace přijímá výsledek jen na pevných adresách (`REDIRECTS`). Chyba se do ní
 * vrací jen tehdy, když návratová cesta míří na mobilní autorizaci s adresou
 * z tohoto seznamu a s platným `state`, který aplikace vygenerovala. Jinak by šlo
 * z cizí návratové cesty poslat do aplikace podvržený výsledek.
 */
final class MobileOidcReturn
{
    public const REDIRECTS = ['myucto://oauth/callback', 'myucto-dev://oauth/callback'];
    public const AUTHORIZE_PATH = '/api/auth/mobile/authorize';
    public const CONTINUE_PATH = '/oauth/continue';

    public static function isAllowedTarget(string $redirectUri, string $state): bool
    {
        return in_array($redirectUri, self::REDIRECTS, true) && preg_match('/^[a-f0-9]{64}$/D', $state) === 1;
    }

    /**
     * Adresa a `state` aplikace z návratové cesty webového přihlášení
     * (`/oauth/continue?target=/api/auth/mobile/authorize?…`), jinak null.
     * `code_challenge` je null, když v návratové cestě chybí nebo nemá tvar PKCE S256.
     *
     * @return array{redirect_uri:string,state:string,code_challenge:?string}|null
     */
    public static function fromReturnTo(?string $returnTo): ?array
    {
        if ($returnTo === null || $returnTo === '' || strlen($returnTo) > 4096) {
            return null;
        }
        $outer = parse_url($returnTo);
        if (!is_array($outer) || isset($outer['scheme']) || isset($outer['host'])
            || ($outer['path'] ?? '') !== self::CONTINUE_PATH) {
            return null;
        }
        parse_str((string) ($outer['query'] ?? ''), $query);
        $target = $query['target'] ?? null;
        if (!is_string($target)) {
            return null;
        }
        $inner = parse_url($target);
        if (!is_array($inner) || isset($inner['scheme']) || isset($inner['host'])
            || ($inner['path'] ?? '') !== self::AUTHORIZE_PATH) {
            return null;
        }
        parse_str((string) ($inner['query'] ?? ''), $params);
        $redirect = $params['redirect_uri'] ?? null;
        $state = $params['state'] ?? null;
        if (!is_string($redirect) || !is_string($state) || !self::isAllowedTarget($redirect, $state)) {
            return null;
        }
        $challenge = $params['code_challenge'] ?? null;
        return [
            'redirect_uri' => $redirect,
            'state' => $state,
            'code_challenge' => is_string($challenge) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) === 1 ? $challenge : null,
        ];
    }

    public static function errorLocation(string $redirectUri, string $state, string $error, ?string $identityCode = null): string
    {
        $query = ['state' => $state, 'error' => $error];
        if ($identityCode !== null) {
            $query['identity_code'] = $identityCode;
        }
        return $redirectUri . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
