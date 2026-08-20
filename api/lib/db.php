<?php
declare(strict_types=1);

// Lokale Dev-Überschreibung (nicht deployen)
$_cfg = dirname(__DIR__, 2) . '/config.local.php';
if (file_exists($_cfg)) require_once $_cfg;
unset($_cfg);

if (!defined('DB_PATH'))      define('DB_PATH',      dirname(__DIR__, 2) . '/db/werkstatt.db');
if (!defined('CONTENT_PATH')) define('CONTENT_PATH', dirname(__DIR__, 2) . '/content');
if (!defined('UPLOADS_PATH')) define('UPLOADS_PATH', dirname(__DIR__, 2) . '/uploads');

function get_db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;

    $dir = dirname(DB_PATH);
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // DELETE-Journal ist am kompatibelsten (NAS, SAN, Shared-Hosting)
    // busy_timeout: bis zu 8 Sek. warten statt sofort Error bei Lock
    $pdo->exec('
        PRAGMA journal_mode=DELETE;
        PRAGMA foreign_keys=ON;
        PRAGMA synchronous=NORMAL;
        PRAGMA busy_timeout=8000;
        PRAGMA temp_store=MEMORY;
    ');
    init_schema($pdo);
    return $pdo;
}

function init_schema(PDO $pdo): void {
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS classes (
            id                    INTEGER PRIMARY KEY AUTOINCREMENT,
            class_id              TEXT    NOT NULL UNIQUE,
            gemini_api_key        TEXT    NOT NULL DEFAULT '',
            teacher_name          TEXT    NOT NULL,
            teacher_password_hash TEXT    NOT NULL,
            created_at            TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE IF NOT EXISTS students (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            class_id          TEXT    NOT NULL REFERENCES classes(class_id),
            vorname           TEXT    NOT NULL,
            nachname          TEXT    NOT NULL,
            firmenname        TEXT    NOT NULL DEFAULT '',
            standort          TEXT    NOT NULL DEFAULT '',
            hauptmaschine_id  TEXT    NOT NULL DEFAULT '',
            brand_color_hex   TEXT    NOT NULL DEFAULT '#1e3a8a',
            logo_path         TEXT    NOT NULL DEFAULT '',
            mitarbeiter_count INTEGER NOT NULL DEFAULT 5,
            hourly_rate       INTEGER NOT NULL DEFAULT 120,
            setup_complete    INTEGER NOT NULL DEFAULT 0,
            created_at        TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE IF NOT EXISTS sessions (
            token      TEXT    PRIMARY KEY,
            student_id INTEGER NOT NULL REFERENCES students(id),
            created_at TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE IF NOT EXISTS threads (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id       INTEGER NOT NULL REFERENCES students(id),
            persona_id       TEXT    NOT NULL,
            posten_nr        INTEGER NOT NULL,
            subject          TEXT    NOT NULL,
            status           TEXT    NOT NULL DEFAULT 'open',
            created_at       TEXT    NOT NULL DEFAULT (datetime('now')),
            last_message_at  TEXT    NOT NULL DEFAULT (datetime('now')),
            sabine_satisfied INTEGER NOT NULL DEFAULT 0,
            -- Bei einer Weiterleitung: aus welchem Mailverlauf sie entstanden ist
            source_thread_id INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS messages (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id       INTEGER NOT NULL REFERENCES threads(id),
            sender          TEXT    NOT NULL,
            body            TEXT    NOT NULL,
            sent_at         TEXT    NOT NULL DEFAULT (datetime('now')),
            is_ai_generated INTEGER NOT NULL DEFAULT 0,
            escalation_note TEXT    NOT NULL DEFAULT '',
            -- Zustellzeitpunkt: Antworten treffen bewusst verzögert ein.
            -- Leer = sofort sichtbar (gilt auch für Altbestände).
            visible_at      TEXT    NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS pkr (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id       INTEGER NOT NULL UNIQUE REFERENCES students(id),
            eingaben         TEXT    NOT NULL DEFAULT '{}',
            stundensatz_db3  REAL    NOT NULL DEFAULT 0,
            stundensatz_voll REAL    NOT NULL DEFAULT 0,
            updated_at       TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE IF NOT EXISTS posten_status (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id INTEGER NOT NULL REFERENCES students(id),
            posten_nr  INTEGER NOT NULL,
            status     TEXT    NOT NULL DEFAULT 'started',
            started_at TEXT    NOT NULL DEFAULT (datetime('now')),
            UNIQUE(student_id, posten_nr)
        );
        -- Backend der Lehrperson: globale Einstellungen (u. a. Admin-Passwort-Hash)
        CREATE TABLE IF NOT EXISTS settings (
            key        TEXT PRIMARY KEY,
            value      TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
        -- Angemeldete Lehrpersonen im Backend
        CREATE TABLE IF NOT EXISTS admin_sessions (
            token      TEXT PRIMARY KEY,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
        -- Pro Klasse anpassbare Prompts/Starttexte der Posten.
        -- Fehlt ein Eintrag, gilt der Standard aus content/mailthreads.json.
        CREATE TABLE IF NOT EXISTS class_prompts (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            class_id   TEXT NOT NULL REFERENCES classes(class_id),
            thread_key TEXT NOT NULL,
            field      TEXT NOT NULL,
            value      TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE(class_id, thread_key, field)
        );
    SQL);

    // Bestehende Datenbanken nachziehen (CREATE TABLE IF NOT EXISTS ergänzt keine Spalten)
    ensure_column($pdo, 'messages', 'visible_at',       "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'threads',  'source_thread_id', 'INTEGER NOT NULL DEFAULT 0');
}

/** Ergänzt eine Spalte, falls sie in einer älteren Datenbank noch fehlt. */
function ensure_column(PDO $pdo, string $table, string $column, string $definition): void {
    foreach ($pdo->query("PRAGMA table_info({$table})") as $col) {
        if ($col['name'] === $column) return;
    }
    $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
}

// ── Einstellungen (key/value) ───────────────────────────────────────────────

function setting_get(PDO $pdo, string $key): string {
    $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
    $stmt->execute([$key]);
    return (string)($stmt->fetchColumn() ?: '');
}

function setting_set(PDO $pdo, string $key, string $value): void {
    $pdo->prepare(
        "INSERT INTO settings (key, value, updated_at) VALUES (?, ?, datetime('now'))
         ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at"
    )->execute([$key, $value]);
}

// ── Zustellverzögerung ──────────────────────────────────────────────────────

if (!defined('REPLY_DELAY_MIN_DEFAULT')) define('REPLY_DELAY_MIN_DEFAULT', 20);
if (!defined('REPLY_DELAY_MAX_DEFAULT')) define('REPLY_DELAY_MAX_DEFAULT', 60);

function reply_delay_range(PDO $pdo): array {
    $min = (int)(setting_get($pdo, 'reply_delay_min_seconds') ?: REPLY_DELAY_MIN_DEFAULT);
    $max = (int)(setting_get($pdo, 'reply_delay_max_seconds') ?: REPLY_DELAY_MAX_DEFAULT);
    if ($min < 0)    $min = 0;
    if ($max < $min) $max = $min;
    return [$min, $max];
}

/**
 * SQLite-Modifikator für den Zustellzeitpunkt einer Antwort, z. B. "+43 seconds".
 * Damit bleibt die Rechnung in der Zeitzone der Datenbank (UTC).
 */
function reply_delay_modifier(PDO $pdo): string {
    [$min, $max] = reply_delay_range($pdo);
    return '+' . random_int($min, $max) . ' seconds';
}
