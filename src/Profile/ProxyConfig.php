<?php
declare(strict_types=1);

namespace MyPhpTg\Profile;

use InvalidArgumentException;

/**
 * Per-account outbound proxy configuration compiled into a sing-box outbound.
 * Supports: direct, socks5, http, vless (incl. Reality/uTLS), trojan, shadowsocks, hysteria2.
 */
final class ProxyConfig
{
    /**
     * @param array<string, mixed> $extra Protocol-specific fields (uuid, flow, sni, pbk, sid, method, password, obfs, etc.)
     */
    public function __construct(
        public string $type = 'direct',
        public string $server = '',
        public int $port = 0,
        public string $username = '',
        public string $password = '',
        public string $rawUri = '',
        public array $extra = [],
    ) {}

    public static function direct(): self
    {
        return new self(type: 'direct');
    }

    /**
     * Parses common proxy URIs (socks5://, http://, vless://, trojan://, ss://, hy2://, hysteria2://)
     * into a normalized ProxyConfig.
     */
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
                extra: ['tls' => $scheme === 'https'],
            ),
            'vless' => new self(
                type: 'vless',
                server: $host,
                port: $port > 0 ? $port : 443,
                username: $user,
                rawUri: $uri,
                extra: [
                    'uuid' => $user,
                    'flow' => (string)($query['flow'] ?? ''),
                    'security' => strtolower((string)($query['security'] ?? 'tls')),
                    'sni' => (string)($query['sni'] ?? $host),
                    'fp' => (string)($query['fp'] ?? 'chrome'),
                    'pbk' => (string)($query['pbk'] ?? ''),
                    'sid' => (string)($query['sid'] ?? ''),
                    'network' => strtolower((string)($query['type'] ?? 'tcp')),
                    'path' => (string)($query['path'] ?? ''),
                    'host' => (string)($query['host'] ?? ''),
                    'serviceName' => (string)($query['serviceName'] ?? ''),
                ],
            ),
            'trojan' => new self(
                type: 'trojan',
                server: $host,
                port: $port > 0 ? $port : 443,
                password: $user,
                rawUri: $uri,
                extra: [
                    'sni' => (string)($query['sni'] ?? $host),
                    'fp' => (string)($query['fp'] ?? 'chrome'),
                    'insecure' => ((string)($query['allowInsecure'] ?? '0')) === '1',
                ],
            ),
            'hy2', 'hysteria2' => new self(
                type: 'hysteria2',
                server: $host,
                port: $port > 0 ? $port : 443,
                password: $user,
                rawUri: $uri,
                extra: [
                    'sni' => (string)($query['sni'] ?? $host),
                    'insecure' => ((string)($query['insecure'] ?? '0')) === '1',
                    'obfs' => (string)($query['obfs'] ?? ''),
                    'obfsPassword' => (string)($query['obfs-password'] ?? ''),
                ],
            ),
            'ss' => self::parseShadowsocks($uri, $host, $port, $user, $pass),
            default => throw new InvalidArgumentException("Unsupported proxy scheme: {$scheme}"),
        };
    }

    private static function parseShadowsocks(string $uri, string $host, int $port, string $user, string $pass): self
    {
        $method = $user;
        $password = $pass;
        if ($password === '' && $user !== '') {
            $decoded = base64_decode(strtr($user, '-_', '+/'), true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$method, $password] = explode(':', $decoded, 2);
            }
        }
        return new self(
            type: 'shadowsocks',
            server: $host,
            port: $port > 0 ? $port : 8388,
            password: $password,
            rawUri: $uri,
            extra: ['method' => $method !== '' ? $method : 'aes-256-gcm'],
        );
    }

    public function isDirect(): bool
    {
        return $this->type === 'direct' || $this->server === '' || $this->port <= 0;
    }

    /**
     * Compiles this proxy into a sing-box outbound entry.
     *
     * @return array<string, mixed>
     */
    public function toSingBoxOutbound(string $tag): array
    {
        if ($this->isDirect()) {
            return ['type' => 'direct', 'tag' => $tag];
        }

        return match ($this->type) {
            'socks5' => array_filter([
                'type' => 'socks',
                'tag' => $tag,
                'server' => $this->server,
                'server_port' => $this->port,
                'version' => '5',
                'username' => $this->username !== '' ? $this->username : null,
                'password' => $this->password !== '' ? $this->password : null,
            ], static fn($v) => $v !== null),

            'http' => array_filter([
                'type' => 'http',
                'tag' => $tag,
                'server' => $this->server,
                'server_port' => $this->port,
                'username' => $this->username !== '' ? $this->username : null,
                'password' => $this->password !== '' ? $this->password : null,
                'tls' => !empty($this->extra['tls']) ? ['enabled' => true] : null,
            ], static fn($v) => $v !== null),

            'vless' => $this->buildVlessOutbound($tag),
            'trojan' => $this->buildTrojanOutbound($tag),
            'shadowsocks' => [
                'type' => 'shadowsocks',
                'tag' => $tag,
                'server' => $this->server,
                'server_port' => $this->port,
                'method' => (string)($this->extra['method'] ?? 'aes-256-gcm'),
                'password' => $this->password,
            ],
            'hysteria2' => $this->buildHysteria2Outbound($tag),
            default => ['type' => 'direct', 'tag' => $tag],
        };
    }

    /** @return array<string, mixed> */
    private function buildVlessOutbound(string $tag): array
    {
        $out = [
            'type' => 'vless',
            'tag' => $tag,
            'server' => $this->server,
            'server_port' => $this->port,
            'uuid' => (string)($this->extra['uuid'] ?? $this->username),
        ];
        if (!empty($this->extra['flow'])) {
            $out['flow'] = (string)$this->extra['flow'];
        }
        $security = (string)($this->extra['security'] ?? 'tls');
        if ($security === 'tls' || $security === 'reality') {
            $tls = [
                'enabled' => true,
                'server_name' => (string)($this->extra['sni'] ?? $this->server),
                'utls' => [
                    'enabled' => true,
                    'fingerprint' => (string)($this->extra['fp'] ?? 'chrome'),
                ],
            ];
            if ($security === 'reality') {
                $tls['reality'] = [
                    'enabled' => true,
                    'public_key' => (string)($this->extra['pbk'] ?? ''),
                    'short_id' => (string)($this->extra['sid'] ?? ''),
                ];
            }
            $out['tls'] = $tls;
        }
        $net = (string)($this->extra['network'] ?? 'tcp');
        if ($net === 'ws') {
            $out['transport'] = array_filter([
                'type' => 'ws',
                'path' => (string)($this->extra['path'] ?? '/'),
                'headers' => !empty($this->extra['host']) ? ['Host' => (string)$this->extra['host']] : null,
            ], static fn($v) => $v !== null);
        } elseif ($net === 'grpc') {
            $out['transport'] = [
                'type' => 'grpc',
                'service_name' => (string)($this->extra['serviceName'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function buildTrojanOutbound(string $tag): array
    {
        return [
            'type' => 'trojan',
            'tag' => $tag,
            'server' => $this->server,
            'server_port' => $this->port,
            'password' => $this->password,
            'tls' => [
                'enabled' => true,
                'server_name' => (string)($this->extra['sni'] ?? $this->server),
                'insecure' => !empty($this->extra['insecure']),
                'utls' => [
                    'enabled' => true,
                    'fingerprint' => (string)($this->extra['fp'] ?? 'chrome'),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function buildHysteria2Outbound(string $tag): array
    {
        $out = [
            'type' => 'hysteria2',
            'tag' => $tag,
            'server' => $this->server,
            'server_port' => $this->port,
            'password' => $this->password,
            'tls' => [
                'enabled' => true,
                'server_name' => (string)($this->extra['sni'] ?? $this->server),
                'insecure' => !empty($this->extra['insecure']),
            ],
        ];
        if (!empty($this->extra['obfs'])) {
            $out['obfs'] = [
                'type' => (string)$this->extra['obfs'],
                'password' => (string)($this->extra['obfsPassword'] ?? ''),
            ];
        }
        return $out;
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
            rawUri: (string)($data['rawUri'] ?? ''),
            extra: is_array($data['extra'] ?? null) ? $data['extra'] : [],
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
            'rawUri' => $this->rawUri,
            'extra' => $this->extra,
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