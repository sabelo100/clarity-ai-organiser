<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * Lightweight PHP cURL client for the Google Gemini generateContent REST API.
 *
 * Security notes:
 * - Sends the API key via the `x-goog-api-key` HTTP header instead of a URL query
 *   parameter so the key is never exposed in URLs, cURL error strings, or access logs.
 * - Redacts any Google API key pattern (`AIza...`) from exception messages before
 *   they can ever reach the frontend.
 */
final class GeminiClient
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models';

    public function __construct(
        private string $apiKey,
        private string $model = 'gemini-2.5-flash'
    ) {
    }

    /**
     * Returns true only when a real API key (not empty and not the example placeholder) is loaded.
     */
    public function isConfigured(): bool
    {
        return $this->apiKey !== '' && $this->apiKey !== 'your_gemini_api_key_here';
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * Send a prompt with a strict JSON schema and return the decoded JSON array.
     *
     * @param array<string, mixed> $responseSchema
     * @return array<string, mixed>
     */
    public function generateJson(string $systemInstruction, string $userPrompt, array $responseSchema): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException(
                'GEMINI_API_KEY is not configured. Copy .env.example to .env and add your free Google AI Studio key.'
            );
        }

        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required to call the Gemini API.');
        }

        // Keep the API key OUT of the URL; pass it securely in the request header below.
        $url = sprintf(
            '%s/%s:generateContent',
            self::BASE_URL,
            rawurlencode($this->model)
        );

        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemInstruction],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                // Low temperature keeps extraction consistent and reduces hallucination
                'temperature' => 0.2,
                'responseMimeType' => 'application/json',
                'responseSchema' => $responseSchema,
            ],
        ];

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL session.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CONNECTTIMEOUT => 15,
            // Always verify TLS certificates when talking to the Gemini API
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        // Use a local CA bundle if Windows XAMPP does not have curl.cainfo configured in php.ini
        $caBundle = $this->findCaBundle();
        if ($caBundle !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
        }

        $rawResponse = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false) {
            throw new RuntimeException('Network error calling Gemini API: ' . self::redactSecrets($curlError));
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded)) {
            throw new RuntimeException("Gemini API returned invalid JSON (HTTP {$httpCode}).");
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $apiMessage = (string) ($decoded['error']['message'] ?? "HTTP {$httpCode} error from Gemini API");
            throw new RuntimeException('Gemini API error: ' . self::redactSecrets($apiMessage));
        }

        $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Gemini API returned an empty response. Please try again.');
        }

        // Defensive cleanup: strip markdown code fences if the model ever wraps JSON
        $clean = trim($text);
        if (str_starts_with($clean, '```')) {
            $clean = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $clean) ?? $clean;
        }

        $parsed = json_decode(trim($clean), true);
        if (!is_array($parsed)) {
            throw new RuntimeException('Could not parse structured JSON from Gemini response.');
        }

        return $parsed;
    }

    /**
     * Redact anything that looks like a Google API key before surfacing an error message.
     */
    public static function redactSecrets(string $message): string
    {
        return preg_replace('/AIza[0-9A-Za-z\-_]{20,}/', '[REDACTED_API_KEY]', $message) ?? $message;
    }

    private function findCaBundle(): ?string
    {
        $configured = ini_get('curl.cainfo');
        if (is_string($configured) && $configured !== '' && is_file($configured)) {
            return $configured;
        }

        $candidates = [
            'C:\\xampp\\apache\\bin\\curl-ca-bundle.crt',
            'C:\\xampp\\php\\extras\\ssl\\cacert.pem',
            'C:\\php\\extras\\ssl\\cacert.pem',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
