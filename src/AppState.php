<?php
declare(strict_types=1);

namespace MyPhpTg;

use MyPhpTg\Profile\AccountProfile;
use MyPhpTg\Profile\DeviceFingerprint;
use MyPhpTg\Profile\ProfileStore;
use MyPhpTg\Profile\ProxyConfig;
use MyPhpTg\Proxy\SingBox;
use MyPhpTg\Td\AccountRuntime;
use MyPhpTg\Td\TdFfi;
use MyPhpTg\Td\TdManager;
use Throwable;

final class AppState
{
    public readonly ProfileStore $profiles;
    public readonly SingBox $singBox;
    public readonly TdManager $td;

    // Navigation & active selection
    public string $tab = 'accounts';
    public string $activeProfileId = '';
    public int $activeChatId = 0;
    public string $notice = '';

    // New profile form fields
    public string $formName = '';
    public string $formApiId = '';
    public string $formApiHash = '';
    public int $formPresetIndex = 0;
    public string $formDeviceModel = 'Pixel 9 Pro';
    public string $formSystemVersion = 'SDK 35';
    public string $formLangCode = 'en';
    public string $formProxyUri = '';
    public string $formPushMode = 'foreground'; // foreground | webpush

    // Auth & chat inputs
    public string $phoneInput = '';
    public string $codeInput = '';
    public string $passwordInput = '';
    public string $messageInput = '';

    public int $revision = 0;

    public function __construct(string $dataRoot, ?SingBox $singBox = null, ?TdFfi $tdFfi = null)
    {
        $this->profiles = new ProfileStore($dataRoot);
        $this->singBox = $singBox ?? new SingBox();
        $this->td = new TdManager($tdFfi ?? new TdFfi(), $dataRoot);

        $all = $this->profiles->all();
        if ($all !== []) {
            $this->activeProfileId = $all[0]->id;
            $this->tab = 'chats';
        }
    }

    public function activeProfile(): ?AccountProfile
    {
        return $this->activeProfileId !== '' ? $this->profiles->get($this->activeProfileId) : null;
    }

    public function activeRuntime(): ?AccountRuntime
    {
        $p = $this->activeProfile();
        return $p !== null ? $this->td->runtime($p->id) : null;
    }

    public function applyFingerprintPreset(int $index): void
    {
        $presets = DeviceFingerprint::presets();
        $this->formPresetIndex = $index % count($presets);
        $p = $presets[$this->formPresetIndex];
        $this->formDeviceModel = $p['deviceModel'];
        $this->formSystemVersion = $p['systemVersion'];
        $this->formLangCode = $p['langCode'];
        $this->revision++;
    }

    public function cycleFingerprintPreset(): void
    {
        $this->applyFingerprintPreset($this->formPresetIndex + 1);
    }

    public function togglePushMode(): void
    {
        $this->formPushMode = $this->formPushMode === 'foreground' ? 'webpush' : 'foreground';
        $this->revision++;
    }

    public function createProfile(): void
    {
        $name = trim($this->formName);
        if ($name === '') {
            $name = 'Account ' . ($this->profiles->count() + 1);
        }

        try {
            $proxy = ProxyConfig::fromUri($this->formProxyUri);
        } catch (Throwable $e) {
            $this->notice = 'Proxy error: ' . $e->getMessage();
            $this->revision++;
            return;
        }

        $fp = new DeviceFingerprint(
            deviceModel: trim($this->formDeviceModel) !== '' ? trim($this->formDeviceModel) : 'Pixel 9 Pro',
            systemVersion: trim($this->formSystemVersion) !== '' ? trim($this->formSystemVersion) : 'SDK 35',
            appVersion: '11.4.0',
            langCode: trim($this->formLangCode) !== '' ? trim($this->formLangCode) : 'en',
        );

        $profile = new AccountProfile(
            id: AccountProfile::generateId(),
            name: $name,
            localPort: $this->profiles->nextLocalPort(),
            apiId: (int)trim($this->formApiId),
            apiHash: trim($this->formApiHash),
            fingerprint: $fp,
            proxy: $proxy,
            pushMode: $this->formPushMode,
        );

        $this->profiles->saveProfile($profile);
        $this->activeProfileId = $profile->id;
        $this->activeChatId = 0;
        $this->formName = '';
        $this->formProxyUri = '';
        $this->notice = "Created isolated profile '{$profile->name}' (127.0.0.1:{$profile->localPort})";
        $this->singBox->applyProfiles($this->profiles->all());
        $this->revision++;
    }

    public function selectProfile(string $id): void
    {
        if ($this->profiles->get($id) === null) {
            return;
        }
        $this->activeProfileId = $id;
        $this->activeChatId = 0;
        $this->tab = 'chats';
        $this->revision++;
    }

    public function connectProfile(string $id): void
    {
        $profile = $this->profiles->get($id);
        if ($profile === null) {
            return;
        }
        $this->activeProfileId = $id;
        $this->singBox->applyProfiles($this->profiles->all());
        $ok = $this->td->startProfile($profile);
        $rt = $this->td->runtime($id);
        $this->notice = $ok
            ? "Connecting '{$profile->name}' via {$profile->proxy->summary()}…"
            : $rt->lastError;
        $this->revision++;
    }

    public function disconnectProfile(string $id): void
    {
        $this->td->stopProfile($id);
        $this->notice = 'Disconnected profile';
        $this->revision++;
    }

    public function deleteProfile(string $id): void
    {
        $this->td->stopProfile($id);
        $this->profiles->remove($id);
        if ($this->activeProfileId === $id) {
            $all = $this->profiles->all();
            $this->activeProfileId = $all[0]->id ?? '';
            $this->activeChatId = 0;
        }
        $this->singBox->applyProfiles($this->profiles->all());
        $this->notice = 'Removed profile';
        $this->revision++;
    }

    public function reloadProxyEngine(): void
    {
        $ok = $this->singBox->applyProfiles($this->profiles->all());
        $this->notice = $ok
            ? 'sing-box reloaded (' . count($this->profiles->all()) . ' profiles)'
            : 'sing-box reload skipped/failed: ' . $this->singBox->lastError();
        $this->revision++;
    }

    public function stopProxyEngine(): void
    {
        $this->singBox->stop();
        $this->notice = 'sing-box stopped';
        $this->revision++;
    }

    public function submitPhone(): void
    {
        if ($this->activeProfileId !== '' && trim($this->phoneInput) !== '') {
            $this->td->submitPhone($this->activeProfileId, $this->phoneInput);
            $this->notice = 'Phone submitted';
            $this->revision++;
        }
    }

    public function submitCode(): void
    {
        if ($this->activeProfileId !== '' && trim($this->codeInput) !== '') {
            $this->td->submitCode($this->activeProfileId, $this->codeInput);
            $this->codeInput = '';
            $this->notice = 'Code submitted';
            $this->revision++;
        }
    }

    public function submitPassword(): void
    {
        if ($this->activeProfileId !== '' && $this->passwordInput !== '') {
            $this->td->submitPassword($this->activeProfileId, $this->passwordInput);
            $this->passwordInput = '';
            $this->notice = '2FA password submitted';
            $this->revision++;
        }
    }

    public function openChat(int $chatId): void
    {
        $this->activeChatId = $chatId;
        if ($this->activeProfileId !== '') {
            $this->td->loadChatHistory($this->activeProfileId, $chatId);
        }
        $this->revision++;
    }

    public function closeChat(): void
    {
        $this->activeChatId = 0;
        $this->revision++;
    }

    public function sendMessage(): void
    {
        if ($this->activeProfileId === '' || $this->activeChatId === 0) {
            return;
        }
        $text = trim($this->messageInput);
        if ($text === '') {
            return;
        }
        $this->td->sendTextMessage($this->activeProfileId, $this->activeChatId, $text);
        $this->messageInput = '';
        $this->revision++;
    }
}