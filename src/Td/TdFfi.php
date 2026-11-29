<?php
declare(strict_types=1);

namespace MyPhpTg\Td;

use FFI;
use Throwable;

/**
 * Minimal ext-ffi binding to TDLib's JSON interface (libtdjson.so / .dylib).
 */
final class TdFfi
{
    private const string CDEF = <<<'C'
        int td_create_client_id(void);
        void td_send(int client_id, const char *request);
        const char *td_receive(double timeout);
        const char *td_execute(const char *request);
    C;

    private ?FFI $ffi = null;
    public bool $available = false;
    public string $loadError = '';

    public function __construct(?string $libraryPath = null)
    {
        if (!extension_loaded('ffi')) {
            $this->loadError = 'ext-ffi is not loaded';
            return;
        }

        $candidates = $libraryPath !== null ? [$libraryPath] : [
            'libtdjson.so',
            'libtdjson.dylib',
        ];

        foreach ($candidates as $lib) {
            try {
                $this->ffi = FFI::cdef(self::CDEF, $lib);
                $this->available = true;
                $this->loadError = '';
                // Quiet TDLib's own stderr spam (level 1 = errors only)
                $this->execute(['@type' => 'setLogVerbosityLevel', 'new_verbosity_level' => 1]);
                return;
            } catch (Throwable $e) {
                $this->loadError = $e->getMessage();
            }
        }
    }

    public function version(): string
    {
        if (!$this->available) {
            return 'unavailable';
        }
        $res = $this->execute(['@type' => 'getOption', 'name' => 'version']);
        return is_string($res['value'] ?? null) ? $res['value'] : 'unknown';
    }

    public function createClientId(): int
    {
        if (!$this->available || $this->ffi === null) {
            return 0;
        }
        return (int)$this->ffi->td_create_client_id();
    }

    /** @param array<string, mixed> $request */
    public function send(int $clientId, array $request): void
    {
        if (!$this->available || $this->ffi === null || $clientId <= 0) {
            return;
        }
        $json = (string)json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->ffi->td_send($clientId, $json);
    }

    /**
     * Non-blocking receive (pass timeout = 0.0 on the UI thread).
     *
     * @return array<string, mixed>|null
     */
    public function receive(float $timeout = 0.0): ?array
    {
        if (!$this->available || $this->ffi === null) {
            return null;
        }
        $res = $this->ffi->td_receive($timeout);
        if ($res === null) {
            return null;
        }
        $json = is_string($res) ? $res : FFI::string($res);
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Synchronous TDLib call (only for TDLib methods documented as synchronous).
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    public function execute(array $request): ?array
    {
        if (!$this->available || $this->ffi === null) {
            return null;
        }
        $json = (string)json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $res = $this->ffi->td_execute($json);
        if ($res === null) {
            return null;
        }
        $raw = is_string($res) ? $res : FFI::string($res);
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}