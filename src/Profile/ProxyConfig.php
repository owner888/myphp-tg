<?php
declare(strict_types=1);

namespace MyPhpTg\Profile;

use InvalidArgumentException;

/**
 * Per-account proxy configuration passed directly to TDLib's native addProxy().
 * Supports: direct, socks5://, http://, mtproto:// (and tg://proxy?server=...&port=...&secret=...).
 */
final class ProxyConfig
{
    public function __construct(
        public string $type = 'direct', // direct | socks5 | http | mtproto
        public string $server = '',
        public int $port = 0,
        public string $username = '',
        public string $password = '',
        public string $secret = '',
        public string $rawUri = '',
    ) {}

    public static function direct(): self
    {
        return new self(type: 'direct');
    }

    public static function fromUri(string $uri): self
    {
        $uri = trim($uri);
        if ($uri === '' || strtolower($uri) === 'direct') {
            return self::direct();
        }

        $parts = parse_url($uri);
        if (!is_array($parts) || empty($parts['scheme'])) {
            throw new InvalidArgumentException('Invalid proxy URI: missing scheme');
        }

        $scheme = strtolower($parts['scheme']);
        $host = (string)($parts['host'] ?? '');
        $port = (int)($parts['port'] ?? 0);
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
        $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';
        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        if ($scheme === 'tg' || $scheme === 'mtproto') {
            $server = (string)($query['server'] ?? $host);
            $p = (int)($query['port'] ?? ($port > 0 ? $port : 443));
            $secret = (string)($query['secret'] ?? $user);
            if ($server === '' || $secret === '') {
                throw new InvalidArgumentException('MTProto proxy requires server and secret');
            }
            return new self(
                type: 'mtproto',
                server: $server,
                port: $p > 0 ? $p : 443,
                secret: $secret,
                rawUri: $uri,
            );
        }

        return match ($scheme) {
            'socks', 'socks5' => new self(
                type: 'socks5',
                server: $host,
                port: $port > 0 ? $port : 1080,
                username: $user,
                password: $pass,
                rawUri: $uri,
            ),
            'http', 'https' => new self(
                type: 'http',
                server: $host,
                port: $port > 0 ? $port : ($scheme === 'https' ? 443 : 8080),
                username: $user,
                password: $pass,
                rawUri: $uri,
            ),
            default => throw new InvalidArgumentException("Unsupported proxy scheme '{$scheme}'. Use socks5://, http://, mtproto://, or tg://proxy?..."),
        };
    }

    public function isDirect(): bool
    {
        return $this->type === 'direct' || $this->server === '' || $this->port <= 0;
    }

    /**
     * Converts into TDLib's `addProxy` request payload.
     *
     * @return array<string, mixed>|null
     */
    public function toTdlibAddProxy(): ?array
    {
        if ($this->isDirect()) {
            return null;
        }
        $tdType = match ($this->type) {
            'socks5' => [
                '@type' => 'proxyTypeSocks5',
                'username' => $this->username,
                'password' => $this->password,
            ],
            'http' => [
                '@type' => 'proxyTypeHttp',
                'username' => $this->username,
                'password' => $this->password,
                'http_only' => false,
            ],
            'mtproto' => [
                '@type' => 'proxyTypeMtproto',
                'secret' => $this->secret,
            ],
            default => null,
        };
        if ($tdType === null) {
            return null;
        }
        return [
            '@type' => 'addProxy',
            'server' => $this->server,
            'port' => $this->port,
            'enable' => true,
            'type' => $tdType,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            type: (string)($data['type'] ?? 'direct'),
            server: (string)($data['server'] ?? ''),
            port: (int)($data['port'] ?? 0),
            username: (string)($data['username'] ?? ''),
            password: (string)($data['password'] ?? ''),
            secret: (string)($data['secret'] ?? ''),
            rawUri: (string)($data['rawUri'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'server' => $this->server,
            'port' => $this->port,
            'username' => $this->username,
            'password' => $this->password,
            'secret' => $this->secret,
            'rawUri' => $this->rawUri,
        ];
    }

    public function summary(): string
    {
        if ($this->isDirect()) {
            return 'Direct';
        }
        return strtoupper($this->type) . " · {$this->server}:{$this->port}";
    }
}