<?php

declare(strict_types=1);

/**
 * REST API entrypoint for Clarity AI Organiser.
 *
 * Security protections applied on every request:
 * 1. Security headers (nosniff, X-Frame-Options: DENY, no-referrer, no-store).
 * 2. Same-origin check on state-changing requests (POST/PATCH/PUT/DELETE) to mitigate CSRF.
 * 3. Per-IP rate limiting on AI extraction (POST /notes) to protect the Gemini API key quota.
 * 4. Strict input validation & length caps before calling AI or writing to SQLite.
 * 5. Secret redaction so API keys can never leak in error responses.
 */

require_once __DIR__ . '/../src/Env.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/GeminiClient.php';
require_once __DIR__ . '/../src/OllamaClient.php';
require_once __DIR__ . '/../src/LocalNoteExtractor.php';
require_once __DIR__ . '/../src/NoteProcessor.php';
require_once __DIR__ . '/../src/Repository.php';

use App\Database;
use App\Env;
use App\GeminiClient;
use App\LocalNoteExtractor;
use App\NoteProcessor;
use App\OllamaClient;
use App\Repository;

// Standard security headers for all API responses
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$rootDir = dirname(__DIR__);
// Load secrets from local .env (ignored by Git) or host environment variables
Env::load($rootDir . DIRECTORY_SEPARATOR . '.env');

$timezone = Env::get('APP_TIMEZONE', 'Africa/Johannesburg') ?: 'Africa/Johannesburg';
date_default_timezone_set($timezone);

/**
 * Send a JSON response and terminate immediately.
 *
 * @param array<string, mixed> $data
 */
function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Parse and validate the JSON request body with a hard size limit (64 KB).
 *
 * @return array<string, mixed>
 */
function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    if (strlen($raw) > 65536) {
        respond(['error' => 'Request payload too large.'], 413);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        respond(['error' => 'Invalid JSON request body.'], 400);
    }
    return $decoded;
}

/**
 * Mitigate cross-site request forgery (CSRF) by verifying that state-changing
 * browser requests originate from the same host.
 */
function enforceSameOrigin(string $method): void
{
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $host = $_SERVER['HTTP_HOST'] ?? '';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && $host !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        $originAuthority = $originPort ? "{$originHost}:{$originPort}" : (string) $originHost;

        if (strcasecmp($originAuthority, $host) !== 0) {
            respond(['error' => 'Cross-origin write requests are not allowed.'], 403);
        }
    }
}

/**
 * Sliding-window rate limiter (max 20 AI extractions per 10 minutes per client IP)
 * so a public live deployment cannot be abused to drain your Gemini API quota.
 */
function enforceAiRateLimit(\PDO $pdo, int $maxRequests = 20, int $windowSeconds = 600): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $clientKey = hash('sha256', $ip);
    $now = time();
    $cutoff = $now - $windowSeconds;

    // Clean up expired entries
    $cleanup = $pdo->prepare('DELETE FROM rate_limits WHERE created_at < :cutoff');
    $cleanup->execute([':cutoff' => $cutoff]);

    // Count recent requests from this client
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM rate_limits WHERE client_key = :key');
    $countStmt->execute([':key' => $clientKey]);
    $recentCount = (int) $countStmt->fetchColumn();

    if ($recentCount >= $maxRequests) {
        respond([
            'error' => 'Rate limit reached (max 20 AI extractions per 10 minutes). Please wait a moment and try again.',
        ], 429);
    }

    $insert = $pdo->prepare('INSERT INTO rate_limits (client_key, created_at) VALUES (:key, :now)');
    $insert->execute([':key' => $clientKey, ':now' => $now]);
}

try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    enforceSameOrigin($method);

    $db = new Database($rootDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'organiser.sqlite');
    $repo = new Repository($db->pdo());

    // API key stays strictly on the server and is never returned in any JSON payload.
    // If no API key is configured, NoteProcessor automatically falls back to zero-key Local Mode.
    $gemini = new GeminiClient(
        Env::get('GEMINI_API_KEY', '') ?? '',
        Env::get('GEMINI_MODEL', 'gemini-2.5-flash') ?? 'gemini-2.5-flash'
    );
    $ollama = new OllamaClient(
        Env::get('OLLAMA_URL', 'http://localhost:11434') ?? 'http://localhost:11434',
        Env::get('OLLAMA_MODEL', 'llama3.2') ?? 'llama3.2'
    );
    $processor = new NoteProcessor(
        $gemini,
        $ollama,
        new LocalNoteExtractor(),
        Env::get('AI_PROVIDER', 'auto') ?? 'auto'
    );
    $engineInfo = $processor->activeEngine();

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

    // Support both clean URLs (/api/dashboard) and query routing (api.php?route=/dashboard)
    // so the app works seamlessly under both `php -S` and XAMPP Apache.
    if (isset($_GET['route']) && is_string($_GET['route'])) {
        $route = '/' . ltrim($_GET['route'], '/');
    } else {
        $route = preg_replace('#^/api#', '', $path) ?: '/';
    }

    // GET /api/dashboard — returns stats, Today's Top 3, Triage queue, items, and notes
    if ($method === 'GET' && $route === '/dashboard') {
        $dashboard = $repo->getDashboard();
        $dashboard['engine'] = $engineInfo;
        $dashboard['timezone'] = $timezone;
        respond($dashboard);
    }

    // GET /api/samples — loads sample notes from samples/*.txt for 1-click testing
    if ($method === 'GET' && $route === '/samples') {
        $samplesDir = $rootDir . DIRECTORY_SEPARATOR . 'samples';
        $samples = [];
        if (is_dir($samplesDir)) {
            $files = glob($samplesDir . DIRECTORY_SEPARATOR . '*.txt') ?: [];
            sort($files);
            foreach ($files as $file) {
                $content = file_get_contents($file);
                if ($content === false) {
                    continue;
                }
                $basename = basename($file, '.txt');
                $label = ucwords(str_replace('-', ' ', preg_replace('/^\d+-/', '', $basename) ?? $basename));
                $sourceType = 'general';
                if (str_contains($basename, 'meeting')) {
                    $sourceType = 'meeting';
                } elseif (str_contains($basename, 'voice')) {
                    $sourceType = 'voice_note';
                } elseif (str_contains($basename, 'study') || str_contains($basename, 'dump')) {
                    $sourceType = 'brain_dump';
                }
                $samples[] = [
                    'id' => $basename,
                    'label' => $label,
                    'source_type' => $sourceType,
                    'content' => trim($content),
                ];
            }
        }
        respond(['samples' => $samples]);
    }

    // POST /api/notes — extract summary & action items via Gemini and persist to SQLite
    if ($method === 'POST' && $route === '/notes') {
        $body = readJsonBody();
        $rawText = trim((string) ($body['raw_text'] ?? ''));
        $sourceType = trim((string) ($body['source_type'] ?? 'general'));
        if (!in_array($sourceType, ['meeting', 'voice_note', 'brain_dump', 'general'], true)) {
            $sourceType = 'general';
        }

        if ($rawText === '') {
            respond(['error' => 'Please paste some note text before extracting.'], 422);
        }
        if (mb_strlen($rawText) > 20000) {
            respond(['error' => 'Note is too long (max 20,000 characters).'], 422);
        }

        // Rate limit cloud AI calls to protect free-tier quota
        if ($engineInfo['uses_cloud_ai']) {
            enforceAiRateLimit($db->pdo());
        }

        $extracted = $processor->process($rawText, $sourceType);
        $saved = $repo->createNoteWithItems([
            'title' => $extracted['title'],
            'source_type' => $sourceType,
            'raw_text' => $rawText,
            'summary' => $extracted['summary'],
            'key_decisions' => $extracted['key_decisions'],
        ], $extracted['action_items']);
        $saved['engine_used'] = $extracted['engine_used'];

        respond([
            'note' => $saved,
            'dashboard' => array_merge($repo->getDashboard(), [
                'engine' => $engineInfo,
                'timezone' => $timezone,
            ]),
        ], 201);
    }

    // DELETE /api/notes/{id} — delete a note and cascade-delete its child action items
    if ($method === 'DELETE' && preg_match('#^/notes/(\d+)$#', $route, $m)) {
        $deleted = $repo->deleteNote((int) $m[1]);
        if (!$deleted) {
            respond(['error' => 'Note not found.'], 404);
        }
        respond(['deleted' => true, 'dashboard' => $repo->getDashboard()]);
    }

    // PATCH /api/items/{id} — update task status, owner, due date, or priority (auto-resolves triage)
    if (($method === 'PATCH' || $method === 'PUT') && preg_match('#^/items/(\d+)$#', $route, $m)) {
        $body = readJsonBody();

        // Enforce sensible length limits on user-editable text fields
        if (isset($body['owner']) && mb_strlen((string) $body['owner']) > 80) {
            respond(['error' => 'Owner name must be 80 characters or fewer.'], 422);
        }
        if (isset($body['task']) && mb_strlen((string) $body['task']) > 500) {
            respond(['error' => 'Task text must be 500 characters or fewer.'], 422);
        }

        $updated = $repo->updateActionItem((int) $m[1], $body);
        if ($updated === null) {
            respond(['error' => 'Action item not found.'], 404);
        }
        respond(['item' => $updated, 'dashboard' => $repo->getDashboard()]);
    }

    // DELETE /api/items/{id} — delete a single action item
    if ($method === 'DELETE' && preg_match('#^/items/(\d+)$#', $route, $m)) {
        $deleted = $repo->deleteActionItem((int) $m[1]);
        if (!$deleted) {
            respond(['error' => 'Action item not found.'], 404);
        }
        respond(['deleted' => true, 'dashboard' => $repo->getDashboard()]);
    }

    respond(['error' => "Endpoint not found: {$method} {$route}"], 404);
} catch (\Throwable $e) {
    $safeMessage = GeminiClient::redactSecrets($e->getMessage());
    $status = str_contains($safeMessage, 'GEMINI_API_KEY') ? 503 : 500;
    respond(['error' => $safeMessage], $status);
}
