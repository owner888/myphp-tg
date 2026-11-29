<?php
declare(strict_types=1);

namespace MyPhpTg\Td;

use Closure;
use MyPhpTg\Profile\AccountProfile;

/**
 * Coordinates multiple isolated TDLib client_id instances in a single process.
 * Each profile has its own client_id, db/files directory, device fingerprint, and local SOCKS5 proxy port.
 */
final class TdManager
{
    /** @var array<string, AccountRuntime> profileId => runtime */
    private array $runtimes = [];

    /** @var array<int, string> clientId => profileId */
    private array $clientToProfile = [];

    /** @var array<string, AccountProfile> profileId => profile */
    private array $profiles = [];

    public ?Closure $onUpdate = null;

    /** @var (Closure(string $profileId, int $chatId, array{id: int, sender: string, text: string, outgoing: bool, date: int}): void)|null */
    public ?Closure $onNewMessage = null;

    public function __construct(
        public readonly TdFfi $ffi,
        public readonly string $dataRoot,
    ) {}

    public function runtime(string $profileId): AccountRuntime
    {
        return $this->runtimes[$profileId] ??= new AccountRuntime($profileId);
    }

    public function startProfile(AccountProfile $profile): bool
    {
        $rt = $this->runtime($profile->id);
        $this->profiles[$profile->id] = $profile;

        if (!$this->ffi->available) {
            $rt->authState = 'error';
            $rt->lastError = 'libtdjson.so not loaded (' . $this->ffi->loadError . ')';
            return false;
        }
        if ($profile->apiId <= 0 || $profile->apiHash === '') {
            $rt->authState = 'error';
            $rt->lastError = 'Set api_id and api_hash first (my.telegram.org)';
            return false;
        }
        if ($rt->clientId > 0 && $rt->authState !== 'closed' && $rt->authState !== 'offline') {
            return true;
        }

        @mkdir($profile->dbDir($this->dataRoot), 0755, true);
        @mkdir($profile->filesDir($this->dataRoot), 0755, true);

        $clientId = $this->ffi->createClientId();
        if ($clientId <= 0) {
            $rt->authState = 'error';
            $rt->lastError = 'td_create_client_id failed';
            return false;
        }

        $rt->clientId = $clientId;
        $rt->authState = 'connecting';
        $rt->lastError = '';
        $this->clientToProfile[$clientId] = $profile->id;

        // Bind per-account isolated local SOCKS5 port hosted by libsingbox.so
        if (!$profile->proxy->isDirect()) {
            $this->ffi->send($clientId, [
                '@type' => 'addProxy',
                'server' => '127.0.0.1',
                'port' => $profile->localPort,
                'enable' => true,
                'type' => ['@type' => 'proxyTypeSocks5', 'username' => '', 'password' => ''],
            ]);
        }

        // Kick off TDLib authorization flow
        $this->ffi->send($clientId, ['@type' => 'getAuthorizationState']);
        return true;
    }

    public function stopProfile(string $profileId): void
    {
        $rt = $this->runtimes[$profileId] ?? null;
        if ($rt === null || $rt->clientId <= 0) {
            return;
        }
        $this->ffi->send($rt->clientId, ['@type' => 'close']);
        unset($this->clientToProfile[$rt->clientId]);
        $rt->clientId = 0;
        $rt->authState = 'closed';
    }

    public function submitPhone(string $profileId, string $phoneNumber): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0) {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'setAuthenticationPhoneNumber',
            'phone_number' => trim($phoneNumber),
        ]);
    }

    public function submitCode(string $profileId, string $code): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0) {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'checkAuthenticationCode',
            'code' => trim($code),
        ]);
    }

    public function submitPassword(string $profileId, string $password): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0) {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'checkAuthenticationPassword',
            'password' => $password,
        ]);
    }

    public function loadChats(string $profileId, int $limit = 50): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0) {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'loadChats',
            'chat_list' => ['@type' => 'chatListMain'],
            'limit' => $limit,
        ]);
    }

    public function loadChatHistory(string $profileId, int $chatId, int $limit = 30): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0) {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'getChatHistory',
            'chat_id' => $chatId,
            'from_message_id' => 0,
            'offset' => 0,
            'limit' => $limit,
            'only_local' => false,
            '@extra' => "history:{$chatId}",
        ]);
    }

    /** Registers an isolated per-account WebPush endpoint (no shared device token across accounts). */
    public function registerWebPush(string $profileId, string $endpoint, string $p256dhKey = '', string $authSecret = ''): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0 || trim($endpoint) === '') {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'registerDevice',
            'device_token' => [
                '@type' => 'deviceTokenWebPush',
                'endpoint' => trim($endpoint),
                'p256dh_base64url_key' => $p256dhKey,
                'auth_base64url_secret' => $authSecret,
            ],
            'other_user_ids' => [],
        ]);
    }

    /** Feeds an encrypted push payload forwarded by the gateway into this profile's TDLib instance. */
    public function processPushNotification(string $profileId, string $payload): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0 || $payload === '') {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'processPushNotification',
            'payload' => $payload,
        ]);
    }

    /** Requests TDLib to download a photo/voice/document file asynchronously. */
    public function downloadFile(string $profileId, int $fileId, int $priority = 16): void
    {
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0 || $fileId <= 0) {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'downloadFile',
            'file_id' => $fileId,
            'priority' => $priority,
            'offset' => 0,
            'limit' => 0,
            'synchronous' => false,
        ]);
    }

    public function sendTextMessage(string $profileId, int $chatId, string $text): void
    {
        $text = trim($text);
        $rt = $this->runtime($profileId);
        if ($rt->clientId <= 0 || $text === '') {
            return;
        }
        $this->ffi->send($rt->clientId, [
            '@type' => 'sendMessage',
            'chat_id' => $chatId,
            'input_message_content' => [
                '@type' => 'inputMessageText',
                'text' => ['@type' => 'formattedText', 'text' => $text],
            ],
        ]);
    }

    /**
     * Drains up to $maxUpdates non-blocking updates per frame.
     */
    public function pollOnce(int $maxUpdates = 64): int
    {
        if (!$this->ffi->available) {
            return 0;
        }
        $processed = 0;
        while ($processed < $maxUpdates) {
            $update = $this->ffi->receive(0.0);
            if ($update === null) {
                break;
            }
            $this->handleUpdate($update);
            $processed++;
        }
        if ($processed > 0 && $this->onUpdate !== null) {
            ($this->onUpdate)();
        }
        return $processed;
    }

    /** @param array<string, mixed> $u */
    public function handleUpdate(array $u): void
    {
        $clientId = (int)($u['@client_id'] ?? 0);
        $profileId = $this->clientToProfile[$clientId] ?? null;
        if ($profileId === null) {
            return;
        }
        $rt = $this->runtime($profileId);
        $type = (string)($u['@type'] ?? '');

        switch ($type) {
            case 'updateAuthorizationState':
                $stateType = (string)($u['authorization_state']['@type'] ?? '');
                $this->handleAuthState($profileId, $rt, $stateType);
                break;

            case 'error':
                $rt->lastError = (string)($u['message'] ?? 'Unknown TDLib error');
                break;

            case 'updateUser':
                $user = is_array($u['user'] ?? null) ? $u['user'] : [];
                $uid = (int)($user['id'] ?? 0);
                if ($uid > 0) {
                    $name = trim(((string)($user['first_name'] ?? '')) . ' ' . ((string)($user['last_name'] ?? '')));
                    if ($name !== '') {
                        $rt->users[$uid] = $name;
                    }
                }
                break;

            case 'user':
                $uid = (int)($u['id'] ?? 0);
                $first = (string)($u['first_name'] ?? '');
                $last = (string)($u['last_name'] ?? '');
                $full = trim("{$first} {$last}");
                if ($uid > 0 && $full !== '') {
                    $rt->users[$uid] = $full;
                }
                if ((string)($u['@extra'] ?? '') === 'me') {
                    $rt->meId = $uid;
                    $rt->meName = $full;
                    $rt->meUsername = (string)($u['usernames']['editable_username'] ?? '');
                }
                break;

            case 'updateNewChat':
                $chat = is_array($u['chat'] ?? null) ? $u['chat'] : [];
                $chatId = (int)($chat['id'] ?? 0);
                if ($chatId !== 0) {
                    $rt->chats[$chatId] = [
                        'id' => $chatId,
                        'title' => (string)($chat['title'] ?? 'Chat'),
                        'lastMessage' => self::extractMessageText($chat['last_message'] ?? null),
                        'unreadCount' => (int)($chat['unread_count'] ?? 0),
                        'order' => self::extractMainOrder($chat['positions'] ?? []),
                    ];
                }
                break;

            case 'updateChatLastMessage':
                $chatId = (int)($u['chat_id'] ?? 0);
                if (isset($rt->chats[$chatId])) {
                    $rt->chats[$chatId]['lastMessage'] = self::extractMessageText($u['last_message'] ?? null);
                    $order = self::extractMainOrder($u['positions'] ?? []);
                    if ($order !== '0') {
                        $rt->chats[$chatId]['order'] = $order;
                    }
                }
                break;

            case 'updateChatReadInbox':
                $chatId = (int)($u['chat_id'] ?? 0);
                if (isset($rt->chats[$chatId])) {
                    $rt->chats[$chatId]['unreadCount'] = (int)($u['unread_count'] ?? 0);
                }
                break;

            case 'updateFile':
                $file = is_array($u['file'] ?? null) ? $u['file'] : [];
                $fid = (int)($file['id'] ?? 0);
                $completed = !empty($file['local']['is_downloading_completed']);
                $path = (string)($file['local']['path'] ?? '');
                if ($fid > 0 && $completed && $path !== '') {
                    $rt->filePaths[$fid] = $path;
                }
                break;

            case 'updateNewMessage':
                $msg = is_array($u['message'] ?? null) ? $u['message'] : [];
                $chatId = (int)($msg['chat_id'] ?? 0);
                if ($chatId !== 0) {
                    $norm = self::normalizeMessage($msg, $rt->users, $rt->filePaths);
                    $rt->messages[$chatId][] = $norm;
                    if ($norm['mediaType'] === 'photo' && $norm['fileId'] > 0 && $norm['localPath'] === '') {
                        $this->downloadFile($profileId, $norm['fileId'], 8);
                    }
                    if ($this->onNewMessage !== null) {
                        ($this->onNewMessage)($profileId, $chatId, $norm);
                    }
                }
                break;

            case 'messages':
                $extra = (string)($u['@extra'] ?? '');
                if (str_starts_with($extra, 'history:')) {
                    $chatId = (int)substr($extra, 8);
                    $raw = is_array($u['messages'] ?? null) ? $u['messages'] : [];
                    $normalized = array_map(static fn(array $m) => self::normalizeMessage($m, $rt->users, $rt->filePaths), array_reverse($raw));
                    $rt->messages[$chatId] = $normalized;
                    foreach ($normalized as $nm) {
                        if ($nm['mediaType'] === 'photo' && $nm['fileId'] > 0 && $nm['localPath'] === '') {
                            $this->downloadFile($profileId, $nm['fileId'], 8);
                        }
                    }
                }
                break;
        }
    }

    private function handleAuthState(string $profileId, AccountRuntime $rt, string $stateType): void
    {
        switch ($stateType) {
            case 'authorizationStateWaitTdlibParameters':
                $rt->authState = 'waitTdlibParameters';
                $profile = $this->profiles[$profileId] ?? null;
                if ($profile !== null) {
                    $this->ffi->send($rt->clientId, [
                        '@type' => 'setTdlibParameters',
                        'use_test_dc' => $profile->useTestDc,
                        'database_directory' => $profile->dbDir($this->dataRoot),
                        'files_directory' => $profile->filesDir($this->dataRoot),
                        'use_file_database' => true,
                        'use_chat_info_database' => true,
                        'use_message_database' => true,
                        'use_secret_chats' => true,
                        'api_id' => $profile->apiId,
                        'api_hash' => $profile->apiHash,
                        'system_language_code' => $profile->fingerprint->langCode,
                        'device_model' => $profile->fingerprint->deviceModel,
                        'system_version' => $profile->fingerprint->systemVersion,
                        'application_version' => $profile->fingerprint->appVersion,
                    ]);
                }
                break;

            case 'authorizationStateWaitPhoneNumber':
                $rt->authState = 'waitPhoneNumber';
                break;

            case 'authorizationStateWaitCode':
                $rt->authState = 'waitCode';
                break;

            case 'authorizationStateWaitPassword':
                $rt->authState = 'waitPassword';
                break;

            case 'authorizationStateReady':
                $rt->authState = 'ready';
                $rt->lastError = '';
                $this->ffi->send($rt->clientId, ['@type' => 'getMe', '@extra' => 'me']);
                $this->loadChats($profileId);
                break;

            case 'authorizationStateClosed':
                $rt->authState = 'closed';
                break;
        }
    }

    /** @param array<string, mixed>|null $msg */
    private static function extractMessageText(?array $msg): string
    {
        if (!is_array($msg)) {
            return '';
        }
        $content = is_array($msg['content'] ?? null) ? $msg['content'] : [];
        $type = (string)($content['@type'] ?? '');
        return match ($type) {
            'messageText' => (string)($content['text']['text'] ?? ''),
            'messagePhoto' => '[Photo] ' . (string)($content['caption']['text'] ?? ''),
            'messageVideo' => '[Video] ' . (string)($content['caption']['text'] ?? ''),
            'messageVoiceNote' => '[Voice]',
            'messageSticker' => '[Sticker]',
            'messageDocument' => '[File]',
            default => $type !== '' ? "[{$type}]" : '',
        };
    }

    /** @param list<array<string, mixed>> $positions */
    private static function extractMainOrder(array $positions): string
    {
        foreach ($positions as $pos) {
            if (($pos['list']['@type'] ?? '') === 'chatListMain') {
                return (string)($pos['order'] ?? '0');
            }
        }
        return '0';
    }

    /**
     * @param array<string, mixed> $msg
     * @return array{id: int, sender: string, text: string, outgoing: bool, date: int}
     */
    /**
     * @param array<string, mixed> $msg
     * @param array<int, string> $users
     * @param array<int, string> $filePaths
     * @return array{id: int, sender: string, text: string, outgoing: bool, date: int, mediaType: string, fileId: int, localPath: string, duration: int}
     */
    private static function normalizeMessage(array $msg, array $users = [], array $filePaths = []): array
    {
        $outgoing = !empty($msg['is_outgoing']);
        $sender = 'Me';
        if (!$outgoing) {
            $uid = (int)($msg['sender_id']['user_id'] ?? 0);
            $sender = $uid > 0 && isset($users[$uid]) ? $users[$uid] : ($uid > 0 ? "User {$uid}" : 'Peer');
        }

        $content = is_array($msg['content'] ?? null) ? $msg['content'] : [];
        $cType = (string)($content['@type'] ?? '');
        $mediaType = 'text';
        $fileId = 0;
        $localPath = '';
        $duration = 0;

        if ($cType === 'messagePhoto') {
            $mediaType = 'photo';
            $sizes = is_array($content['photo']['sizes'] ?? null) ? $content['photo']['sizes'] : [];
            if ($sizes !== []) {
                $best = $sizes[count($sizes) - 1];
                $file = is_array($best['photo'] ?? null) ? $best['photo'] : [];
                $fileId = (int)($file['id'] ?? 0);
                if (!empty($file['local']['is_downloading_completed'])) {
                    $localPath = (string)($file['local']['path'] ?? '');
                }
            }
        } elseif ($cType === 'messageVoiceNote') {
            $mediaType = 'voice';
            $vn = is_array($content['voice_note'] ?? null) ? $content['voice_note'] : [];
            $duration = (int)($vn['duration'] ?? 0);
            $file = is_array($vn['voice'] ?? null) ? $vn['voice'] : [];
            $fileId = (int)($file['id'] ?? 0);
            if (!empty($file['local']['is_downloading_completed'])) {
                $localPath = (string)($file['local']['path'] ?? '');
            }
        } elseif ($cType === 'messageVideo') {
            $mediaType = 'video';
        } elseif ($cType === 'messageSticker') {
            $mediaType = 'sticker';
        } elseif ($cType === 'messageDocument') {
            $mediaType = 'document';
        }

        if ($localPath === '' && $fileId > 0 && isset($filePaths[$fileId])) {
            $localPath = $filePaths[$fileId];
        }

        return [
            'id' => (int)($msg['id'] ?? 0),
            'sender' => $sender,
            'text' => self::extractMessageText($msg),
            'outgoing' => $outgoing,
            'date' => (int)($msg['date'] ?? 0),
            'mediaType' => $mediaType,
            'fileId' => $fileId,
            'localPath' => $localPath,
            'duration' => $duration,
        ];
    }
}