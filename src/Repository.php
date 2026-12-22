<?php

declare(strict_types=1);

namespace App;

use PDO;

/**
 * Data access layer for notes, action items, and Focus/Triage aggregations.
 */
final class Repository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Save a processed note and all its extracted action items inside a transaction.
     *
     * @param array<string, mixed> $noteData
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    public function createNoteWithItems(array $noteData, array $items): array
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO notes (title, source_type, raw_text, summary, key_decisions, created_at)
                VALUES (:title, :source_type, :raw_text, :summary, :key_decisions, :created_at)
            SQL);
            $stmt->execute([
                ':title' => $noteData['title'],
                ':source_type' => $noteData['source_type'] ?? 'general',
                ':raw_text' => $noteData['raw_text'],
                ':summary' => $noteData['summary'],
                ':key_decisions' => json_encode($noteData['key_decisions'] ?? [], JSON_UNESCAPED_UNICODE),
                ':created_at' => $now,
            ]);

            $noteId = (int) $this->pdo->lastInsertId();

            $itemStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO action_items (
                    note_id, task, owner, due_date, due_date_raw,
                    priority, priority_reason, category, status,
                    needs_triage, triage_reason, created_at
                ) VALUES (
                    :note_id, :task, :owner, :due_date, :due_date_raw,
                    :priority, :priority_reason, :category, 'open',
                    :needs_triage, :triage_reason, :created_at
                )
            SQL);

            $savedItems = [];
            foreach ($items as $item) {
                $itemStmt->execute([
                    ':note_id' => $noteId,
                    ':task' => $item['task'],
                    ':owner' => $item['owner'],
                    ':due_date' => $item['due_date'],
                    ':due_date_raw' => $item['due_date_raw'],
                    ':priority' => $item['priority'],
                    ':priority_reason' => $item['priority_reason'],
                    ':category' => $item['category'],
                    ':needs_triage' => $item['needs_triage'] ? 1 : 0,
                    ':triage_reason' => $item['triage_reason'],
                    ':created_at' => $now,
                ]);

                $savedId = (int) $this->pdo->lastInsertId();
                $savedItems[] = $this->getActionItem($savedId);
            }

            $this->pdo->commit();

            $note = $this->getNote($noteId);
            $note['action_items'] = $savedItems;
            return $note;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getNote(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM notes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $row['id'] = (int) $row['id'];
        $row['key_decisions'] = json_decode((string) $row['key_decisions'], true) ?: [];
        return $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listNotes(): array
    {
        $stmt = $this->pdo->query(<<<'SQL'
            SELECT
                n.*,
                COUNT(a.id) AS total_items,
                SUM(CASE WHEN a.status = 'open' THEN 1 ELSE 0 END) AS open_items,
                SUM(CASE WHEN a.status = 'open' AND a.needs_triage = 1 THEN 1 ELSE 0 END) AS triage_items
            FROM notes n
            LEFT JOIN action_items a ON a.note_id = n.id
            GROUP BY n.id
            ORDER BY n.created_at DESC, n.id DESC
        SQL);

        $notes = [];
        foreach ($stmt->fetchAll() as $row) {
            $row['id'] = (int) $row['id'];
            $row['total_items'] = (int) $row['total_items'];
            $row['open_items'] = (int) ($row['open_items'] ?? 0);
            $row['triage_items'] = (int) ($row['triage_items'] ?? 0);
            $row['key_decisions'] = json_decode((string) $row['key_decisions'], true) ?: [];
            $notes[] = $row;
        }

        return $notes;
    }

    public function deleteNote(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM notes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getActionItem(int $id): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT a.*, n.title AS note_title, n.source_type AS note_source_type
            FROM action_items a
            JOIN notes n ON n.id = a.note_id
            WHERE a.id = :id
        SQL);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? $this->hydrateItem($row) : null;
    }

    /**
     * List action items with optional filters.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listActionItems(array $filters = []): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['status']) && in_array($filters['status'], ['open', 'done'], true)) {
            $where[] = 'a.status = :status';
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['priority']) && in_array($filters['priority'], ['high', 'medium', 'low'], true)) {
            $where[] = 'a.priority = :priority';
            $params[':priority'] = $filters['priority'];
        }

        if (isset($filters['needs_triage']) && $filters['needs_triage'] !== '') {
            $where[] = 'a.needs_triage = :needs_triage';
            $params[':needs_triage'] = ((int) $filters['needs_triage']) ? 1 : 0;
        }

        if (!empty($filters['note_id'])) {
            $where[] = 'a.note_id = :note_id';
            $params[':note_id'] = (int) $filters['note_id'];
        }

        if (!empty($filters['search'])) {
            $where[] = '(a.task LIKE :search OR COALESCE(a.owner, "") LIKE :search OR a.category LIKE :search OR n.title LIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }

        $sql = <<<'SQL'
            SELECT a.*, n.title AS note_title, n.source_type AS note_source_type
            FROM action_items a
            JOIN notes n ON n.id = a.note_id
        SQL;

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= ' ORDER BY CASE a.status WHEN "open" THEN 0 ELSE 1 END, a.created_at DESC, a.id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $today = date('Y-m-d');
        $items = array_map(fn (array $row): array => $this->hydrateItem($row, $today), $stmt->fetchAll());

        // Sort open items by smart focus score descending so the most important work floats to the top
        usort($items, static function (array $a, array $b): int {
            if ($a['status'] !== $b['status']) {
                return $a['status'] === 'open' ? -1 : 1;
            }
            if ($a['status'] === 'open' && $a['focus_score'] !== $b['focus_score']) {
                return $b['focus_score'] <=> $a['focus_score'];
            }
            return $b['id'] <=> $a['id'];
        });

        return $items;
    }

    /**
     * Update an action item (status, owner, due_date, priority, task, category).
     * Automatically recalculates needs_triage when owner or due_date changes.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function updateActionItem(int $id, array $fields): ?array
    {
        $existing = $this->getActionItem($id);
        if ($existing === null) {
            return null;
        }

        $task = array_key_exists('task', $fields) ? trim((string) $fields['task']) : $existing['task'];
        $owner = array_key_exists('owner', $fields)
            ? self::nullableTrim($fields['owner'])
            : $existing['owner'];
        $dueDate = array_key_exists('due_date', $fields)
            ? self::normalizeDateInput($fields['due_date'])
            : $existing['due_date'];
        $priority = array_key_exists('priority', $fields) && in_array($fields['priority'], ['high', 'medium', 'low'], true)
            ? (string) $fields['priority']
            : $existing['priority'];
        $category = array_key_exists('category', $fields) && trim((string) $fields['category']) !== ''
            ? trim((string) $fields['category'])
            : $existing['category'];
        $status = array_key_exists('status', $fields) && in_array($fields['status'], ['open', 'done'], true)
            ? (string) $fields['status']
            : $existing['status'];

        $completedAt = $existing['completed_at'];
        if ($status === 'done' && $existing['status'] !== 'done') {
            $completedAt = gmdate('Y-m-d\TH:i:s\Z');
        } elseif ($status === 'open') {
            $completedAt = null;
        }

        // Recalculate triage status cleanly based on whether owner & due_date are now resolved
        $triageReasons = [];
        if ($owner === null) {
            $triageReasons[] = 'Missing owner';
        }
        if ($dueDate === null) {
            $triageReasons[] = $existing['due_date_raw']
                ? 'Vague deadline ("' . $existing['due_date_raw'] . '")'
                : 'No due date';
        }

        $needsTriage = $triageReasons !== [] ? 1 : 0;
        $triageReason = $triageReasons !== [] ? implode(' & ', $triageReasons) : null;

        $stmt = $this->pdo->prepare(<<<'SQL'
            UPDATE action_items
            SET task = :task,
                owner = :owner,
                due_date = :due_date,
                priority = :priority,
                category = :category,
                status = :status,
                needs_triage = :needs_triage,
                triage_reason = :triage_reason,
                completed_at = :completed_at
            WHERE id = :id
        SQL);

        $stmt->execute([
            ':task' => $task !== '' ? $task : $existing['task'],
            ':owner' => $owner,
            ':due_date' => $dueDate,
            ':priority' => $priority,
            ':category' => $category,
            ':status' => $status,
            ':needs_triage' => $needsTriage,
            ':triage_reason' => $triageReason,
            ':completed_at' => $completedAt,
            ':id' => $id,
        ]);

        return $this->getActionItem($id);
    }

    public function deleteActionItem(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM action_items WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Build the Dashboard payload: summary stats, Today's Top 3 Focus items, Overdue items, and Triage queue.
     *
     * @return array<string, mixed>
     */
    public function getDashboard(?string $todayOverride = null): array
    {
        $today = $todayOverride ?? date('Y-m-d');
        $allItems = $this->listActionItems([]);
        $notes = $this->listNotes();

        $openItems = [];
        $doneItems = [];
        $overdueItems = [];
        $dueTodayItems = [];
        $triageItems = [];

        foreach ($allItems as $item) {
            // Recompute urgency relative to $today if overridden (useful for tests)
            if ($todayOverride !== null) {
                $item = $this->attachUrgency($item, $today);
            }

            if ($item['status'] === 'done') {
                $doneItems[] = $item;
                continue;
            }

            $openItems[] = $item;

            if ($item['is_overdue']) {
                $overdueItems[] = $item;
            } elseif ($item['due_date'] === $today) {
                $dueTodayItems[] = $item;
            }

            if ($item['needs_triage']) {
                $triageItems[] = $item;
            }
        }

        // Sort open items by focus_score descending for "Today's Top 3"
        usort($openItems, static fn (array $a, array $b): int => $b['focus_score'] <=> $a['focus_score']);
        $topThree = array_slice($openItems, 0, 3);

        return [
            'today' => $today,
            'stats' => [
                'total_notes' => count($notes),
                'open_tasks' => count($openItems),
                'done_tasks' => count($doneItems),
                'overdue_tasks' => count($overdueItems),
                'due_today' => count($dueTodayItems),
                'triage_count' => count($triageItems),
            ],
            'top_three' => $topThree,
            'overdue' => $overdueItems,
            'triage' => $triageItems,
            'items' => $allItems,
            'notes' => $notes,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateItem(array $row, ?string $today = null): array
    {
        $item = [
            'id' => (int) $row['id'],
            'note_id' => (int) $row['note_id'],
            'note_title' => (string) ($row['note_title'] ?? ''),
            'note_source_type' => (string) ($row['note_source_type'] ?? 'general'),
            'task' => (string) $row['task'],
            'owner' => $row['owner'] !== null && $row['owner'] !== '' ? (string) $row['owner'] : null,
            'due_date' => $row['due_date'] !== null && $row['due_date'] !== '' ? (string) $row['due_date'] : null,
            'due_date_raw' => $row['due_date_raw'] !== null && $row['due_date_raw'] !== '' ? (string) $row['due_date_raw'] : null,
            'priority' => (string) $row['priority'],
            'priority_reason' => $row['priority_reason'] !== null ? (string) $row['priority_reason'] : null,
            'category' => (string) $row['category'],
            'status' => (string) $row['status'],
            'needs_triage' => (bool) ((int) $row['needs_triage']),
            'triage_reason' => $row['triage_reason'] !== null ? (string) $row['triage_reason'] : null,
            'created_at' => (string) $row['created_at'],
            'completed_at' => $row['completed_at'] !== null ? (string) $row['completed_at'] : null,
        ];

        return $this->attachUrgency($item, $today ?? date('Y-m-d'));
    }

    /**
     * Deterministic focus scoring so "Today's Top 3" is transparent and explainable:
     * - Base priority: high=40, medium=25, low=10
     * - Deadline urgency: overdue=+55 (+2 per overdue day, capped at +20), due today=+45,
     *   due within 2 days=+30, due within 7 days=+15, later=+5, no date=+0
     * - Slight penalty (-5) if task still needs triage so clearly actionable items win ties
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function attachUrgency(array $item, string $today): array
    {
        $priorityWeights = ['high' => 40, 'medium' => 25, 'low' => 10];
        $score = $priorityWeights[$item['priority']] ?? 20;

        $isOverdue = false;
        $daysUntilDue = null;
        $urgencyLabel = 'No due date';

        if ($item['due_date'] !== null) {
            $dueTs = strtotime($item['due_date'] . ' 00:00:00');
            $todayTs = strtotime($today . ' 00:00:00');
            if ($dueTs !== false && $todayTs !== false) {
                $daysUntilDue = (int) round(($dueTs - $todayTs) / 86400);
                if ($daysUntilDue < 0) {
                    $isOverdue = $item['status'] === 'open';
                    $overdueDays = abs($daysUntilDue);
                    $score += 55 + min(20, $overdueDays * 2);
                    $urgencyLabel = $overdueDays === 1 ? '1 day overdue' : "{$overdueDays} days overdue";
                } elseif ($daysUntilDue === 0) {
                    $score += 45;
                    $urgencyLabel = 'Due today';
                } elseif ($daysUntilDue === 1) {
                    $score += 32;
                    $urgencyLabel = 'Due tomorrow';
                } elseif ($daysUntilDue <= 3) {
                    $score += 24;
                    $urgencyLabel = "Due in {$daysUntilDue} days";
                } elseif ($daysUntilDue <= 7) {
                    $score += 14;
                    $urgencyLabel = "Due in {$daysUntilDue} days";
                } else {
                    $score += 5;
                    $urgencyLabel = "Due {$item['due_date']}";
                }
            }
        }

        if ($item['needs_triage']) {
            $score -= 5;
        }

        $item['is_overdue'] = $isOverdue;
        $item['days_until_due'] = $daysUntilDue;
        $item['urgency_label'] = $urgencyLabel;
        $item['focus_score'] = $item['status'] === 'open' ? $score : 0;

        return $item;
    }

    private static function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }

    private static function normalizeDateInput(mixed $value): ?string
    {
        $trimmed = self::nullableTrim($value);
        if ($trimmed === null) {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $trimmed));
        return checkdate($m, $d, $y) ? $trimmed : null;
    }
}
