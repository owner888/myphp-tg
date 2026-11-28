<?php
declare(strict_types=1);

namespace MyPhpTg\Profile;

final class DeviceFingerprint
{
    public function __construct(
        public string $deviceModel = 'Pixel 9 Pro',
        public string $systemVersion = 'SDK 35',
        public string $appVersion = '11.4.0',
        public string $langCode = 'en',
    ) {}

    /** @return list<array{label: string, deviceModel: string, systemVersion: string, appVersion: string, langCode: string}> */
    public static function presets(): array
    {
        return [
            ['label' => 'Pixel 9 Pro (Android 15)', 'deviceModel' => 'Pixel 9 Pro', 'systemVersion' => 'SDK 35', 'appVersion' => '11.4.0', 'langCode' => 'en'],
            ['label' => 'Galaxy S24 Ultra (Android 14)', 'deviceModel' => 'SM-S928B', 'systemVersion' => 'SDK 34', 'appVersion' => '11.3.2', 'langCode' => 'en'],
            ['label' => 'Xiaomi 14 (Android 14)', 'deviceModel' => '23127PN0CG', 'systemVersion' => 'SDK 34', 'appVersion' => '11.2.0', 'langCode' => 'zh-hans'],
            ['label' => 'OnePlus 12 (Android 14)', 'deviceModel' => 'CPH2581', 'systemVersion' => 'SDK 34', 'appVersion' => '11.4.0', 'langCode' => 'en'],
            ['label' => 'iPhone 16 Pro (iOS 18.2)', 'deviceModel' => 'iPhone 16 Pro', 'systemVersion' => '18.2', 'appVersion' => '11.4.0', 'langCode' => 'en'],
        ];
    }

    public static function fromPreset(int $index): self
    {
        $list = self::presets();
        $p = $list[$index % count($list)];
        return new self($p['deviceModel'], $p['systemVersion'], $p['appVersion'], $p['langCode']);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            deviceModel: (string)($data['deviceModel'] ?? 'Pixel 9 Pro'),
            systemVersion: (string)($data['systemVersion'] ?? 'SDK 35'),
            appVersion: (string)($data['appVersion'] ?? '11.4.0'),
            langCode: (string)($data['langCode'] ?? 'en'),
        );
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'deviceModel' => $this->deviceModel,
            'systemVersion' => $this->systemVersion,
            'appVersion' => $this->appVersion,
            'langCode' => $this->langCode,
        ];
    }

    public function summary(): string
    {
        return "{$this->deviceModel} · {$this->systemVersion} · {$this->langCode}";
    }
}