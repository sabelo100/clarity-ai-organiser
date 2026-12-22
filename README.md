# Clarity — AI Note Organiser

**Live Demo:** [https://clarity-ai-organiser.onrender.com/](https://clarity-ai-organiser.onrender.com/) *(hosted on Render's free tier — may take ~30 seconds to wake up on first load)*

An AI-powered personal organiser built with **PHP 8.2, SQLite, Vanilla JavaScript, and the Google Gemini API** for The Innoverse Junior Developer mini project.

Paste in messy meeting notes, voice-note transcripts, or chaotic brain dumps and Clarity turns them into:
1. **A concise summary & key decisions**
2. **Structured action items** with resolved owners, due dates, priorities, and categories
3. **Today's Top 3 Focus** — a transparent, urgency-ranked list of what matters most right now
4. **A "Needs Triage" Queue** — when a note doesn't give a clear owner or uses a vague deadline (`"ASAP"`, `"sometime next week"`), the AI refuses to guess and sends the item to a 1-click triage queue for you to clarify.

---

## How to Run Locally (Works Immediately — No API Key Required!)

### Requirements
- **PHP 8.1+** with `pdo_sqlite`, `curl`, and `openssl` enabled (standard in XAMPP, Laragon, Homebrew PHP, or Linux `php-cli`).

### Quick Start (2 steps — Zero API Key Needed)
1. **Clone the repository**
   ```bash
   git clone https://github.com/sabelo100/clarity-ai-organiser.git
   cd clarity-ai-organiser
   ```
2. **Start the built-in PHP server**
   ```bash
   php -S localhost:8000 -t public public/router.php
   ```
   *(On Windows with XAMPP where `php` isn't on PATH: `C:\xampp\php\php.exe -S localhost:8000 -t public public/router.php`)*

Open **[http://localhost:8000](http://localhost:8000)** in your browser.
- The SQLite database (`data/organiser.sqlite`) is created automatically on first load.
- With no `.env` file, Clarity automatically runs in **Zero-Key Local Mode** (an offline PHP parser) so you can immediately test all 4 sample notes.

### Optional: Upgrade to Full LLM Mode (Gemini or Local Ollama)
Copy `.env.example` to `.env` (`.env` is gitignored so your key is never pushed to GitHub):
- **Google Gemini (free cloud tier):** Set `GEMINI_API_KEY=...` from [Google AI Studio](https://aistudio.google.com/apikey).
- **Ollama (100% free offline LLM, no API key):** Set `AI_PROVIDER=ollama` and `OLLAMA_MODEL=llama3.2` while [Ollama](https://ollama.com) is running locally.

### Run the Automated Tests (Offline)
```bash
php tests/run_tests.php
```

### Optional: Deploy a Free Live Link (Docker / Render)
A `Dockerfile` is included so the app can be deployed directly to Render, Railway, or Fly.io by connecting this GitHub repo and setting `GEMINI_API_KEY` in the platform's **Environment Variables** (never in the repository).

---

## Sample Notes Included

Four diverse test notes are included in [`samples/`](samples/) and can also be loaded in one click directly from the UI:
1. `samples/01-client-meeting.txt` — Messy client kickoff with relative dates (`"by Thursday"`, `"tomorrow"`), multiple owners, one unassigned item, and casual chitchat.
2. `samples/02-voice-note-transcript.txt` — Spoken voice-note transcript with filler words, implicit personal tasks (`"Me"`), and vague deadlines (`"ASAP"`, `"sometime next week"`).
3. `samples/03-study-sideproject-dump.txt` — Study & side-project brain dump mixing urgent deadlines, missing dates, and **already-completed items** that should *not* become open tasks.
4. `samples/04-fyi-no-tasks.txt` — Purely informational office-hours notice with **zero** action items (verifies the AI does not hallucinate fake tasks).

---

## Architecture & Decisions

| Decision | Why |
|---|---|
| **PHP 8.2 + SQLite (zero dependencies)** | Anyone reviewing the repo can run it with one `php -S` command — no Composer, no npm build step, and no MySQL dump required. SQLite via PDO still gives real relational integrity (`FOREIGN KEY ... ON DELETE CASCADE`) and parameterized queries. |
| **Structured JSON Schema (`responseSchema`)** | Asking an LLM to "reply in JSON" in plain text often breaks with markdown fences or missing fields. Using Gemini's native `responseMimeType: application/json` + `responseSchema` makes parsing reliable. |
| **Deterministic PHP Guardrails (`NoteProcessor::normalize`)** | LLMs handle messy language well, while PHP handles strict validation cleanly. Even if the model outputs `"TBD"` or `"Unassigned"` as an owner, or an invalid date like `2026-02-30`, PHP converts it to `null` and routes it to **Needs Triage**. |
| **Transparent Focus Scoring (`Repository::attachUrgency`)** | "Today's Top 3" is ranked with a clear formula (overdue > due today > upcoming + priority weight) rather than a black-box AI guess, so priorities update automatically every day as deadlines pass — without extra API calls. |
| **Security & Secret Hygiene** | `.env` and `data/*.sqlite` are gitignored; the Gemini API key is sent via the `x-goog-api-key` HTTP header (never in URLs), redacted from error messages, and protected by per-IP rate limiting, same-origin checks, CSP/security headers, path-traversal blocking, and HTML escaping. |

---

## How I Used AI to Build This

I used an AI coding assistant as a pair programmer to:
- Design the SQLite schema, REST API structure, and deterministic focus-scoring formula.
- Draft the Gemini `responseSchema` and system prompt rules for relative date resolution and triage detection.
- Build the responsive HTML/CSS/vanilla JS interface and offline PHP unit tests.
- Review security risks (secret exposure, XSS, CSRF, path traversal, and rate limiting).

---

## One Place the AI Got It Wrong (and How I Fixed It)

In the first version of `GeminiClient.php`, the AI passed the Gemini API key in the query string (`?key=...`) and used clean `/api/...` routes in `app.js`.
1. **Why that was a problem:** Passing an API key in a URL risks leaking it into cURL error messages, proxy logs, or server access logs — and clean `/api/...` routes break when someone opens the project through XAMPP Apache without URL rewrite rules.
2. **How I fixed it:** I moved the API key into the `x-goog-api-key` HTTP request header, added a regex redactor (`GeminiClient::redactSecrets()`) on all error paths, and switched frontend calls to `api.php?route=...` so the app runs identically under `php -S`, XAMPP Apache, and Docker.

---

## What Does Not Work Yet & What I Would Improve With More Time

- **No user authentication yet:** Currently designed as a single-user personal workspace (if deployed publicly, all visitors share the same SQLite database). With more time, I would add simple email/password login or per-session workspaces.
- **No "Ask My Notes" semantic search yet:** Filtering is currently keyword-based. Adding embeddings or a Gemini Q&A endpoint over saved notes would let you ask *"What did Sipho agree to last week?"* with citations.
- **No direct voice-to-text upload:** Currently expects pasted transcripts; integrating browser Speech-to-Text or audio file upload to Gemini's multimodal endpoint would make capturing voice notes effortless.
- **Automated live-API evaluation harness:** `tests/run_tests.php` tests all PHP guardrails and SQLite persistence offline, but running a nightly evaluation against the 4 sample notes with the live Gemini API would catch prompt regressions automatically.
