<?php
// Declarative SwiftUI view for myphp-tg (hot-reloadable: closures only).
declare(strict_types=1);

use MyPhpTg\AppState;
use MyPhpTg\Profile\AccountProfile;

$renderMessage = function (array $m) {
    $mediaPath = $this->resolveMediaPath($m);
    $mediaNode = null;
    if (($m['mediaType'] ?? 'text') === 'photo') {
        $img = $mediaPath !== '' ? $this->photoImage($mediaPath) : null;
        $mediaNode = $img !== null
            ? Image($img)->resizable()->frame(height: 180)->cornerRadius(10)->id('img-' . $m['id'])
            : Button('Download Photo', action: fn() => $this->downloadMedia((int)$m['fileId']))->id('dl-img-' . $m['id']);
    } elseif (($m['mediaType'] ?? 'text') === 'voice') {
        $dur = AppState::formatDuration((int)($m['duration'] ?? 0));
        $label = $mediaPath !== '' ? "Play Voice · {$dur}" : "Download Voice · {$dur}";
        $mediaNode = Button($label, action: fn() => $this->playVoice((int)$m['fileId'], $mediaPath))
            ->id('voice-' . $m['id']);
    }

    return VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
        Text($m['sender'])->font(Font::caption)->foregroundStyle(Color::secondary),
        $mediaNode,
        $m['text'] !== '' ? Text($m['text'])->id('txt-' . $m['id']) : null,
        !empty($m['translation'])
            ? Text('AI: ' . $m['translation'])->font(Font::caption)->foregroundStyle(Color::secondary)->id('tr-' . $m['id'])
            : null,
    )->padding(6);
};

$chatsTab = function () use ($renderMessage) {
    $p = $this->activeProfile();
    if ($p === null) {
        return Form()(
            Section(header: 'No Active Account', footer: 'Create an isolated account profile in the Accounts tab first.')(
                Text('No Telegram profile selected.')->foregroundStyle(Color::secondary),
                Button('Go to Accounts', action: fn() => $this->tab = 'accounts')
                    ->buttonStyle(ButtonStyle::borderedProminent),
            ),
        )->navigationTitle('Chats')->id('chats-empty');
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
            ListView($rt?->messagesFor($this->activeChatId) ?? [], id: 'id')($renderMessage),
            ($aiDraft = $rt?->aiSuggestions[$this->activeChatId] ?? '') !== ''
                ? HStack(spacing: 8)(
                    Text('AI Draft: ' . $aiDraft)->font(Font::caption)->lineLimit(2),
                    Spacer(),
                    Button('Use', action: $this->useAiSuggestion(...)),
                )->padding(8)->id('ai-draft')
                : null,
            Divider(),
            HStack(spacing: 8)(
                TextField('Message', $this->messageInput, prompt: 'Write a message…'),
                Button('AI', action: $this->requestAiSuggestion(...)),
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
            header: "{$p->name} ({$p->proxy->summary()})" . ($p->useTestDc ? ' [Test DC]' : ''),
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
                        Text(($this->activeProfileId === $p->id ? '● ' : '') . $p->name . ($p->useTestDc ? ' [TestDC]' : ''))->font(Font::headline),
                        Spacer(),
                        Text($this->td->runtime($p->id)->statusLabel())->font(Font::caption)->foregroundStyle(Color::secondary),
                    ),
                    Text("Proxy: {$p->proxy->summary()} (127.0.0.1:{$p->localPort}) · Push: {$p->pushMode}")
                        ->font(Font::caption)->foregroundStyle(Color::secondary),
                    Text("Device: {$p->fingerprint->summary()} · AI: {$p->ai->summary()}")
                        ->font(Font::caption)->foregroundStyle(Color::secondary),
                    HStack(spacing: 8)(
                        Button('Use', action: fn() => $this->selectProfile($p->id)),
                        Button('Edit', action: fn() => $this->startEditProfile($p->id)),
                        Button('Connect', action: fn() => $this->connectProfile($p->id))
                            ->buttonStyle(ButtonStyle::borderedProminent),
                        Button('Delete', action: fn() => $this->deleteProfile($p->id)),
                    ),
                )->padding(4),
            ),
    ),

    Section(
        header: $this->editingProfileId !== '' ? 'Edit Profile' : 'New Isolated Profile',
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
        $this->formPushMode === 'webpush'
            ? TextField('WebPush URL', $this->formWebPushEndpoint, prompt: 'https://push.yourdomain.com/push/<uuid>')->id('webpush-url')
            : null,
        Button('DC: ' . ($this->formUseTestDc ? 'Test DC (Safe Dev)' : 'Production DC'), action: $this->toggleTestDc(...)),
    ),

    Section(
        header: 'AI Assistant (Per-Account)',
        footer: 'OpenAI-compatible /v1/chat/completions. Runs non-blocking on Fibers; each account keeps its own model and prompt.',
    )(
        HStack(spacing: 8)(
            Button('AI: ' . ($this->formAiEnabled ? 'Enabled' : 'Disabled'), action: $this->toggleAiEnabled(...)),
            Button('Auto Reply: ' . ($this->formAiAutoReply ? 'On' : 'Off'), action: $this->toggleAiAutoReply(...)),
        ),
        TextField('AI Base URL', $this->formAiBaseUrl, prompt: 'https://api.openai.com/v1'),
        SecureField('AI API Key', $this->formAiApiKey, prompt: 'sk-...'),
        TextField('AI Model', $this->formAiModel, prompt: 'gpt-4o-mini / deepseek-chat'),
        TextField('Translate To', $this->formAiTranslateTo, prompt: 'zh-CN / en (blank = off)'),
        TextField('System Prompt', $this->formAiSystemPrompt, prompt: 'Assistant persona & instructions'),
        HStack(spacing: 8)(
            Button($this->editingProfileId !== '' ? 'Save Changes' : 'Create Profile', action: $this->saveProfileForm(...))
                ->buttonStyle(ButtonStyle::borderedProminent),
            $this->editingProfileId !== ''
                ? Button('Cancel', action: $this->cancelEdit(...))->id('cancel-edit')
                : null,
        ),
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
    Tab('Chats', systemImage: 'tray', value: 'chats')(NavigationStack()($chatsTab())),
    Tab('Accounts', systemImage: 'person.crop.circle', value: 'accounts')(NavigationStack()($accountsTab())),
    Tab('Engine', systemImage: 'network', value: 'engine')(NavigationStack()($engineTab())),
);