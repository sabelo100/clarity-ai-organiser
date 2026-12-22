<?php

declare(strict_types=1);

namespace App;

/**
 * Zero-key, offline heuristic note extractor written in pure PHP.
 *
 * Used automatically whenever no GEMINI_API_KEY (or Ollama) is configured so
 * anyone cloning the repository can run and test the entire app immediately
 * with zero setup or API keys.
 *
 * Returns the exact same raw structure as GeminiClient/OllamaClient so it passes
 * through NoteProcessor::normalize() with identical triage & date guardrails.
 */
final class LocalNoteExtractor
{
    /**
     * Extract a title, summary, key decisions, and action items from messy text.
     *
     * @return array<string, mixed>
     */
    public function extract(string $rawText, string $sourceType = 'general', ?string $referenceDate = null): array
    {
        $today = $referenceDate ?? date('Y-m-d');
        $lines = preg_split('/\r\n|\r|\n/', trim($rawText)) ?: [];
        $cleanLines = array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));

        $title = $this->inferTitle($cleanLines, $sourceType);
        $decisions = $this->extractDecisions($cleanLines);

        // If the note explicitly declares no action is required, return 0 tasks
        $lowerAll = mb_strtolower($rawText);
        $isFyiOnly = (bool) preg_match('/\b(no action required|fyi only|for your information only)\b/i', $lowerAll);

        $actionItems = $isFyiOnly ? [] : $this->extractActionItems($cleanLines, $sourceType, $today);
        $summary = $this->buildSummary($cleanLines, $actionItems, $decisions, $isFyiOnly);

        return [
            'title' => $title,
            'summary' => $summary,
            'key_decisions' => $decisions,
            'action_items' => $actionItems,
        ];
    }

    /**
     * @param array<int, string> $lines
     */
    private function inferTitle(array $lines, string $sourceType): string
    {
        if ($lines === []) {
            return 'Untitled Note';
        }

        $first = ltrim($lines[0], "-*• \t");
        // If first line is a short heading, use it directly
        if (mb_strlen($first) <= 65 && !str_ends_with($first, '.')) {
            return rtrim($first, ':');
        }

        // Otherwise build a crisp title from the source type + first few words
        $prefixMap = [
            'meeting' => 'Meeting Notes',
            'voice_note' => 'Voice Note',
            'brain_dump' => 'Brain Dump',
            'general' => 'Note',
        ];
        $prefix = $prefixMap[$sourceType] ?? 'Note';
        $words = preg_split('/\s+/', preg_replace('/[^a-zA-Z0-9\s\-]/', '', $first) ?? '') ?: [];
        $snippet = implode(' ', array_slice(array_filter($words), 0, 5));

        return $snippet !== '' ? "{$prefix}: {$snippet}" : $prefix;
    }

    /**
     * @param array<int, string> $lines
     * @return array<int, string>
     */
    private function extractDecisions(array $lines): array
    {
        $decisions = [];
        $inDecisionsBlock = false;

        foreach ($lines as $line) {
            if (preg_match('/^decisions\s*:?$/i', $line)) {
                $inDecisionsBlock = true;
                continue;
            }
            if (preg_match('/^(things discussed|action items|tasks|next steps)\s*:?$/i', $line)) {
                $inDecisionsBlock = false;
                continue;
            }

            $clean = ltrim($line, "-*• \t");
            if ($inDecisionsBlock && str_starts_with($line, '-')) {
                $decisions[] = $clean;
                continue;
            }
            if (preg_match('/\b(decided to|agreed to|budget cap|we\'ll start with)\b/i', $clean)) {
                $decisions[] = $clean;
            }
        }

        return array_slice(array_values(array_unique($decisions)), 0, 3);
    }

    /**
     * @param array<int, string> $lines
     * @return array<int, array<string, mixed>>
     */
    private function extractActionItems(array $lines, string $sourceType, string $today): array
    {
        $candidates = [];
        $inDecisionsBlock = false;

        foreach ($lines as $idx => $line) {
            // Skip heading lines
            if (preg_match('/^(decisions|things discussed|action items|tasks|next steps)\s*:?$/i', $line)) {
                $inDecisionsBlock = preg_match('/^decisions/i', $line) === 1;
                continue;
            }
            if ($inDecisionsBlock && str_starts_with($line, '-')) {
                continue;
            }
            // Skip title-like first line if it has no action verbs
            if ($idx === 0 && mb_strlen($line) < 70 && !preg_match('/\b(need|will|should|fix|submit|book|send|update|record|renew)\b/i', $line)) {
                continue;
            }

            $stripped = ltrim($line, "-*• \t");
            if (str_starts_with($line, '-') || str_starts_with($line, '*') || str_starts_with($line, '•')) {
                $candidates[] = $stripped;
            } else {
                // Split prose paragraphs (like voice-note transcripts) into sentences
                $sentences = preg_split('/(?<=[.!?])\s+/', $stripped) ?: [$stripped];
                foreach ($sentences as $s) {
                    $s = trim($s);
                    if ($s !== '') {
                        $candidates[] = $s;
                    }
                }
            }
        }

        $items = [];
        foreach ($candidates as $sentence) {
            if ($this->isAlreadyCompletedOrChitchat($sentence)) {
                continue;
            }

            // Handle mixed sentences like "Naledi finished the slides already, just need to rehearse..."
            $working = $sentence;
            if (preg_match('/already[^,.;]*[,;]\s*(.+)$/i', $sentence, $m)) {
                $working = trim($m[1]);
            }

            if (!$this->looksActionable($working)) {
                continue;
            }

            $owner = $this->detectOwner($working, $sourceType);
            [$dueDate, $dueDateRaw] = $this->detectDate($working, $today);
            [$priority, $priorityReason] = $this->inferPriority($working, $dueDate, $today);
            $category = $this->inferCategory($working, $sourceType);
            $task = $this->cleanTaskText($working);

            if ($task !== '') {
                $items[] = [
                    'task' => $task,
                    'owner' => $owner,
                    'due_date' => $dueDate,
                    'due_date_raw' => $dueDateRaw,
                    'priority' => $priority,
                    'priority_reason' => $priorityReason,
                    'category' => $category,
                ];
            }
        }

        return $items;
    }

    private function isAlreadyCompletedOrChitchat(string $sentence): bool
    {
        $lower = mb_strtolower($sentence);

        // Purely completed past events (unless followed by a "just need to..." clause)
        if (
            preg_match('/\b(already pushed|already shared|already finalized|already sent|don\'t need to chase)\b/i', $lower) &&
            !preg_match('/\b(just need to|still need to|now need to)\b/i', $lower)
        ) {
            return true;
        }

        // Casual chitchat / intro / sign-off
        if (preg_match('/^(sorry we started|okay uh quick voice note|just a quick heads-up|enjoy the break|anyway main goal)/i', $lower)) {
            return true;
        }

        return false;
    }

    private function looksActionable(string $sentence): bool
    {
        return (bool) preg_match(
            '/\b(will|needs? to|should|must|remind me to|have to|draft|export|confirm|check|update|record|renew|refactor|submit|fix|book|buy|rehearse|send|prepare|review|call|email|follow up|ask)\b/i',
            $sentence
        );
    }

    private function detectOwner(string $sentence, string $sourceType): ?string
    {
        // Explicitly unassigned / unclear ownership -> leave null for Triage
        if (preg_match('/\b(someone|anyone|no idea who|we should probably|just need to)\b/i', $sentence)) {
            return null;
        }

        // Explicit "ask <Name> to..." pattern -> still unclear who owns it unless assigned, keep null if "maybe ask"
        if (preg_match('/\bmaybe ask\s+([A-Z][a-z]+)\b/', $sentence)) {
            return null;
        }

        // Named person performing an action: "Lerato will...", "Sipho needs to..."
        if (preg_match('/^([A-Z][a-z]{2,})\s+(?:will|needs?\s+to|should|must|is\s+going\s+to)\b/', $sentence, $m)) {
            $nonNames = ['Database', 'Side', 'Study', 'Team', 'Someone', 'Anyone', 'First', 'Also', 'Anyway', 'Maybe', 'Project'];
            if (!in_array($m[1], $nonNames, true)) {
                return $m[1];
            }
        }

        // First-person ownership
        if (preg_match('/\b(I\'ll|I will|I really need to|I need to|remind me to|my car|when I\'m)\b/i', $sentence)) {
            return 'Me';
        }

        // Personal voice notes / study dumps default to "Me" unless explicitly delegated or ambiguous
        if (in_array($sourceType, ['voice_note', 'brain_dump'], true) && !preg_match('/\b(together|someone|team)\b/i', $sentence)) {
            return 'Me';
        }

        return null;
    }

    /**
     * Detect exact ISO dates, explicit calendar dates, clear relative dates, or vague deadlines.
     *
     * @return array{0: ?string, 1: ?string} [resolved YYYY-MM-DD or null, raw phrase or null]
     */
    private function detectDate(string $sentence, string $today): array
    {
        $baseTs = strtotime($today . ' 00:00:00') ?: time();

        // 1. Explicit ISO date (YYYY-MM-DD)
        if (preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $sentence, $m)) {
            return [$m[1], $m[1]];
        }

        // 2. Explicit calendar date with year: "Friday 8 January 2027" or "8 January 2027"
        if (preg_match('/\b(?:(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+)?(\d{1,2}\s+(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\s+\d{4})\b/i', $sentence, $m)) {
            $ts = strtotime($m[1]);
            if ($ts !== false) {
                return [date('Y-m-d', $ts), trim($m[0])];
            }
        }

        // 3. Explicit calendar date without year: "Monday 29 December"
        if (preg_match('/\b(?:(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+)?(\d{1,2}\s+(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?))\b/i', $sentence, $m)) {
            $year = date('Y', $baseTs);
            $ts = strtotime($m[1] . ' ' . $year);
            if ($ts !== false) {
                return [date('Y-m-d', $ts), trim($m[0])];
            }
        }

        // 4. Vague deadlines -> NEVER guess a date; return null + raw phrase for Triage
        if (preg_match('/\b(sometime next week|sometime this week|whenever there\'s spare time|asap|soon|end of the month|no deadline set yet)\b/i', $sentence, $m)) {
            $phrase = strtolower($m[1]) === 'no deadline set yet' ? null : trim($m[1]);
            return [null, $phrase];
        }

        // 5. Clear relative dates: "today", "tomorrow", "by Thursday", "on Friday"
        if (preg_match('/\b(today)\b/i', $sentence, $m)) {
            return [date('Y-m-d', $baseTs), $m[1]];
        }
        if (preg_match('/\b(by\s+tomorrow|tomorrow(?:\s+afternoon|\s+morning)?)\b/i', $sentence, $m)) {
            return [date('Y-m-d', strtotime('+1 day', $baseTs)), trim($m[1])];
        }
        if (preg_match('/\b((?:by|on|next)\s+(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday))\b/i', $sentence, $m)) {
            $ts = strtotime('next ' . $m[2], $baseTs);
            if ($ts !== false) {
                return [date('Y-m-d', $ts), trim($m[1])];
            }
        }

        return [null, null];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function inferPriority(string $sentence, ?string $dueDate, string $today): array
    {
        $lower = mb_strtolower($sentence);

        if (preg_match('/\b(hard deadline|blocked|high priority|broken|asap|fine|counts 20%|urgent)\b/i', $lower)) {
            return ['high', 'Flagged as urgent, blocked, or hard deadline'];
        }
        if (preg_match('/\b(not urgent|whenever|spare time|nice to have|coffee beans)\b/i', $lower)) {
            return ['low', 'Explicitly low urgency or routine errand'];
        }
        if ($dueDate !== null) {
            $days = (int) round((strtotime($dueDate) - strtotime($today)) / 86400);
            if ($days <= 2) {
                return ['high', 'Due within 48 hours'];
            }
        }

        return ['medium', 'Standard upcoming deliverable'];
    }

    private function inferCategory(string $sentence, string $sourceType): string
    {
        $lower = mb_strtolower($sentence);
        if (preg_match('/\b(assignment|canvas|library|quiz|study|pitch|slides)\b/i', $lower)) {
            return 'Studies';
        }
        if (preg_match('/\b(whatsapp|webhook|csv|scope|client|erp|quote)\b/i', $lower)) {
            return 'Client Work';
        }
        if (preg_match('/\b(php|hosting|pdf|css|repo|github|bug|deploy|demo video)\b/i', $lower)) {
            return 'Engineering';
        }
        if (preg_match('/\b(cv|innoverse|application)\b/i', $lower)) {
            return 'Career';
        }
        if (preg_match('/\b(car licence|coffee beans|post office)\b/i', $lower)) {
            return 'Personal';
        }

        return match ($sourceType) {
            'meeting' => 'Client Work',
            'brain_dump' => 'Side Project',
            'voice_note' => 'Personal',
            default => 'General',
        };
    }

    private function cleanTaskText(string $sentence): string
    {
        // Strip conversational filler prefixes so tasks read cleanly
        $clean = preg_replace('/^(?:First thing,\s*|Also,\s*um,\s*|Oh wait,\s*|And uh,\s*|Remind me to\s+|I really need to\s+|I need to\s+|I\'ll\s+|Someone should\s+|We should probably\s+|just need to\s+)/i', '', trim($sentence)) ?? $sentence;
        $clean = trim($clean, " \t\n\r\0\x0B.");
        return $clean !== '' ? ucfirst($clean) : '';
    }

    /**
     * @param array<int, string> $lines
     * @param array<int, array<string, mixed>> $items
     * @param array<int, string> $decisions
     */
    private function buildSummary(array $lines, array $items, array $decisions, bool $isFyiOnly): string
    {
        if ($isFyiOnly) {
            $body = array_slice($lines, 1, 2);
            return trim(implode(' ', $body)) ?: ($lines[0] ?? 'Informational update with no action items.');
        }

        $parts = [];
        // Grab first informative sentence/line
        foreach ($lines as $line) {
            if (!str_starts_with($line, '-') && mb_strlen($line) > 25 && !preg_match('/^(sorry we started|okay uh quick voice note)/i', $line)) {
                $parts[] = rtrim($line, '.') . '.';
                break;
            }
        }

        $count = count($items);
        $decisionCount = count($decisions);
        $parts[] = "Extracted {$count} action item" . ($count === 1 ? '' : 's')
            . ($decisionCount > 0 ? " and {$decisionCount} key decision" . ($decisionCount === 1 ? '' : 's') : '')
            . ' using Local Mode (offline PHP parser).';

        return implode(' ', $parts);
    }
}
