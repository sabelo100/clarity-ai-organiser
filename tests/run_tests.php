<?php

declare(strict_types=1);

/**
 * Offline unit & integration tests for Clarity AI Organiser.
 * Run with: php tests/run_tests.php
 */

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/GeminiClient.php';
require_once __DIR__ . '/../src/OllamaClient.php';
require_once __DIR__ . '/../src/LocalNoteExtractor.php';
require_once __DIR__ . '/../src/NoteProcessor.php';
require_once __DIR__ . '/../src/Repository.php';

use App\Database;
use App\GeminiClient;
use App\LocalNoteExtractor;
use App\NoteProcessor;
use App\Repository;

$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "Running Clarity AI Organiser tests...\n\n";

// 1. NoteProcessor::normalize guardrails
echo "1. NoteProcessor::normalize() guardrails\n";
$normalized = NoteProcessor::normalize([
    'title' => '  Messy Sync  ',
    'summary' => 'Discussed prototype and hosting.',
    'key_decisions' => ['Start with prototype', ''],
    'action_items' => [
        [
            'task' => 'Export order CSVs',
            'owner' => 'Lerato',
            'due_date' => '2026-12-24',
            'due_date_raw' => 'by Thursday',
            'priority' => 'high',
            'priority_reason' => 'Unblocks prototype data',
            'category' => 'Client Work',
        ],
        [
            // Duplicate task should be removed
            'task' => 'export order csvs',
            'owner' => 'Lerato',
            'due_date' => '2026-12-24',
            'priority' => 'low',
        ],
        [
            // Placeholder owner "TBD" + invalid date "next week" should trigger triage
            'task' => 'Check PHP 8.2 hosting support',
            'owner' => 'TBD',
            'due_date' => 'next week',
            'due_date_raw' => 'sometime next week',
            'priority' => 'medium',
            'priority_reason' => 'Needed for deployment',
            'category' => 'Engineering',
        ],
        [
            // Impossible calendar date should be rejected to null
            'task' => 'Renew licence disc',
            'owner' => 'Me',
            'due_date' => '2026-02-30',
            'due_date_raw' => 'ASAP',
            'priority' => 'HIGH',
        ],
    ],
]);

assertTrue($normalized['title'] === 'Messy Sync', 'Trims note title');
assertTrue(count($normalized['key_decisions']) === 1, 'Filters empty key decisions');
assertTrue(count($normalized['action_items']) === 3, 'Deduplicates identical tasks case-insensitively');

$item0 = $normalized['action_items'][0];
assertTrue($item0['needs_triage'] === false, 'Clear owner + valid date does not need triage');

$item1 = $normalized['action_items'][1];
assertTrue($item1['owner'] === null, 'Nullifies placeholder owner "TBD"');
assertTrue($item1['due_date'] === null, 'Rejects non-ISO date string "next week"');
assertTrue($item1['needs_triage'] === true, 'Flags missing owner & vague date for triage');
assertTrue(str_contains((string) $item1['triage_reason'], 'Missing owner'), 'Triage reason mentions missing owner');
assertTrue(str_contains((string) $item1['triage_reason'], 'sometime next week'), 'Triage reason preserves vague phrase');

$item2 = $normalized['action_items'][2];
assertTrue($item2['due_date'] === null, 'Rejects invalid calendar date 2026-02-30');
assertTrue($item2['priority'] === 'high', 'Normalizes uppercase priority');
assertTrue($item2['needs_triage'] === true, 'Flags task with rejected date for triage');

// 2. Repository SQLite persistence, focus ranking, and triage resolution
echo "\n2. Repository persistence, focus scoring & triage resolution\n";
$db = new Database(':memory:');
$repo = new Repository($db->pdo());

$saved = $repo->createNoteWithItems([
    'title' => 'Sprint Kickoff',
    'source_type' => 'meeting',
    'raw_text' => 'Raw note content...',
    'summary' => 'Kickoff summary.',
    'key_decisions' => ['Ship MVP'],
], [
    [
        'task' => 'Fix overdue billing bug',
        'owner' => 'Me',
        'due_date' => '2026-12-20',
        'due_date_raw' => '20 Dec',
        'priority' => 'high',
        'priority_reason' => 'Blocking invoices',
        'category' => 'Engineering',
        'needs_triage' => false,
        'triage_reason' => null,
    ],
    [
        'task' => 'Submit assignment today',
        'owner' => 'Me',
        'due_date' => '2026-12-22',
        'due_date_raw' => 'today',
        'priority' => 'high',
        'priority_reason' => 'Worth 20%',
        'category' => 'Studies',
        'needs_triage' => false,
        'triage_reason' => null,
    ],
    [
        'task' => 'Clarify hosting plan',
        'owner' => null,
        'due_date' => null,
        'due_date_raw' => 'soon',
        'priority' => 'low',
        'priority_reason' => 'Nice to know',
        'category' => 'Admin',
        'needs_triage' => true,
        'triage_reason' => 'Missing owner & Vague deadline ("soon")',
    ],
]);

$dashboard = $repo->getDashboard('2026-12-22');
assertTrue($dashboard['stats']['total_notes'] === 1, 'Saves 1 note');
assertTrue($dashboard['stats']['open_tasks'] === 3, 'Saves 3 open tasks');
assertTrue($dashboard['stats']['overdue_tasks'] === 1, 'Detects 1 overdue task');
assertTrue($dashboard['stats']['triage_count'] === 1, 'Detects 1 triage task');
assertTrue($dashboard['top_three'][0]['task'] === 'Fix overdue billing bug', 'Ranks overdue high-priority task #1');
assertTrue($dashboard['top_three'][1]['task'] === 'Submit assignment today', 'Ranks due-today high-priority task #2');

// Resolve the triage item by assigning owner + due date
$triageId = $dashboard['triage'][0]['id'];
$resolved = $repo->updateActionItem($triageId, [
    'owner' => 'Sipho',
    'due_date' => '2026-12-28',
]);
assertTrue($resolved !== null && $resolved['needs_triage'] === false, 'Resolving owner + date clears needs_triage');

// Mark #1 task done
$done = $repo->updateActionItem($dashboard['top_three'][0]['id'], ['status' => 'done']);
assertTrue($done !== null && $done['status'] === 'done' && $done['completed_at'] !== null, 'Marks task done with timestamp');

$after = $repo->getDashboard('2026-12-22');
assertTrue($after['stats']['done_tasks'] === 1, 'Updates completed count');
assertTrue($after['stats']['triage_count'] === 0, 'Triage queue is now empty');

// Cascade delete note
assertTrue($repo->deleteNote($saved['id']) === true, 'Deletes note');
assertTrue($repo->getDashboard('2026-12-22')['stats']['open_tasks'] === 0, 'Cascade-deletes child action items');

// 3. Security & sample notes verification
echo "\n3. Security & sample notes verification\n";
$leaked = 'Failed request with key AIzaSyDummyFakeKey1234567890abcdef inside error';
$redacted = \App\GeminiClient::redactSecrets($leaked);
assertTrue(!str_contains($redacted, 'AIzaSy'), 'Redacts Google API keys from error messages');
assertTrue(str_contains($redacted, '[REDACTED_API_KEY]'), 'Replaces leaked key with redaction placeholder');

$sampleFiles = glob(__DIR__ . '/../samples/*.txt') ?: [];
assertTrue(count($sampleFiles) >= 3, 'Includes at least 3 sample note files (' . count($sampleFiles) . ' found)');

// 4. End-to-end Zero-Key Local Mode extraction across all 4 sample notes
echo "\n4. Zero-Key Local Mode extraction on all 4 sample notes\n";
$localProcessor = new NoteProcessor(new GeminiClient(''), null, new LocalNoteExtractor(), 'auto');
assertTrue($localProcessor->activeEngine()['mode'] === 'local', 'Automatically selects Local Mode when no API key is set');

$sample1 = $localProcessor->process((string) file_get_contents(__DIR__ . '/../samples/01-client-meeting.txt'), 'meeting', '2026-12-22');
assertTrue(count($sample1['action_items']) === 4, 'Sample 1 (client meeting) extracts 4 open tasks and skips already-shared logo');
assertTrue(count($sample1['key_decisions']) >= 2, 'Sample 1 captures key decisions');
$sample1Triage = array_filter($sample1['action_items'], static fn (array $i): bool => $i['needs_triage']);
assertTrue(count($sample1Triage) >= 1, 'Sample 1 sends unassigned/vague hosting task to Triage');

$sample2 = $localProcessor->process((string) file_get_contents(__DIR__ . '/../samples/02-voice-note-transcript.txt'), 'voice_note', '2026-12-22');
assertTrue(count($sample2['action_items']) >= 3, 'Sample 2 (voice note) extracts personal action items');
$sample2Triage = array_filter($sample2['action_items'], static fn (array $i): bool => $i['needs_triage']);
assertTrue(count($sample2Triage) >= 2, 'Sample 2 sends vague-deadline items (ASAP / next week) to Triage');

$sample3 = $localProcessor->process((string) file_get_contents(__DIR__ . '/../samples/03-study-sideproject-dump.txt'), 'brain_dump', '2026-12-22');
assertTrue(count($sample3['action_items']) >= 4, 'Sample 3 (brain dump) extracts open tasks and skips already-pushed bug fix');

$sample4 = $localProcessor->process((string) file_get_contents(__DIR__ . '/../samples/04-fyi-no-tasks.txt'), 'general', '2026-12-22');
assertTrue(count($sample4['action_items']) === 0, 'Sample 4 (FYI notice) extracts 0 fake tasks');

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
