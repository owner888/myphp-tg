<?php
declare(strict_types=1);

namespace MyPhpTg;

use MyPHP\UI\Image;
use MyPhpTg\Ai\AiClient;
use MyPhpTg\Ai\AiConfig;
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
    public readonly AiClient $ai;

    // Navigation & active selection
    public string $tab = 'accounts';
    public string $activeProfileId = '';
    public int $activeChatId = 0;
    public string $editingProfileId = '';
    public string $notice = '';

    // Profile create/edit form fields
    public string $formName = '';
    public string $formApiId = '';
    public string $formApiHash = '';
    public bool $formUseTestDc = false;
    public int $formPresetIndex = 0;
    public string $formDeviceModel = 'Pixel 9 Pro';
    public string $formSystemVersion = 'SDK 35';
    public string $formLangCode = 'en';
    public string $formProxyUri = '';
    public string $formPushMode = 'foreground'; // foreground | webpush
    public string $formWebPushEndpoint = '';

    // Per-account AI form fields
    public bool $formAiEnabled = false;
    public string $formAiBaseUrl = 'https://api.openai.com/v1';
    public string $formAiApiKey = '';
    public string $formAiModel = 'gpt-4o-mini';
    public string $formAiSystemPrompt = 'You are a concise, helpful Telegram assistant. Reply naturally in the same language as the user.';
    public string $formAiTranslateTo = '';
    public bool $formAiAutoReply = false;

    // Auth & chat inputs
    public string $phoneInput = '';
    public string $codeInput = '';
    public string $passwordInput = '';
    public string $messageInput = '';

    /** @var array<string, Image> cached decoded photos by path */
    private array $imageCache = [];

    public int $revision = 0;

    public function __construct(string $dataRoot, ?SingBox $singBox = null, ?TdFfi $tdFfi = null)
    {
        $this->profiles = new ProfileStore($dataRoot);
        $this->singBox = $singBox ?? new SingBox();
        $this->td = new TdManager($tdFfi ?? new TdFfi(), $dataRoot);
        $this->ai = new AiClient();
        $this->td->onNewMessage = $this->onIncomingMessage(...);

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
        if ($this->formPushMode === 'webpush' && $this->formWebPushEndpoint === '') {
            $this->generateWebPushEndpoint();
            return;
        }
        $this->revision++;
    }

    public function generateWebPushEndpoint(): void
    {
        $channel = bin2hex(random_bytes(12));
        $this->formWebPushEndpoint = "https://push.example.com/push/{$channel}";
        $this->revision++;
    }

    public function toggleTestDc(): void
    {
        $this->formUseTestDc = !$this->formUseTestDc;
        $this->revision++;
    }

    public function toggleAiEnabled(): void
    {
        $this->formAiEnabled = !$this->formAiEnabled;
        $this->revision++;
    }

    public function toggleAiAutoReply(): void
    {
        $this->formAiAutoReply = !$this->formAiAutoReply;
        $this->revision++;
    }

    public function startEditProfile(string $id): void
    {
        $p = $this->profiles->get($id);
        if ($p === null) {
            return;
        }
        $this->editingProfileId = $p->id;
        $this->formName = $p->name;
        $this->formApiId = $p->apiId > 0 ? (string)$p->apiId : '';
        $this->formApiHash = $p->apiHash;
        $this->formUseTestDc = $p->useTestDc;
        $this->formDeviceModel = $p->fingerprint->deviceModel;
        $this->formSystemVersion = $p->fingerprint->systemVersion;
        $this->formLangCode = $p->fingerprint->langCode;
        $this->formProxyUri = $p->proxy->rawUri;
        $this->formPushMode = $p->pushMode;
        $this->formWebPushEndpoint = $p->webPushEndpoint;
        $this->formAiEnabled = $p->ai->enabled;
        $this->formAiBaseUrl = $p->ai->baseUrl;
        $this->formAiApiKey = $p->ai->apiKey;
        $this->formAiModel = $p->ai->model;
        $this->formAiSystemPrompt = $p->ai->systemPrompt;
        $this->formAiTranslateTo = $p->ai->autoTranslateTo;
        $this->formAiAutoReply = $p->ai->autoReply;
        $this->notice = "Editing profile '{$p->name}'";
        $this->revision++;
    }

    public function cancelEdit(): void
    {
        $this->editingProfileId = '';
        $this->resetForm();
        $this->notice = '';
        $this->revision++;
    }

    public function saveProfileForm(): void
    {
        $existing = $this->editingProfileId !== '' ? $this->profiles->get($this->editingProfileId) : null;
        $name = trim($this->formName);
        if ($name === '') {
            $name = $existing !== null ? $existing->name : ('Account ' . ($this->profiles->count() + 1));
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

        $ai = new AiConfig(
            enabled: $this->formAiEnabled,
            baseUrl: trim($this->formAiBaseUrl) !== '' ? trim($this->formAiBaseUrl) : 'https://api.openai.com/v1',
            apiKey: trim($this->formAiApiKey),
            model: trim($this->formAiModel) !== '' ? trim($this->formAiModel) : 'gpt-4o-mini',
            systemPrompt: trim($this->formAiSystemPrompt) !== '' ? trim($this->formAiSystemPrompt) : 'You are a concise, helpful Telegram assistant.',
            autoTranslateTo: trim($this->formAiTranslateTo),
            autoReply: $this->formAiAutoReply,
        );

        $profile = new AccountProfile(
            id: $existing !== null ? $existing->id : AccountProfile::generateId(),
            name: $name,
            localPort: $existing !== null ? $existing->localPort : $this->profiles->nextLocalPort(),
            apiId: (int)trim($this->formApiId),
            apiHash: trim($this->formApiHash),
            fingerprint: $fp,
            proxy: $proxy,
            pushMode: $this->formPushMode,
            webPushEndpoint: trim($this->formWebPushEndpoint),
            ai: $ai,
            useTestDc: $this->formUseTestDc,
        );

        $this->profiles->saveProfile($profile);
        $this->activeProfileId = $profile->id;
        $this->activeChatId = 0;
        $wasEditing = $existing !== null;
        $this->editingProfileId = '';
        $this->resetForm();
        $this->notice = $wasEditing
            ? "Updated profile '{$profile->name}' (127.0.0.1:{$profile->localPort})"
            : "Created isolated profile '{$profile->name}' (127.0.0.1:{$profile->localPort})";
        $this->singBox->applyProfiles($this->profiles->all());
        $this->revision++;
    }

    public function createProfile(): void
    {
        $this->saveProfileForm();
    }

    private function resetForm(): void
    {
        $this->formName = '';
        $this->formProxyUri = '';
        $this->formUseTestDc = false;
        $this->formPushMode = 'foreground';
        $this->formWebPushEndpoint = '';
        $this->formAiEnabled = false;
        $this->formAiApiKey = '';
        $this->formAiTranslateTo = '';
        $this->formAiAutoReply = false;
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
            ? "Connecting '{$profile->name}' via {$profile->proxy->summary()}" . ($profile->useTestDc ? ' [Test DC]' : '') . '…'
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
        if ($this->editingProfileId === $id) {
            $this->cancelEdit();
        }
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

    /** @param array{fileId: int, localPath: string} $msg */
    public function resolveMediaPath(array $msg): string
    {
        if ($msg['localPath'] !== '' && is_file($msg['localPath'])) {
            return $msg['localPath'];
        }
        $rt = $this->activeRuntime();
        $fid = $msg['fileId'];
        if ($rt !== null && $fid > 0 && isset($rt->filePaths[$fid]) && is_file($rt->filePaths[$fid])) {
            return $rt->filePaths[$fid];
        }
        return '';
    }

    public function photoImage(string $path): ?Image
    {
        if ($path === '' || !is_file($path)) {
            return null;
        }
        if (isset($this->imageCache[$path])) {
            return $this->imageCache[$path];
        }
        try {
            $img = Image::file($path);
            $this->imageCache[$path] = $img;
            return $img;
        } catch (Throwable) {
            return null;
        }
    }

    public function downloadMedia(int $fileId): void
    {
        if ($this->activeProfileId === '' || $fileId <= 0) {
            return;
        }
        $this->td->downloadFile($this->activeProfileId, $fileId, 24);
        $this->notice = "Downloading file #{$fileId}…";
        $this->revision++;
    }

    public function playVoice(int $fileId, string $localPath): void
    {
        if ($localPath === '' || !is_file($localPath)) {
            $this->downloadMedia($fileId);
            return;
        }
        $this->notice = 'Voice ready: ' . basename($localPath);
        $this->revision++;
    }

    public static function formatDuration(int $seconds): string
    {
        $m = intdiv(max(0, $seconds), 60);
        $s = max(0, $seconds) % 60;
        return sprintf('%d:%02d', $m, $s);
    }

    public function requestAiSuggestion(): void
    {
        $p = $this->activeProfile();
        $rt = $this->activeRuntime();
        if ($p === null || $rt === null || $this->activeChatId === 0) {
            return;
        }
        $chatId = $this->activeChatId;
        $this->notice = 'Generating AI suggestion…';
        $this->ai->suggestReplyAsync($p->ai, $rt->messagesFor($chatId), function (string $reply, string $err) use ($rt, $chatId): void {
            if ($err !== '') {
                $this->notice = 'AI error: ' . $err;
            } else {
                $rt->aiSuggestions[$chatId] = $reply;
                $this->notice = 'AI suggestion ready';
            }
            $this->revision++;
        });
        $this->revision++;
    }

    public function useAiSuggestion(): void
    {
        $rt = $this->activeRuntime();
        if ($rt === null || $this->activeChatId === 0) {
            return;
        }
        $suggestion = $rt->aiSuggestions[$this->activeChatId] ?? '';
        if ($suggestion !== '') {
            $this->messageInput = $suggestion;
            unset($rt->aiSuggestions[$this->activeChatId]);
            $this->revision++;
        }
    }

    /** @param array{id: int, sender: string, text: string, outgoing: bool, date: int} $msg */
    private function onIncomingMessage(string $profileId, int $chatId, array $msg): void
    {
        if ($msg['outgoing'] || trim($msg['text']) === '') {
            return;
        }
        $p = $this->profiles->get($profileId);
        if ($p === null || !$p->ai->isReady()) {
            return;
        }
        $rt = $this->td->runtime($profileId);
        if ($p->ai->autoTranslateTo !== '') {
            $msgId = $msg['id'];
            $this->ai->translateAsync($p->ai, $msg['text'], function (string $translated, string $err) use ($rt, $chatId, $msgId): void {
                if ($err === '' && $translated !== '') {
                    foreach ($rt->messages[$chatId] as &$item) {
                        if ($item['id'] === $msgId) {
                            $item['translation'] = $translated;
                            break;
                        }
                    }
                    unset($item);
                    $this->revision++;
                }
            });
        }
        if ($p->ai->autoReply) {
            $this->ai->suggestReplyAsync($p->ai, $rt->messagesFor($chatId), function (string $reply, string $err) use ($profileId, $chatId): void {
                if ($err === '' && $reply !== '') {
                    $this->td->sendTextMessage($profileId, $chatId, $reply);
                    $this->revision++;
                }
            });
        }
    }
}