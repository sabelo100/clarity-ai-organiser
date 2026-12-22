<?php

declare(strict_types=1);

// Apply security headers to the HTML shell (prevents clickjacking, MIME sniffing, and inline script injection)
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Clarity — AI Note Organiser</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <header class="topbar">
        <div class="container topbar-inner">
            <div class="brand">
                <div class="brand-mark" aria-hidden="true">✦</div>
                <div>
                    <h1>Clarity</h1>
                    <p class="subtitle">AI Note Organiser &amp; Daily Focus</p>
                </div>
            </div>
            <div class="topbar-meta">
                <span id="todayBadge" class="pill pill-muted">Loading date...</span>
                <span id="apiStatusBadge" class="pill pill-muted">Checking AI...</span>
            </div>
        </div>
    </header>

    <main class="container layout">
        <!-- Optional Info Banner (shown in Zero-Key Local Mode so reviewers know Gemini/Ollama is optional) -->
        <section id="localModeBanner" class="banner banner-warn hidden">
            <strong>Running in Zero-Key Local Mode.</strong>
            Everything works offline right now with no API key! To upgrade to full LLM extraction, optionally add
            <code>GEMINI_API_KEY</code> (free) or <code>AI_PROVIDER=ollama</code> in <code>.env</code>.
        </section>

        <!-- Stats Strip -->
        <section class="stats-grid" aria-label="Overview metrics">
            <div class="stat-card">
                <span class="stat-label">Open Tasks</span>
                <strong id="statOpen" class="stat-value">0</strong>
            </div>
            <div class="stat-card stat-danger">
                <span class="stat-label">Overdue</span>
                <strong id="statOverdue" class="stat-value">0</strong>
            </div>
            <div class="stat-card stat-warn">
                <span class="stat-label">Needs Triage</span>
                <strong id="statTriage" class="stat-value">0</strong>
            </div>
            <div class="stat-card stat-success">
                <span class="stat-label">Completed</span>
                <strong id="statDone" class="stat-value">0</strong>
            </div>
        </section>

        <div class="two-col">
            <!-- LEFT COLUMN: Capture + Today's Top 3 -->
            <div class="col-left">
                <section class="card capture-card">
                    <div class="card-header">
                        <div>
                            <h2>Capture Messy Notes</h2>
                            <p class="muted">Paste meeting notes, voice transcripts, or a chaotic brain dump.</p>
                        </div>
                    </div>

                    <div class="sample-bar">
                        <span class="sample-label">Try a sample:</span>
                        <div id="sampleButtons" class="sample-buttons"></div>
                    </div>

                    <form id="noteForm">
                        <div class="form-row">
                            <label for="sourceType">Note type</label>
                            <select id="sourceType" name="source_type">
                                <option value="meeting">Meeting Notes</option>
                                <option value="voice_note">Voice-Note Transcript</option>
                                <option value="brain_dump">Study / Side-Project Brain Dump</option>
                                <option value="general">General Note</option>
                            </select>
                        </div>

                        <div class="form-row">
                            <label for="rawText">Raw text</label>
                            <textarea
                                id="rawText"
                                name="raw_text"
                                rows="7"
                                placeholder="Paste messy notes here... e.g. 'Spoke to Thabo, he will send the revised quote by Thursday. Someone still needs to check the hosting bill soon...'"
                                required
                            ></textarea>
                        </div>

                        <div class="form-actions">
                            <button type="submit" id="extractBtn" class="btn btn-primary">
                                <span class="btn-label">Extract Summary &amp; Actions</span>
                            </button>
                            <button type="button" id="clearBtn" class="btn btn-ghost">Clear</button>
                        </div>
                    </form>

                    <div id="extractFeedback" class="feedback hidden" role="status"></div>

                    <!-- Latest Extraction Result Preview -->
                    <div id="latestResult" class="latest-result hidden"></div>
                </section>

                <!-- Today's Top 3 Focus -->
                <section class="card focus-card">
                    <div class="card-header">
                        <div>
                            <h2>Today's Top 3 Focus</h2>
                            <p class="muted">Ranked by deadline urgency, priority, and clarity.</p>
                        </div>
                    </div>
                    <div id="topThreeList" class="focus-list">
                        <p class="empty-state">No open tasks yet. Capture a note above to generate your focus list.</p>
                    </div>
                </section>
            </div>

            <!-- RIGHT COLUMN: Triage Queue + Unified Action Items + Notes Archive -->
            <div class="col-right">
                <!-- Triage Queue (shown prominently whenever items lack an owner or due date) -->
                <section id="triageSection" class="card triage-card hidden">
                    <div class="card-header">
                        <div>
                            <h2>Needs Triage <span id="triageBadge" class="badge badge-warn">0</span></h2>
                            <p class="muted">The AI refused to guess missing owners or vague deadlines. Clarify them in one click.</p>
                        </div>
                    </div>
                    <div id="triageList" class="triage-list"></div>
                </section>

                <!-- Unified Organiser Panel -->
                <section class="card workspace-card">
                    <div class="workspace-header">
                        <div class="tabs" role="tablist">
                            <button class="tab active" data-tab="open" role="tab">Open Tasks</button>
                            <button class="tab" data-tab="done" role="tab">Completed</button>
                            <button class="tab" data-tab="notes" role="tab">Saved Notes (<span id="notesCount">0</span>)</button>
                        </div>

                        <div id="taskFilters" class="filters">
                            <input type="search" id="searchInput" placeholder="Search tasks, owners, tags...">
                            <select id="priorityFilter" aria-label="Filter by priority">
                                <option value="">All priorities</option>
                                <option value="high">High</option>
                                <option value="medium">Medium</option>
                                <option value="low">Low</option>
                            </select>
                        </div>
                    </div>

                    <div id="tasksPane">
                        <div id="taskList" class="task-list">
                            <p class="empty-state">No action items yet.</p>
                        </div>
                    </div>

                    <div id="notesPane" class="hidden">
                        <div id="notesList" class="notes-list">
                            <p class="empty-state">No notes saved yet.</p>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </main>

    <footer class="footer">
        <div class="container">
            <span>Clarity AI Organiser — Built with PHP 8.2, SQLite &amp; Google Gemini API</span>
        </div>
    </footer>

    <script src="assets/app.js"></script>
</body>
</html>
