/**
 * Clarity AI Organiser — Frontend Controller (Vanilla JS)
 *
 * Security notes:
 * - Never handles or stores API keys (all AI calls go through the PHP backend).
 * - Escapes all user- and AI-generated strings via escapeHtml() before DOM insertion to prevent XSS.
 */
(() => {
    // Client-side UI state synchronized with GET /api/dashboard
    const state = {
        dashboard: null,
        samples: [],
        activeTab: 'open',
        search: '',
        priority: '',
    };

    // Always route via api.php?route=... so the app works identically under
    // `php -S localhost:8000`, XAMPP Apache, and Docker without rewrite rules.
    const apiUrl = (route) => `api.php?route=${encodeURIComponent(route)}`;

    async function apiFetch(route, options = {}) {
        const res = await fetch(apiUrl(route), {
            headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
            ...options,
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            throw new Error(data.error || `Request failed (${res.status})`);
        }
        return data;
    }

    // Escape HTML entities so messy notes or AI output can never inject scripts (XSS protection)
    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatDateBadge(item) {
        if (item.is_overdue) {
            return `<span class="badge badge-overdue">${escapeHtml(item.urgency_label)}</span>`;
        }
        if (item.due_date) {
            return `<span>📅 ${escapeHtml(item.urgency_label)} (${escapeHtml(item.due_date)})</span>`;
        }
        if (item.due_date_raw) {
            return `<span>⏳ Vague: "${escapeHtml(item.due_date_raw)}"</span>`;
        }
        return `<span>⏳ No due date</span>`;
    }

    function renderDashboard() {
        const d = state.dashboard;
        if (!d) return;

        // Topbar pills — transparently show active engine (Gemini, Ollama, or Zero-Key Local Mode)
        document.getElementById('todayBadge').textContent = `Today: ${d.today}`;
        const apiBadge = document.getElementById('apiStatusBadge');
        const localBanner = document.getElementById('localModeBanner');
        const engine = d.engine || { mode: 'local', label: 'Local Mode (No API Key Needed)' };

        apiBadge.textContent = engine.label;
        if (engine.mode === 'local') {
            apiBadge.className = 'pill pill-warn';
            localBanner.classList.remove('hidden');
        } else {
            apiBadge.className = 'pill pill-ok';
            localBanner.classList.add('hidden');
        }

        // Stats
        document.getElementById('statOpen').textContent = d.stats.open_tasks;
        document.getElementById('statOverdue').textContent = d.stats.overdue_tasks;
        document.getElementById('statTriage').textContent = d.stats.triage_count;
        document.getElementById('statDone').textContent = d.stats.done_tasks;
        document.getElementById('notesCount').textContent = d.stats.total_notes;

        renderTopThree(d.top_three || []);
        renderTriage(d.triage || []);
        renderWorkspace();
    }

    function renderTopThree(topThree) {
        const container = document.getElementById('topThreeList');
        if (!topThree.length) {
            container.innerHTML = `<p class="empty-state">No open tasks yet. Capture a note above to generate your focus list.</p>`;
            return;
        }

        container.innerHTML = topThree.map((item, idx) => `
            <div class="focus-item ${item.is_overdue ? 'is-overdue' : ''}">
                <div class="focus-rank">${idx + 1}</div>
                <div class="focus-body">
                    <div class="focus-title">${escapeHtml(item.task)}</div>
                    <div class="meta-row">
                        <span class="badge badge-${escapeHtml(item.priority)}">${escapeHtml(item.priority)}</span>
                        <span class="badge badge-tag">${escapeHtml(item.category)}</span>
                        <span>👤 ${item.owner ? escapeHtml(item.owner) : '<em>Unassigned</em>'}</span>
                        ${formatDateBadge(item)}
                    </div>
                    ${item.priority_reason ? `<div class="task-reason">Why now: ${escapeHtml(item.priority_reason)}</div>` : ''}
                </div>
                <button class="btn btn-ghost btn-sm" data-action="complete" data-id="${item.id}" title="Mark done">✓ Done</button>
            </div>
        `).join('');
    }

    function renderTriage(triageItems) {
        const section = document.getElementById('triageSection');
        const badge = document.getElementById('triageBadge');
        const list = document.getElementById('triageList');

        badge.textContent = triageItems.length;
        if (!triageItems.length) {
            section.classList.add('hidden');
            return;
        }

        section.classList.remove('hidden');
        list.innerHTML = triageItems.map((item) => `
            <div class="triage-item" data-triage-id="${item.id}">
                <div class="triage-top">
                    <div>
                        <div class="task-text">${escapeHtml(item.task)}</div>
                        <div class="triage-reason">⚠ ${escapeHtml(item.triage_reason || 'Needs clarification')} · From "${escapeHtml(item.note_title)}"</div>
                    </div>
                    <span class="badge badge-${escapeHtml(item.priority)}">${escapeHtml(item.priority)}</span>
                </div>
                <form class="triage-form" data-id="${item.id}">
                    <input
                        type="text"
                        name="owner"
                        placeholder="Assign owner (e.g. Me, Sarah)"
                        value="${escapeHtml(item.owner || '')}"
                        aria-label="Owner"
                    >
                    <input
                        type="date"
                        name="due_date"
                        value="${escapeHtml(item.due_date || '')}"
                        aria-label="Due date"
                    >
                    <button type="submit" class="btn btn-primary btn-sm">Resolve</button>
                </form>
            </div>
        `).join('');
    }

    function renderWorkspace() {
        const d = state.dashboard;
        if (!d) return;

        const tasksPane = document.getElementById('tasksPane');
        const notesPane = document.getElementById('notesPane');
        const filters = document.getElementById('taskFilters');

        if (state.activeTab === 'notes') {
            tasksPane.classList.add('hidden');
            filters.classList.add('hidden');
            notesPane.classList.remove('hidden');
            renderNotesList(d.notes || []);
            return;
        }

        tasksPane.classList.remove('hidden');
        filters.classList.remove('hidden');
        notesPane.classList.add('hidden');

        const query = state.search.trim().toLowerCase();
        const filtered = (d.items || []).filter((item) => {
            if (item.status !== state.activeTab) return false;
            if (state.priority && item.priority !== state.priority) return false;
            if (query) {
                const hay = `${item.task} ${item.owner || ''} ${item.category} ${item.note_title}`.toLowerCase();
                if (!hay.includes(query)) return false;
            }
            return true;
        });

        const taskList = document.getElementById('taskList');
        if (!filtered.length) {
            taskList.innerHTML = `<p class="empty-state">No ${state.activeTab} tasks match your current view.</p>`;
            return;
        }

        taskList.innerHTML = filtered.map((item) => `
            <div class="task-row ${item.status === 'done' ? 'is-done' : ''}">
                <input
                    type="checkbox"
                    class="task-check"
                    data-action="toggle"
                    data-id="${item.id}"
                    ${item.status === 'done' ? 'checked' : ''}
                    aria-label="Toggle task completion"
                >
                <div class="task-main">
                    <div class="task-text">${escapeHtml(item.task)}</div>
                    <div class="meta-row">
                        <span class="badge badge-${escapeHtml(item.priority)}">${escapeHtml(item.priority)}</span>
                        <span class="badge badge-tag">${escapeHtml(item.category)}</span>
                        <span>👤 ${item.owner ? escapeHtml(item.owner) : '<em>Unassigned</em>'}</span>
                        ${formatDateBadge(item)}
                        ${item.needs_triage && item.status === 'open' ? `<span class="badge badge-warn">Needs Triage</span>` : ''}
                        <span>📝 ${escapeHtml(item.note_title)}</span>
                    </div>
                    ${item.priority_reason ? `<div class="task-reason">${escapeHtml(item.priority_reason)}</div>` : ''}
                </div>
                <div class="task-actions">
                    <button class="btn-danger-ghost" data-action="delete-item" data-id="${item.id}" title="Delete task">✕</button>
                </div>
            </div>
        `).join('');
    }

    function renderNotesList(notes) {
        const container = document.getElementById('notesList');
        if (!notes.length) {
            container.innerHTML = `<p class="empty-state">No notes saved yet. Paste a note on the left to begin.</p>`;
            return;
        }

        container.innerHTML = notes.map((note) => `
            <article class="note-card">
                <div class="note-card-head">
                    <div>
                        <h3>${escapeHtml(note.title)}</h3>
                        <div class="meta-row">
                            <span class="badge badge-tag">${escapeHtml(note.source_type.replace('_', ' '))}</span>
                            <span>${note.total_items} action item${note.total_items === 1 ? '' : 's'} (${note.open_items} open)</span>
                            <span>Saved ${escapeHtml(note.created_at.slice(0, 10))}</span>
                        </div>
                    </div>
                    <button class="btn-danger-ghost" data-action="delete-note" data-id="${note.id}" title="Delete note and its tasks">Delete</button>
                </div>
                <p class="note-summary">${escapeHtml(note.summary)}</p>
                ${note.key_decisions && note.key_decisions.length ? `
                    <div class="meta-row"><strong>Key decisions:</strong></div>
                    <ul class="note-decisions">
                        ${note.key_decisions.map((dec) => `<li>${escapeHtml(dec)}</li>`).join('')}
                    </ul>
                ` : ''}
                <details class="raw-note">
                    <summary>View original note text</summary>
                    <pre>${escapeHtml(note.raw_text)}</pre>
                </details>
            </article>
        `).join('');
    }

    function renderSamples() {
        const container = document.getElementById('sampleButtons');
        container.innerHTML = state.samples.map((s) => `
            <button type="button" class="sample-chip" data-sample-id="${escapeHtml(s.id)}">
                ${escapeHtml(s.label)}
            </button>
        `).join('');
    }

    function showFeedback(message, type = 'success') {
        const el = document.getElementById('extractFeedback');
        el.textContent = message;
        el.className = `feedback feedback-${type}`;
        el.classList.remove('hidden');
    }

    function renderLatestResult(note) {
        const box = document.getElementById('latestResult');
        const count = (note.action_items || []).length;
        const triageCount = (note.action_items || []).filter((i) => i.needs_triage).length;
        box.innerHTML = `
            <h3>✓ ${escapeHtml(note.title)}</h3>
            <p>${escapeHtml(note.summary)}</p>
            <div class="meta-row">
                <strong>${count} action item${count === 1 ? '' : 's'} extracted</strong>
                ${triageCount > 0 ? `<span>· ${triageCount} sent to Needs Triage</span>` : ''}
                ${note.engine_used ? `<span>· Engine: ${escapeHtml(note.engine_used)}</span>` : ''}
            </div>
        `;
        box.classList.remove('hidden');
    }

    // Event bindings
    document.getElementById('sampleButtons').addEventListener('click', (e) => {
        const btn = e.target.closest('[data-sample-id]');
        if (!btn) return;
        const sample = state.samples.find((s) => s.id === btn.dataset.sampleId);
        if (!sample) return;
        document.getElementById('rawText').value = sample.content;
        document.getElementById('sourceType').value = sample.source_type;
        document.getElementById('extractFeedback').classList.add('hidden');
    });

    document.getElementById('clearBtn').addEventListener('click', () => {
        document.getElementById('rawText').value = '';
        document.getElementById('extractFeedback').classList.add('hidden');
        document.getElementById('latestResult').classList.add('hidden');
    });

    document.getElementById('noteForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const rawText = document.getElementById('rawText').value.trim();
        const sourceType = document.getElementById('sourceType').value;
        if (!rawText) return;

        const btn = document.getElementById('extractBtn');
        const label = btn.querySelector('.btn-label');
        btn.disabled = true;
        label.textContent = 'Analysing note...';
        document.getElementById('extractFeedback').classList.add('hidden');

        try {
            const res = await apiFetch('/notes', {
                method: 'POST',
                body: JSON.stringify({ raw_text: rawText, source_type: sourceType }),
            });
            state.dashboard = res.dashboard;
            renderDashboard();
            renderLatestResult(res.note);
            showFeedback('Note saved and action items organised.', 'success');
            document.getElementById('rawText').value = '';
        } catch (err) {
            showFeedback(err.message, 'error');
        } finally {
            btn.disabled = false;
            label.textContent = 'Extract Summary & Actions';
        }
    });

    // Triage inline resolve
    document.getElementById('triageList').addEventListener('submit', async (e) => {
        const form = e.target.closest('.triage-form');
        if (!form) return;
        e.preventDefault();

        const id = form.dataset.id;
        const owner = form.querySelector('input[name="owner"]').value.trim();
        const dueDate = form.querySelector('input[name="due_date"]').value.trim();

        try {
            const res = await apiFetch(`/items/${id}`, {
                method: 'PATCH',
                body: JSON.stringify({
                    owner: owner || null,
                    due_date: dueDate || null,
                }),
            });
            state.dashboard = { ...state.dashboard, ...res.dashboard };
            renderDashboard();
        } catch (err) {
            alert(err.message);
        }
    });

    // Clicks on Focus list, Task list, and Notes list
    document.addEventListener('click', async (e) => {
        const el = e.target.closest('[data-action]');
        if (!el) return;

        const action = el.dataset.action;
        const id = el.dataset.id;

        try {
            if (action === 'complete') {
                const res = await apiFetch(`/items/${id}`, {
                    method: 'PATCH',
                    body: JSON.stringify({ status: 'done' }),
                });
                state.dashboard = { ...state.dashboard, ...res.dashboard };
                renderDashboard();
            } else if (action === 'delete-item') {
                const res = await apiFetch(`/items/${id}`, { method: 'DELETE' });
                state.dashboard = { ...state.dashboard, ...res.dashboard };
                renderDashboard();
            } else if (action === 'delete-note') {
                if (!confirm('Delete this note and all its action items?')) return;
                const res = await apiFetch(`/notes/${id}`, { method: 'DELETE' });
                state.dashboard = { ...state.dashboard, ...res.dashboard };
                renderDashboard();
            }
        } catch (err) {
            alert(err.message);
        }
    });

    document.getElementById('taskList').addEventListener('change', async (e) => {
        const checkbox = e.target.closest('[data-action="toggle"]');
        if (!checkbox) return;
        const id = checkbox.dataset.id;
        const nextStatus = checkbox.checked ? 'done' : 'open';
        try {
            const res = await apiFetch(`/items/${id}`, {
                method: 'PATCH',
                body: JSON.stringify({ status: nextStatus }),
            });
            state.dashboard = { ...state.dashboard, ...res.dashboard };
            renderDashboard();
        } catch (err) {
            checkbox.checked = !checkbox.checked;
            alert(err.message);
        }
    });

    // Tabs & filters
    document.querySelectorAll('.tab').forEach((tab) => {
        tab.addEventListener('click', () => {
            document.querySelectorAll('.tab').forEach((t) => t.classList.remove('active'));
            tab.classList.add('active');
            state.activeTab = tab.dataset.tab;
            renderWorkspace();
        });
    });

    document.getElementById('searchInput').addEventListener('input', (e) => {
        state.search = e.target.value;
        renderWorkspace();
    });

    document.getElementById('priorityFilter').addEventListener('change', (e) => {
        state.priority = e.target.value;
        renderWorkspace();
    });

    // Initial load
    async function init() {
        try {
            const [dashboard, sampleRes] = await Promise.all([
                apiFetch('/dashboard'),
                apiFetch('/samples'),
            ]);
            state.dashboard = dashboard;
            state.samples = sampleRes.samples || [];
            renderSamples();
            renderDashboard();
        } catch (err) {
            showFeedback(`Failed to load dashboard: ${err.message}`, 'error');
        }
    }

    init();
})();
