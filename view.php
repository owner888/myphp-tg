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
        Text(verbatim: $m['sender'])->font(Font::caption)->foregroundStyle(Color::secondary),
        $mediaNode,
        $m['text'] !== '' ? Text(verbatim: $m['text'])->id('txt-' . $m['id']) : null,
        !empty($m['translation'])
            ? Text(verbatim: 'AI: ' . $m['translation'])->font(Font::caption)->foregroundStyle(Color::secondary)->id('tr-' . $m['id'])
            : null,
    )->padding(6);
};

$chatsTab = function () use ($renderMessage) {
    $p = $this->activeProfile();
    if ($p === null) {
        return ContentUnavailableView(
            'No Active Account',
            systemImage: 'person.crop.circle',
            description: 'Add a Telegram account in the Accounts tab to start chatting.',
        )->navigationTitle('Chats')->toolbar(
            Button('Add', action: function (): void {
                $this->tab = 'accounts';
                $this->startNewProfile();
            })->buttonStyle(ButtonStyle::borderedProminent),
        )->id('chats-empty');
    }

    $rt = $this->activeRuntime();
    if ($this->activeChatId !== 0) {
        $chatTitle = $rt?->chats[$this->activeChatId]['title'] ?? 'Chat';
        return VStack(spacing: 0)(
            ListView($rt?->messagesFor($this->activeChatId) ?? [], id: 'id')($renderMessage)->listStyle(ListStyle::plain),
            ($aiDraft = $rt?->aiSuggestions[$this->activeChatId] ?? '') !== ''
                ? HStack(spacing: 8)(
                    Text(verbatim: 'AI Draft: ' . $aiDraft)->font(Font::caption)->lineLimit(2),
                    Spacer(),
                    Button('Use', action: $this->useAiSuggestion(...)),
                )->padding(8)->id('ai-draft')
                : null,
            Divider(),
            HStack(spacing: 8)(
                TextField('Message', $this->messageInput, prompt: 'Write a message…')->labelsHidden(),
                Button('AI', action: $this->requestAiSuggestion(...)),
                Button('Send', action: $this->sendMessage(...))->buttonStyle(ButtonStyle::borderedProminent),
            )->padding(10),
        )->navigationTitle($chatTitle)->toolbar(
            Button('Back', action: $this->closeChat(...)),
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
            footer: "Device: {$p->fingerprint->summary()} · Push: {$p->pushMode}",
        )(
            LabeledContent('Status', $rt?->statusLabel() ?? 'Offline'),
            $this->notice !== ''
                ? Text(verbatim: $this->notice)->font(Font::caption)->foregroundStyle(Color::secondary)->id('chat-notice')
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

$accountsTab = fn() => $this->showAccountForm
    ? Form()(
        Section(
            header: $this->editingProfileId !== '' ? 'Account' : 'New Account',
            footer: 'Proxy supports direct, socks5://, http://, mtproto://, or tg://proxy?... (TDLib native).',
        )(
            TextField('Name', $this->formName, prompt: 'e.g. Work US'),
            TextField('API ID', $this->formApiId, prompt: 'From my.telegram.org'),
            SecureField('API Hash', $this->formApiHash, prompt: '32-char hex api_hash'),
            TextField('Proxy URI', $this->formProxyUri, prompt: 'socks5://host:1080 (blank = direct)'),
        ),
        Section()(
            DisclosureGroup('Device & Network', $this->expandAdvanced)(
                TextField('Device Model', $this->formDeviceModel, prompt: 'Pixel 9 Pro'),
                TextField('System Version', $this->formSystemVersion, prompt: 'SDK 35'),
                TextField('Language', $this->formLangCode, prompt: 'en / zh-hans'),
                Button('Next Device Preset', action: $this->cycleFingerprintPreset(...)),
                Picker('Push Mode', selection: $this->formPushMode)(
                    Text('Foreground')->tag('foreground'),
                    Text('WebPush')->tag('webpush'),
                )->pickerStyle(PickerStyle::segmented),
                $this->formPushMode === 'webpush'
                    ? TextField('WebPush URL', $this->formWebPushEndpoint, prompt: 'https://push.yourdomain.com/push/<uuid>')->id('webpush-url')
                    : null,
                Toggle('Test DC (Safe Dev)', isOn: $this->formUseTestDc)->toggleStyle(ToggleStyle::switch),
            ),
            DisclosureGroup('AI Assistant', $this->expandAi)(
                Toggle('Enable AI', isOn: $this->formAiEnabled)->toggleStyle(ToggleStyle::switch),
                Toggle('Auto Reply', isOn: $this->formAiAutoReply)->toggleStyle(ToggleStyle::switch),
                TextField('Base URL', $this->formAiBaseUrl, prompt: 'https://api.openai.com/v1'),
                SecureField('API Key', $this->formAiApiKey, prompt: 'sk-...'),
                TextField('Model', $this->formAiModel, prompt: 'gpt-4o-mini'),
                TextField('Translate To', $this->formAiTranslateTo, prompt: 'zh-CN / en'),
                TextField('System Prompt', $this->formAiSystemPrompt, prompt: 'Assistant instructions'),
            ),
        ),
    )->navigationTitle($this->editingProfileId !== '' ? 'Edit Account' : 'Add Account')->toolbar(
        Button('Cancel', role: ButtonRole::cancel, action: $this->cancelEdit(...)),
        Button($this->editingProfileId !== '' ? 'Save' : 'Create', action: $this->saveProfileForm(...))
            ->buttonStyle(ButtonStyle::borderedProminent),
    )->id('account-form')
    : ($this->profiles->count() === 0
        ? ContentUnavailableView(
            'No Accounts',
            systemImage: 'person.crop.circle',
            description: 'Each account is isolated with its own TDLib storage, device fingerprint, proxy, and AI settings.',
        )->navigationTitle('Accounts')->toolbar(
            Button('Add', action: $this->startNewProfile(...))
                ->buttonStyle(ButtonStyle::borderedProminent),
        )->id('accounts-empty')
        : Form()(
            Section(
                header: 'Accounts (' . $this->profiles->count() . ')',
                footer: 'Each account runs in its own TDLib client_id, storage directory, device fingerprint, and proxy.',
            )(
                $this->notice !== ''
                    ? Text(verbatim: $this->notice)->font(Font::caption)->foregroundStyle(Color::secondary)->id('accounts-notice')
                    : null,
                Each($this->profiles->all(), id: fn(AccountProfile $p) => $p->id)(
                    fn(AccountProfile $p) => VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
                        HStack(spacing: 8)(
                            Text(verbatim: ($this->activeProfileId === $p->id ? '● ' : '') . $p->name . ($p->useTestDc ? ' [TestDC]' : ''))->font(Font::headline),
                            Spacer(),
                            Text(verbatim: $this->td->runtime($p->id)->statusLabel())->font(Font::caption)->foregroundStyle(Color::secondary),
                        ),
                        Text(verbatim: "{$p->proxy->summary()} · {$p->fingerprint->deviceModel}" . ($p->ai->enabled ? ' · AI' : ''))
                            ->font(Font::caption)->foregroundStyle(Color::secondary),
                        HStack(spacing: 8)(
                            Button('Use', action: fn() => $this->selectProfile($p->id)),
                            Button('Edit', action: fn() => $this->startEditProfile($p->id)),
                            Button('Connect', action: fn() => $this->connectProfile($p->id))
                                ->buttonStyle(ButtonStyle::borderedProminent),
                            Button('Delete', role: ButtonRole::destructive, action: fn() => $this->deleteProfile($p->id)),
                        ),
                    )->padding(4),
                ),
            ),
        )->navigationTitle('Accounts')->toolbar(
            Button('Add', action: $this->startNewProfile(...))
                ->buttonStyle(ButtonStyle::borderedProminent),
        )->id('accounts-list'));

$engineTab = fn() => Form()(
    Section(header: 'Native Engine (ext-ffi)')(
        LabeledContent('TDLib', $this->td->ffi->available ? 'Loaded · v' . $this->td->ffi->version() : 'Not loaded'),
        Text(verbatim: $this->profiles->dataRoot)->font(Font::caption)->foregroundStyle(Color::secondary),
    ),
    Section(header: 'Per-Account Proxy Isolation')(
        $this->profiles->count() === 0
            ? Text('No accounts configured.')->foregroundStyle(Color::secondary)->id('routes-empty')
            : Each($this->profiles->all(), id: fn(AccountProfile $p) => 'route-' . $p->id)(
                fn(AccountProfile $p) => LabeledContent($p->name, "{$p->proxy->summary()} · {$p->fingerprint->deviceModel}"),
            ),
    ),
)->navigationTitle('Engine');

return fn() => TabView(selection: $this->tab)(
    Tab('Chats', systemImage: 'tray', value: 'chats')(NavigationStack()($chatsTab())),
    Tab('Accounts', systemImage: 'person.crop.circle', value: 'accounts')(NavigationStack()($accountsTab())),
    Tab('Engine', systemImage: 'network', value: 'engine')(NavigationStack()($engineTab())),
)->tabViewStyle(TabViewStyle::sidebarAdaptable);