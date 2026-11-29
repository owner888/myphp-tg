<?php
declare(strict_types=1);

namespace MyPhpTg\Ai;

use Closure;
use MyPHP\App;
use MyPHP\Http;
use Throwable;

/**
 * Non-blocking OpenAI-compatible AI client running on MyPHP Fibers.
 * Calls /chat/completions without stalling the 60/120fps GPU UI loop.
 */
final class AiClient
{
    /**
     * Translates a single incoming message asynchronously.
     *
     * @param Closure(string $translated, string $error): void $done
     */
    public function translateAsync(AiConfig $cfg, string $text, Closure $done): void
    {
        if (!$cfg->isReady() || $cfg->autoTranslateTo === '' || trim($text) === '') {
            return;
        }
        $messages = [
            ['role' => 'system', 'content' => "Translate the user's message into {$cfg->autoTranslateTo}. Return ONLY the translated text without explanations."],
            ['role' => 'user', 'content' => $text],
        ];
        $this->chatCompletionAsync($cfg, $messages, $done);
    }

    /**
     * Generates a reply suggestion (or auto-reply text) from recent chat messages.
     *
     * @param list<array{sender: string, text: string, outgoing: bool}> $history
     * @param Closure(string $reply, string $error): void $done
     */
    public function suggestReplyAsync(AiConfig $cfg, array $history, Closure $done): void
    {
        if (!$cfg->isReady() || $history === []) {
            $done('', 'AI is not configured for this profile');
            return;
        }
        $messages = [
            ['role' => 'system', 'content' => $cfg->systemPrompt],
        ];
        foreach (array_slice($history, -12) as $m) {
            $text = trim($m['text']);
            if ($text === '') {
                continue;
            }
            $messages[] = [
                'role' => $m['outgoing'] ? 'assistant' : 'user',
                'content' => $m['outgoing'] ? $text : "{$m['sender']}: {$text}",
            ];
        }
        $this->chatCompletionAsync($cfg, $messages, $done);
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param Closure(string $content, string $error): void $done
     */
    private function chatCompletionAsync(AiConfig $cfg, array $messages, Closure $done): void
    {
        $url = rtrim(trim($cfg->baseUrl), '/') . '/chat/completions';
        $payload = json_encode([
            'model' => $cfg->model,
            'messages' => $messages,
            'temperature' => 0.4,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        App::go(static function () use ($url, $cfg, $payload, $done): void {
            try {
                $resp = Http::post($url, (string)$payload, [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . trim($cfg->apiKey),
                ]);
                if ($resp->status < 200 || $resp->status >= 300) {
                    $done('', "HTTP {$resp->status}");
                    return;
                }
                $data = json_decode($resp->body, true);
                $content = trim((string)($data['choices'][0]['message']['content'] ?? ''));
                if ($content === '') {
                    $done('', 'Empty AI response');
                    return;
                }
                $done($content, '');
            } catch (Throwable $e) {
                $done('', $e->getMessage());
            }
        });
    }
}