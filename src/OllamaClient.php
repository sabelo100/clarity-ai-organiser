<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Optional local Ollama client (100% free open-source LLM, zero API keys required).
 * Enable by setting AI_PROVIDER=ollama in .env while Ollama is running locally.
 */
final class OllamaClient
{
    public function __construct(
        private string $baseUrl = 'http://localhost:11434',
        private string $model = 'llama3.2'
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * Call Ollama's /api/chat endpoint with JSON mode enabled.
     *
     * @return array<string, mixed>
     */
    public function generateJson(string $systemInstruction, string $userPrompt): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required to call Ollama.');
        }

        $url = $this->baseUrl . '/api/chat';
        $payload = [
            'model' => $this->model,
            'stream' => false,
            'format' => 'json',
            'options' => ['temperature' => 0.2],
            'messages' => [
                ['role' => 'system', 'content' => $systemInstruction],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL session for Ollama.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        $rawResponse = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false) {
            throw new RuntimeException("Could not reach Ollama at {$this->baseUrl}: {$curlError}");
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded) || $httpCode < 200 || $httpCode >= 300) {
            $err = is_array($decoded) ? (string) ($decoded['error'] ?? "HTTP {$httpCode}") : "HTTP {$httpCode}";
            throw new RuntimeException("Ollama error: {$err}");
        }

        $content = $decoded['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new RuntimeException('Ollama returned an empty response.');
        }

        $parsed = json_decode(trim($content), true);
        if (!is_array($parsed)) {
            throw new RuntimeException('Ollama did not return valid JSON.');
        }

        return $parsed;
    }
}
