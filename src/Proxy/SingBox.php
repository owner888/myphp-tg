<?php
declare(strict_types=1);

namespace MyPhpTg\Proxy;

use FFI;
use MyPhpTg\Profile\AccountProfile;
use Throwable;

/**
 * FFI bridge to libsingbox.so (Go c-shared proxy core).
 * Maps each AccountProfile to an isolated local SOCKS5 inbound (127.0.0.1:<localPort>)
 * routed strictly to its dedicated outbound.
 */
final class SingBox
{
    private const string CDEF = <<<'C'
        int singbox_start(const char *config_json);
        int singbox_reload(const char *config_json);
        int singbox_stop(void);
        int singbox_is_running(void);
        const char *singbox_last_error(void);
        const char *singbox_version(void);
    C;

    private ?FFI $ffi = null;
    public bool $available = false;
    public string $loadError = '';
    public string $lastAppliedConfig = '';

    public function __construct(?string $libraryPath = null)
    {
        if (!extension_loaded('ffi')) {
            $this->loadError = 'ext-ffi is not loaded';
            return;
        }

        $candidates = $libraryPath !== null ? [$libraryPath] : [
            'libsingbox.so',
            'libsingbox.dylib',
        ];

        foreach ($candidates as $lib) {
            try {
                $this->ffi = FFI::cdef(self::CDEF, $lib);
                $this->available = true;
                $this->loadError = '';
                return;
            } catch (Throwable $e) {
                $this->loadError = $e->getMessage();
            }
        }
    }

    public function version(): string
    {
        if (!$this->available || $this->ffi === null) {
            return 'unavailable';
        }
        $res = $this->ffi->singbox_version();
        return is_string($res) ? $res : ($res !== null ? FFI::string($res) : 'unknown');
    }

    public function isRunning(): bool
    {
        if (!$this->available || $this->ffi === null) {
            return false;
        }
        return (int)$this->ffi->singbox_is_running() === 1;
    }

    public function lastError(): string
    {
        if (!$this->available || $this->ffi === null) {
            return $this->loadError;
        }
        $res = $this->ffi->singbox_last_error();
        return is_string($res) ? $res : ($res !== null ? FFI::string($res) : '');
    }

    /**
     * Builds an isolated sing-box JSON configuration for all accounts.
     *
     * @param list<AccountProfile> $profiles
     * @return array<string, mixed>
     */
    public static function buildConfig(array $profiles): array
    {
        $inbounds = [];
        $outbounds = [];
        $rules = [];

        foreach ($profiles as $p) {
            if ($p->proxy->isDirect()) {
                continue;
            }
            $inTag = $p->inboundTag();
            $outTag = $p->outboundTag();

            $inbounds[] = [
                'type' => 'socks',
                'tag' => $inTag,
                'listen' => '127.0.0.1',
                'listen_port' => $p->localPort,
            ];
            $outbounds[] = $p->proxy->toSingBoxOutbound($outTag);
            $rules[] = [
                'inbound' => [$inTag],
                'outbound' => $outTag,
            ];
        }

        $outbounds[] = ['type' => 'direct', 'tag' => 'direct'];

        return [
            'log' => ['level' => 'warn'],
            'inbounds' => $inbounds,
            'outbounds' => $outbounds,
            'route' => [
                'rules' => $rules,
                'final' => 'direct',
            ],
        ];
    }

    /**
     * Applies all profiles to sing-box (starts or hot-reloads; stops if no proxied profiles exist).
     *
     * @param list<AccountProfile> $profiles
     */
    public function applyProfiles(array $profiles): bool
    {
        $config = self::buildConfig($profiles);
        $json = (string)json_encode($config, JSON_UNESCAPED_SLASHES);
        $this->lastAppliedConfig = $json;

        if (!$this->available || $this->ffi === null) {
            return false;
        }
        if ($config['inbounds'] === []) {
            $this->stop();
            return true;
        }
        return (int)$this->ffi->singbox_reload($json) === 0;
    }

    public function stop(): void
    {
        if ($this->available && $this->ffi !== null) {
            $this->ffi->singbox_stop();
        }
    }
}