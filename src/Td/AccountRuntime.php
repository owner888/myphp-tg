<?php
declare(strict_types=1);

namespace MyPhpTg\Td;

/**
 * Live runtime state for one isolated Telegram account (one TDLib client_id).
 */
final class AccountRuntime
{
    public int $clientId = 0;

    /** offline | connecting | waitTdlibParameters | waitPhoneNumber | waitCode | waitPassword | ready | closed | error */
    public string $authState = 'offline';
    public string $lastError = '';
    public string $meName = '';
    public string $meUsername = '';
    public int $meId = 0;

    /** @var array<int, array{id: int, title: string, lastMessage: string, unreadCount: int, order: string}> */
    public array $chats = [];

    /** @var array<int, list<array{id: int, sender: string, text: string, outgoing: bool, date: int, mediaType: string, fileId: int, localPath: string, duration: int, translation?: string}>> */
    public array $messages = [];

    /** @var array<int, string> userId => display name */
    public array $users = [];

    /** @var array<int, string> fileId => completed local file path */
    public array $filePaths = [];

    /** @var array<int, string> chatId => latest AI reply suggestion */
    public array $aiSuggestions = [];

    public function __construct(
        public readonly string $profileId,
    ) {}

    /** @return list<array{id: int, title: string, lastMessage: string, unreadCount: int, order: string}> */
    public function sortedChats(): array
    {
        $list = array_values($this->chats);
        usort($list, static fn(array $a, array $b) => strcmp($b['order'], $a['order']));
        return $list;
    }

    /** @return list<array{id: int, sender: string, text: string, outgoing: bool, date: int}> */
    public function messagesFor(int $chatId): array
    {
        return $this->messages[$chatId] ?? [];
    }

    public function statusLabel(): string
    {
        return match ($this->authState) {
            'offline' => 'Offline',
            'connecting' => 'Connecting…',
            'waitTdlibParameters' => 'Initializing…',
            'waitPhoneNumber' => 'Waiting for Phone',
            'waitCode' => 'Waiting for Code',
            'waitPassword' => 'Waiting for 2FA Password',
            'ready' => $this->meName !== '' ? "Online · {$this->meName}" : 'Online',
            'closed' => 'Disconnected',
            'error' => 'Error: ' . $this->lastError,
            default => $this->authState,
        };
    }
}