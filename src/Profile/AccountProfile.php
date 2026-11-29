<?php
declare(strict_types=1);

namespace MyPhpTg\Profile;

use MyPhpTg\Ai\AiConfig;

final class AccountProfile
{
    public function __construct(
        public string $id,
        public string $name,
        public int $localPort,
        public int $apiId,
        public string $apiHash,
        public DeviceFingerprint $fingerprint,
        public ProxyConfig $proxy,
        public string $pushMode = 'foreground', // foreground | webpush
        public string $webPushEndpoint = '',
        public AiConfig $ai = new AiConfig(),
        public bool $useTestDc = false,
    ) {}

    public static function generateId(): string
    {
        return bin2hex(random_bytes(6));
    }

    public function dbDir(string $dataRoot): string
    {
        return rtrim($dataRoot, '/') . "/profiles/{$this->id}/db";
    }

    public function filesDir(string $dataRoot): string
    {
        return rtrim($dataRoot, '/') . "/profiles/{$this->id}/files";
    }

    public function inboundTag(): string
    {
        return "in-{$this->id}";
    }

    public function outboundTag(): string
    {
        return "out-{$this->id}";
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string)($data['id'] ?? self::generateId()),
            name: (string)($data['name'] ?? 'Account'),
            localPort: (int)($data['localPort'] ?? 20001),
            apiId: (int)($data['apiId'] ?? 0),
            apiHash: (string)($data['apiHash'] ?? ''),
            fingerprint: DeviceFingerprint::fromArray(is_array($data['fingerprint'] ?? null) ? $data['fingerprint'] : []),
            proxy: ProxyConfig::fromArray(is_array($data['proxy'] ?? null) ? $data['proxy'] : []),
            pushMode: (string)($data['pushMode'] ?? 'foreground'),
            webPushEndpoint: (string)($data['webPushEndpoint'] ?? ''),
            ai: AiConfig::fromArray(is_array($data['ai'] ?? null) ? $data['ai'] : []),
            useTestDc: !empty($data['useTestDc']),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'localPort' => $this->localPort,
            'apiId' => $this->apiId,
            'apiHash' => $this->apiHash,
            'fingerprint' => $this->fingerprint->toArray(),
            'proxy' => $this->proxy->toArray(),
            'pushMode' => $this->pushMode,
            'webPushEndpoint' => $this->webPushEndpoint,
            'ai' => $this->ai->toArray(),
            'useTestDc' => $this->useTestDc,
        ];
    }
}