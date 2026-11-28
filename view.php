<?php
// Declarative SwiftUI view for myphp-tg (hot-reloadable: closures only).
declare(strict_types=1);

use MyPhpTg\Profile\AccountProfile;

$chatsTab = function () {
    $p = $this->activeProfile();
    if ($p === null) {
        return Form()(
            Section(header: 'No Active Account', footer: 'Create an isolated account profile in the Accounts tab first.')(
                Text('No Telegram profile selected.')->foregroundStyle(Color::secondary),
                Button('Go to Accounts', action: fn() => $this->tab = 'accounts')
                    ->buttonStyle(ButtonStyle::borderedProminent),
            ),
        )->id('chats-empty');
    }

    $rt = $this->activeRuntime();
    if ($this->activeChatId !== 0) {
        return VStack(spacing: 8)(
            HStack(spacing: 8)(
                Button('Back', action: $this->closeChat(...)),
                Text($rt?->chats[$this->activeChatId]['title'] ?? 'Chat')->font(Font::headline),
                Spacer(),
            )->padding(12),
            Divider(),
            ListView($rt?->messagesFor($this->activeChatId) ?? [], id: 'id')(
                fn(array $m) => VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                    Text($m['sender'])->font(Font::caption)->foregroundStyle(Color::secondary),
                    Text($m['text']),
                )->padding(6),
            ),
            Divider(),
            HStack(spacing: 8)(
                TextField('Message', $this->messageInput, prompt: 'Write a message…'),
                Button('Send', action: $this->sendMessage(...))->buttonStyle(ButtonStyle::borderedProminent),
            )->padding(10),
        )->id('chat-room-' . $this->activeChatId);
    }

    $authSection = match ($rt?->authState ?? 'offline') {
        'waitPhoneNumber' => Section(header: 'Sign In — Phone Number')(
            TextField('Phone', $this->phoneInput, prompt: '+1 234 567 8900'),
            Button('Send Code', action: $this->submitPhone(...))->buttonStyle(ButtonStyle::borderedProminent),
        )->id('auth-phone'),
        'waitCode' => Section(header: 'Sign In — Verification Code')(
            TextField('Code', $this->codeInput, prompt: '12345'),
            Button('Verify Code', action: $this->submitCode(...))->buttonStyle(ButtonStyle::borderedProminent),
        )->id('auth-code'),
        'waitPassword' => Section(header: 'Sign In — 2FA Password')(
            SecureField('Password', $this->passwordInput, prompt: 'Cloud password'),
            Button('Unlock', action: $this->submitPassword(...))->buttonStyle(ButtonStyle::borderedProminent),
        )->id('auth-2fa'),
        'ready' => Section(header: 'Conversations')(
            Each($rt?->sortedChats() ?? [], id: 'id')(
                fn(array $chat) => Button(
                    $chat['title'] . ($chat['lastMessage'] !== '' ? ' — ' . $chat['lastMessage'] : ''),
                    action: fn() => $this->openChat($chat['id']),
                ),
            ),
        )->id('chat-list'),
        default => Section(header: 'Conversations')(
            Text('Connect this profile to load Telegram chats.')->foregroundStyle(Color::secondary),
        )->id('chat-idle'),
    };

    return Form()(
        Section(
            header: "{$p->name} ({$p->proxy->summary()})",
            footer: "Device: {$p->fingerprint->summary()} · Local SOCKS5: 127.0.0.1:{$p->localPort}",
        )(
            Text('Status: ' . ($rt?->statusLabel() ?? 'Offline'))->font(Font::headline),
            $this->notice !== ''
                ? Text($this->notice)->font(Font::caption)->foregroundStyle(Color::secondary)->id('chat-notice')
                : null,
            HStack(spacing: 8)(
                Button('Connect', action: fn() => $this->connectProfile($p->id))
                    ->buttonStyle(ButtonStyle::borderedProminent),
                Button('Disconnect', action: fn() => $this->disconnectProfile($p->id)),
            ),
        ),
        $authSection,
    )->navigationTitle('Chats')->id('chats-profile-' . $p->id);
};

$accountsTab = fn() => Form()(
    Section(
        header: 'Isolated Accounts (' . $this->profiles->count() . ')',
        footer: 'Each account runs in its own TDLib client_id, storage directory, device fingerprint, and local SOCKS5 port.',
    )(
        $this->notice !== ''
            ? Text($this->notice)->font(Font::caption)->foregroundStyle(Color::secondary)->id('accounts-notice')
            : null,
        $this->profiles->count() === 0
            ? Text('No profiles yet. Add one below.')->foregroundStyle(Color::secondary)->id('accounts-empty')
            : Each($this->profiles->all(), id: fn(AccountProfile $p) => $p->id)(
                fn(AccountProfile $p) => VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                    HStack(spacing: 8)(
                        Text(($this->activeProfileId === $p->id ? '● ' : '') . $p->name)->font(Font::headline),
                        Spacer(),
                        Text($this->td->runtime($p->id)->statusLabel())->font(Font::caption)->foregroundStyle(Color::secondary),
                    ),
                    Text("Proxy: {$p->proxy->summary()} (127.0.0.1:{$p->localPort}) · Push: {$p->pushMode}")
                        ->font(Font::caption)->foregroundStyle(Color::secondary),
                    Text("Device: {$p->fingerprint->summary()}")
                        ->font(Font::caption)->foregroundStyle(Color::secondary),
                    HStack(spacing: 8)(
                        Button('Use', action: fn() => $this->selectProfile($p->id)),
                        Button('Connect', action: fn() => $this->connectProfile($p->id))
                            ->buttonStyle(ButtonStyle::borderedProminent),
                        Button('Delete', action: fn() => $this->deleteProfile($p->id)),
                    ),
                )->padding(4),
            ),
    ),

    Section(
        header: 'New Isolated Profile',
        footer: 'Supports direct, socks5://, http://, vless:// (Reality/uTLS), trojan://, ss://, hy2:// URIs.',
    )(
        TextField('Name', $this->formName, prompt: 'e.g. Work US'),
        TextField('API ID', $this->formApiId, prompt: 'From my.telegram.org'),
        SecureField('API Hash', $this->formApiHash, prompt: '32-char hex api_hash'),
        TextField('Proxy URI', $this->formProxyUri, prompt: 'vless://... / hy2://... / socks5://... (blank = direct)'),
        TextField('Device Model', $this->formDeviceModel, prompt: 'Pixel 9 Pro'),
        TextField('System Version', $this->formSystemVersion, prompt: 'SDK 35'),
        TextField('Language', $this->formLangCode, prompt: 'en / zh-hans'),
        HStack(spacing: 8)(
            Button('Next Device Preset', action: $this->cycleFingerprintPreset(...)),
            Button('Push: ' . $this->formPushMode, action: $this->togglePushMode(...)),
        ),
        Button('Create Profile', action: $this->createProfile(...))
            ->buttonStyle(ButtonStyle::borderedProminent),
    ),
)->navigationTitle('Accounts');

$engineTab = fn() => Form()(
    Section(header: 'Native Libraries (ext-ffi)')(
        Text('sing-box: ' . ($this->singBox->available ? 'Loaded · v' . $this->singBox->version() : 'Not loaded (' . $this->singBox->loadError . ')')),
        Text('TDLib: ' . ($this->td->ffi->available ? 'Loaded · v' . $this->td->ffi->version() : 'Not loaded (' . $this->td->ffi->loadError . ')')),
        Text('Data Root: ' . $this->profiles->dataRoot)->font(Font::caption)->foregroundStyle(Color::secondary),
        HStack(spacing: 8)(
            Button('Reload sing-box', action: $this->reloadProxyEngine(...))
                ->buttonStyle(ButtonStyle::borderedProminent),
            Button('Stop sing-box', action: $this->stopProxyEngine(...)),
        ),
    ),
    Section(header: 'Isolated Routing Table')(
        $this->profiles->count() === 0
            ? Text('No routes configured.')->foregroundStyle(Color::secondary)->id('routes-empty')
            : Each($this->profiles->all(), id: fn(AccountProfile $p) => 'route-' . $p->id)(
                fn(AccountProfile $p) => Text(
                    "{$p->name}: 127.0.0.1:{$p->localPort} → {$p->proxy->summary()}"
                )->font(Font::caption),
            ),
    ),
)->navigationTitle('Engine');

return fn() => TabView(selection: $this->tab)(
    Tab('Chats', systemImage: 'bubble.left.and.bubble.right', value: 'chats')(NavigationStack()($chatsTab())),
    Tab('Accounts', systemImage: 'person.2', value: 'accounts')(NavigationStack()($accountsTab())),
    Tab('Engine', systemImage: 'network', value: 'engine')(NavigationStack()($engineTab())),
);
