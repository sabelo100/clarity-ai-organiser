<?php

declare(strict_types=1);

namespace App;

/**
 * Turns messy notes into a clean summary + validated action items with triage flags.
 *
 * 3-tier extraction architecture:
 *  1. Google Gemini API  (when GEMINI_API_KEY is configured and AI_PROVIDER is auto/gemini)
 *  2. Local Ollama LLM   (when AI_PROVIDER=ollama — 100% free open-source LLM, zero API key)
 *  3. Built-in Local Mode (automatic fallback in pure PHP when no key is set, so the app
 *     always works immediately out of the box)
 *
 * Regardless of which engine runs, every result passes through NoteProcessor::normalize()
 * to enforce strict deterministic guardrails (nullifying placeholder owners like "TBD",
 * validating ISO dates, and computing triage flags consistently).
 */
final class NoteProcessor
{
    private const PLACEHOLDER_OWNERS = [
        'unassigned',
        'unknown',
        'tbd',
        'tba',
        'none',
        'null',
        'n/a',
        'na',
        'anyone',
        'someone',
        'team',
        'unclear',
        'not specified',
        'not mentioned',
    ];

    public function __construct(
        private GeminiClient $gemini,
        private ?OllamaClient $ollama = null,
        private ?LocalNoteExtractor $local = null,
        private string $provider = 'auto'
    ) {
        $this->local ??= new LocalNoteExtractor();
    }

    /**
     * Report which engine will be used for note extraction.
     *
     * @return array{mode: string, label: string, uses_cloud_ai: bool}
     */
    public function activeEngine(): array
    {
        $provider = strtolower($this->provider);

        if ($provider === 'ollama' && $this->ollama !== null) {
            return [
                'mode' => 'ollama',
                'label' => 'Ollama Local AI (' . $this->ollama->model() . ')',
                'uses_cloud_ai' => false,
            ];
        }

        if (($provider === 'auto' || $provider === 'gemini') && $this->gemini->isConfigured()) {
            return [
                'mode' => 'gemini',
                'label' => 'Gemini AI (' . $this->gemini->model() . ')',
                'uses_cloud_ai' => true,
            ];
        }

        return [
            'mode' => 'local',
            'label' => 'Local Mode (No API Key Needed)',
            'uses_cloud_ai' => false,
        ];
    }

    /**
     * Extract structured note metadata and action items using the active engine.
     *
     * @return array{
     *   title: string,
     *   summary: string,
     *   key_decisions: array<int, string>,
     *   action_items: array<int, array<string, mixed>>,
     *   engine_used: string
     * }
     */
    public function process(string $rawText, string $sourceType = 'general', ?string $referenceDate = null): array
    {
        $today = $referenceDate ?? date('Y-m-d');
        $engine = $this->activeEngine();

        if ($engine['mode'] === 'local') {
            $rawResult = $this->local->extract($rawText, $sourceType, $today);
            $normalized = self::normalize($rawResult);
            $normalized['engine_used'] = $engine['label'];
            return $normalized;
        }

        $dayOfWeek = date('l', strtotime($today) ?: time());
        $timezone = date_default_timezone_get();

        $systemInstruction = <<<PROMPT
You are a sharp, disciplined personal AI organiser. Your job is to turn messy notes, meeting transcripts, voice notes, or brain dumps into a clear summary and a reliable list of action items.

STRICT RULES:
1. Today's date is {$today} ({$dayOfWeek}), timezone {$timezone}.
2. Resolve CLEAR relative dates into YYYY-MM-DD format based on today's date (e.g. "tomorrow", "by Friday", "next Monday"). Always also put the original phrase in `due_date_raw`.
3. NEVER guess or invent an owner or a due date.
   - If the text does not clearly state who owns a task, set `owner` to null.
   - If the note is a first-person personal voice note/brain dump ("I need to...", "remind me to..."), set `owner` to "Me".
   - If a deadline is vague ("ASAP", "soon", "sometime next week", "when we get a chance") or not mentioned, set `due_date` to null and keep the vague phrase (if any) in `due_date_raw`.
4. Do NOT turn already-completed events ("I already pushed the code yesterday", "Sarah finished the deck") into action items.
5. If the note is purely informational (FYI) and contains NO actionable tasks, return an empty `action_items` array. Never invent fake tasks.
6. Assign `priority` ("high", "medium", or "low") based on urgency, blockers, or business/study impact, and give a short 1-phrase `priority_reason`.
7. Assign a concise `category` (1-2 words, e.g. "Client Work", "Studies", "Engineering", "Admin", "Side Project").
8. Keep the `summary` concise (2-4 sentences) and capture up to 3 `key_decisions` if any were made.
9. Return valid JSON with keys: title, summary, key_decisions (string[]), action_items (array of {task, owner, due_date, due_date_raw, priority, priority_reason, category}).
PROMPT;

        $userPrompt = "Note type: {$sourceType}\n\n--- RAW NOTE ---\n{$rawText}\n--- END NOTE ---";

        if ($engine['mode'] === 'ollama' && $this->ollama !== null) {
            $rawResult = $this->ollama->generateJson($systemInstruction, $userPrompt);
            $normalized = self::normalize($rawResult);
            $normalized['engine_used'] = $engine['label'];
            return $normalized;
        }

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'title' => [
                    'type' => 'STRING',
                    'description' => 'Short descriptive title for this note (max 8 words).',
                ],
                'summary' => [
                    'type' => 'STRING',
                    'description' => 'Concise 2-4 sentence summary of the note.',
                ],
                'key_decisions' => [
                    'type' => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                    'description' => 'Key decisions or conclusions reached, if any.',
                ],
                'action_items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'task' => [
                                'type' => 'STRING',
                                'description' => 'Clear, actionable task starting with a verb.',
                            ],
                            'owner' => [
                                'type' => 'STRING',
                                'nullable' => true,
                                'description' => 'Person responsible, "Me" for first-person self-notes, or null if unclear.',
                            ],
                            'due_date' => [
                                'type' => 'STRING',
                                'nullable' => true,
                                'description' => 'Resolved YYYY-MM-DD date, or null if missing or vague.',
                            ],
                            'due_date_raw' => [
                                'type' => 'STRING',
                                'nullable' => true,
                                'description' => 'Original date/timing phrase from the note (e.g. "by Thursday", "ASAP"), or null.',
                            ],
                            'priority' => [
                                'type' => 'STRING',
                                'enum' => ['high', 'medium', 'low'],
                            ],
                            'priority_reason' => [
                                'type' => 'STRING',
                                'description' => 'Brief reason for this priority level (max 10 words).',
                            ],
                            'category' => [
                                'type' => 'STRING',
                                'description' => 'Short context/project tag (1-2 words).',
                            ],
                        ],
                        'required' => ['task', 'priority', 'priority_reason', 'category'],
                    ],
                ],
            ],
            'required' => ['title', 'summary', 'key_decisions', 'action_items'],
        ];

        $rawResult = $this->gemini->generateJson($systemInstruction, $userPrompt, $schema);
        $normalized = self::normalize($rawResult);
        $normalized['engine_used'] = $engine['label'];
        return $normalized;
    }

    /**
     * Deterministic PHP post-processing & guardrails over raw extractor output.
     * Kept public and static so it can be unit-tested offline without API calls.
     *
     * @param array<string, mixed> $raw
     * @return array{
     *   title: string,
     *   summary: string,
     *   key_decisions: array<int, string>,
     *   action_items: array<int, array<string, mixed>>
     * }
     */
    public static function normalize(array $raw): array
    {
        $title = trim((string) ($raw['title'] ?? ''));
        if ($title === '') {
            $title = 'Untitled Note';
        }

        $summary = trim((string) ($raw['summary'] ?? ''));
        if ($summary === '') {
            $summary = 'No summary generated.';
        }

        $decisions = [];
        if (isset($raw['key_decisions']) && is_array($raw['key_decisions'])) {
            foreach ($raw['key_decisions'] as $d) {
                $clean = trim((string) $d);
                if ($clean !== '') {
                    $decisions[] = $clean;
                }
            }
        }

        $items = [];
        $seenTasks = [];
        $rawItems = isset($raw['action_items']) && is_array($raw['action_items']) ? $raw['action_items'] : [];

        foreach ($rawItems as $row) {
            if (!is_array($row)) {
                continue;
            }

            $task = trim((string) ($row['task'] ?? ''));
            if ($task === '') {
                continue;
            }

            // Deduplicate identical tasks within the same note
            $dedupeKey = mb_strtolower($task);
            if (isset($seenTasks[$dedupeKey])) {
                continue;
            }
            $seenTasks[$dedupeKey] = true;

            $owner = self::sanitizeOwner($row['owner'] ?? null);
            $dueDateRaw = self::nullableTrim($row['due_date_raw'] ?? null);
            $dueDate = self::sanitizeDate($row['due_date'] ?? null);

            $priority = strtolower(trim((string) ($row['priority'] ?? 'medium')));
            if (!in_array($priority, ['high', 'medium', 'low'], true)) {
                $priority = 'medium';
            }

            $priorityReason = self::nullableTrim($row['priority_reason'] ?? null);
            $category = self::nullableTrim($row['category'] ?? null) ?? 'General';

            // Flag for Triage whenever owner or due date is missing/ambiguous
            $triageReasons = [];
            if ($owner === null) {
                $triageReasons[] = 'Missing owner';
            }
            if ($dueDate === null) {
                $triageReasons[] = $dueDateRaw !== null
                    ? "Vague deadline (\"{$dueDateRaw}\")"
                    : 'No due date';
            }

            $items[] = [
                'task' => $task,
                'owner' => $owner,
                'due_date' => $dueDate,
                'due_date_raw' => $dueDateRaw,
                'priority' => $priority,
                'priority_reason' => $priorityReason,
                'category' => $category,
                'needs_triage' => $triageReasons !== [],
                'triage_reason' => $triageReasons !== [] ? implode(' & ', $triageReasons) : null,
            ];
        }

        return [
            'title' => $title,
            'summary' => $summary,
            'key_decisions' => array_slice($decisions, 0, 5),
            'action_items' => $items,
        ];
    }

    private static function sanitizeOwner(mixed $value): ?string
    {
        $clean = self::nullableTrim($value);
        if ($clean === null) {
            return null;
        }
        if (in_array(mb_strtolower($clean), self::PLACEHOLDER_OWNERS, true)) {
            return null;
        }
        return $clean;
    }

    private static function sanitizeDate(mixed $value): ?string
    {
        $clean = self::nullableTrim($value);
        if ($clean === null) {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $clean));
        return checkdate($m, $d, $y) ? $clean : null;
    }

    private static function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim((string) $value);
        return $clean === '' ? null : $clean;
    }
}
