<?php
declare(strict_types=1);

namespace MyPhpTg\Ai;

/**
 * Per-account AI configuration (OpenAI-compatible /v1/chat/completions).
 * Stored inside AccountProfile so each isolated Telegram account can have its own persona, model, and rules.
 */
final class AiConfig
{
    public function __construct(
        public bool $enabled = false,
        public string $baseUrl = 'https://api.openai.com/v1',
        public string $apiKey = '',
        public string $model = 'gpt-4o-mini',
        public string $systemPrompt = 'You are a concise, helpful Telegram assistant. Reply naturally in the same language as the user.',
        public string $autoTranslateTo = '', // e.g. 'zh-CN', 'en', '' = off
        public bool $autoReply = false,
    ) {}

    public function isReady(): bool
    {
        return $this->enabled && trim($this->baseUrl) !== '' && trim($this->apiKey) !== '' && trim($this->model) !== '';
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            enabled: !empty($data['enabled']),
            baseUrl: (string)($data['baseUrl'] ?? 'https://api.openai.com/v1'),
            apiKey: (string)($data['apiKey'] ?? ''),
            model: (string)($data['model'] ?? 'gpt-4o-mini'),
            systemPrompt: (string)($data['systemPrompt'] ?? 'You are a concise, helpful Telegram assistant. Reply naturally in the same language as the user.'),
            autoTranslateTo: (string)($data['autoTranslateTo'] ?? ''),
            autoReply: !empty($data['autoReply']),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'baseUrl' => $this->baseUrl,
            'apiKey' => $this->apiKey,
            'model' => $this->model,
            'systemPrompt' => $this->systemPrompt,
            'autoTranslateTo' => $this->autoTranslateTo,
            'autoReply' => $this->autoReply,
        ];
    }

    public function summary(): string
    {
        if (!$this->enabled) {
            return 'Off';
        }
        $flags = [$this->model];
        if ($this->autoTranslateTo !== '') {
            $flags[] = "Translate→{$this->autoTranslateTo}";
        }
        if ($this->autoReply) {
            $flags[] = 'AutoReply';
        }
        return implode(' · ', $flags);
    }
}