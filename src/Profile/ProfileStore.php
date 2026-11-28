<?php
declare(strict_types=1);

namespace MyPhpTg\Profile;

final class ProfileStore
{
    private const int BASE_PORT = 20001;

    /** @var array<string, AccountProfile> */
    private array $profiles = [];

    private string $filePath;

    public function __construct(
        public readonly string $dataRoot,
    ) {
        $this->filePath = rtrim($dataRoot, '/') . '/profiles.json';
        $this->load();
    }

    /** @return list<AccountProfile> */
    public function all(): array
    {
        return array_values($this->profiles);
    }

    public function get(string $id): ?AccountProfile
    {
        return $this->profiles[$id] ?? null;
    }

    public function count(): int
    {
        return count($this->profiles);
    }

    public function nextLocalPort(): int
    {
        $used = [];
        foreach ($this->profiles as $p) {
            $used[$p->localPort] = true;
        }
        $port = self::BASE_PORT;
        while (isset($used[$port])) {
            $port++;
        }
        return $port;
    }

    public function saveProfile(AccountProfile $profile): void
    {
        $this->profiles[$profile->id] = $profile;
        $this->persist();
    }

    public function remove(string $id): void
    {
        unset($this->profiles[$id]);
        $this->persist();
    }

    private function load(): void
    {
        if (!is_file($this->filePath)) {
            return;
        }
        $raw = @file_get_contents($this->filePath);
        if (!is_string($raw) || $raw === '') {
            return;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return;
        }
        foreach ($decoded as $item) {
            if (is_array($item)) {
                $p = AccountProfile::fromArray($item);
                $this->profiles[$p->id] = $p;
            }
        }
    }

    private function persist(): void
    {
        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $list = array_map(static fn(AccountProfile $p) => $p->toArray(), array_values($this->profiles));
        @file_put_contents($this->filePath, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}