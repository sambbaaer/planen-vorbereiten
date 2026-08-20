<?php
declare(strict_types=1);

require_once __DIR__ . '/actions.php';

// Gültigkeitsdauer einer Backend-Anmeldung
if (!defined('ADMIN_SESSION_HOURS')) define('ADMIN_SESSION_HOURS', 12);

// setting_get()/setting_set() stehen in db.php

// ── Admin-Authentifizierung ─────────────────────────────────────────────────

/** Passwort aus config.local.php hat Vorrang vor dem in der DB gesetzten. */
function admin_password_from_config(): string {
    return defined('ADMIN_PASSWORD') ? trim((string)ADMIN_PASSWORD) : '';
}

function admin_password_configured(PDO $pdo): bool {
    return admin_password_from_config() !== '' || setting_get($pdo, 'admin_password_hash') !== '';
}

function admin_verify_password(PDO $pdo, string $password): bool {
    $config_pw = admin_password_from_config();
    if ($config_pw !== '') return hash_equals($config_pw, $password);

    $hash = setting_get($pdo, 'admin_password_hash');
    return $hash !== '' && password_verify($password, $hash);
}

function admin_create_session(PDO $pdo): string {
    $pdo->prepare(
        "DELETE FROM admin_sessions WHERE created_at < datetime('now', '-" . ADMIN_SESSION_HOURS . " hours')"
    )->execute();

    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO admin_sessions (token, created_at) VALUES (?, datetime(\'now\'))')
        ->execute([$token]);
    return $token;
}

function auth_admin(PDO $pdo, array $data): void {
    $token = (string)($data['admin_token'] ?? '');
    if ($token === '') throw new InvalidArgumentException('Nicht angemeldet');

    $stmt = $pdo->prepare(
        "SELECT token FROM admin_sessions
         WHERE token = ? AND created_at >= datetime('now', '-" . ADMIN_SESSION_HOURS . " hours')"
    );
    $stmt->execute([$token]);
    if (!$stmt->fetchColumn()) {
        throw new InvalidArgumentException('Anmeldung abgelaufen – bitte neu anmelden');
    }
}

// ── Validierung ─────────────────────────────────────────────────────────────

/**
 * Klassen-ID wird auch als Ordnername für Logo-Uploads verwendet.
 * Deshalb bewusst eng: Buchstaben, Ziffern, Bindestrich, Unterstrich, Punkt.
 */
function validate_class_id(string $class_id): string {
    $class_id = trim($class_id);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,31}$/', $class_id)) {
        throw new InvalidArgumentException(
            'Ungültige Klassen-ID: 3–32 Zeichen, erlaubt sind Buchstaben, Ziffern, Punkt, Bindestrich und Unterstrich'
        );
    }
    return $class_id;
}

function validate_password(string $password, string $label = 'Passwort'): string {
    if (mb_strlen($password) < 8) {
        throw new InvalidArgumentException("{$label} muss mindestens 8 Zeichen lang sein");
    }
    return $password;
}

function require_existing_class(PDO $pdo, string $class_id): array {
    $stmt = $pdo->prepare('SELECT * FROM classes WHERE class_id = ?');
    $stmt->execute([$class_id]);
    $class = $stmt->fetch();
    if (!$class) throw new InvalidArgumentException('Klasse nicht gefunden');
    return $class;
}

// ── Backend-Status / Anmeldung ──────────────────────────────────────────────

function action_admin_status(PDO $pdo, array $data): array {
    return [
        'configured'     => admin_password_configured($pdo),
        'password_source' => admin_password_from_config() !== '' ? 'config' : 'db',
    ];
}

/** Einmalige Erstinstallation: Backend-Passwort setzen. */
function action_admin_setup(PDO $pdo, array $data): array {
    if (admin_password_configured($pdo)) {
        throw new InvalidArgumentException('Das Backend ist bereits eingerichtet – bitte anmelden');
    }
    require_fields($data, ['password']);
    $password = validate_password((string)$data['password'], 'Backend-Passwort');

    setting_set($pdo, 'admin_password_hash', password_hash($password, PASSWORD_DEFAULT));

    return ['success' => true, 'admin_token' => admin_create_session($pdo)];
}

function action_admin_login(PDO $pdo, array $data): array {
    require_fields($data, ['password']);
    if (!admin_password_configured($pdo)) {
        throw new InvalidArgumentException('Das Backend ist noch nicht eingerichtet');
    }
    if (!admin_verify_password($pdo, (string)$data['password'])) {
        usleep(400_000); // Bremse gegen Rateversuche
        throw new InvalidArgumentException('Falsches Passwort');
    }
    return ['success' => true, 'admin_token' => admin_create_session($pdo)];
}

function action_admin_logout(PDO $pdo, array $data): array {
    $token = (string)($data['admin_token'] ?? '');
    if ($token !== '') {
        $pdo->prepare('DELETE FROM admin_sessions WHERE token = ?')->execute([$token]);
    }
    return ['success' => true];
}

function action_admin_change_password(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    if (admin_password_from_config() !== '') {
        throw new InvalidArgumentException(
            'Das Backend-Passwort ist in config.local.php festgelegt und kann hier nicht geändert werden'
        );
    }
    require_fields($data, ['current_password', 'new_password']);
    if (!admin_verify_password($pdo, (string)$data['current_password'])) {
        usleep(400_000);
        throw new InvalidArgumentException('Aktuelles Passwort ist falsch');
    }
    $new = validate_password((string)$data['new_password'], 'Neues Passwort');
    setting_set($pdo, 'admin_password_hash', password_hash($new, PASSWORD_DEFAULT));

    // Alle anderen Anmeldungen beenden
    $pdo->prepare('DELETE FROM admin_sessions WHERE token != ?')->execute([$data['admin_token']]);

    return ['success' => true];
}

// ── Klassenverwaltung ───────────────────────────────────────────────────────

function action_admin_classes(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);

    $classes = $pdo->query(
        'SELECT class_id, teacher_name, created_at,
                CASE WHEN gemini_api_key = \'\' THEN 0 ELSE 1 END AS has_api_key
         FROM classes ORDER BY created_at DESC, class_id ASC'
    )->fetchAll();

    foreach ($classes as &$c) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM students WHERE class_id = ?');
        $stmt->execute([$c['class_id']]);
        $c['student_count'] = (int)$stmt->fetchColumn();

        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT thread_key) FROM class_prompts WHERE class_id = ?');
        $stmt->execute([$c['class_id']]);
        $c['customized_posten'] = (int)$stmt->fetchColumn();

        $c['has_api_key'] = (bool)$c['has_api_key'];
    }
    unset($c);

    return ['classes' => $classes];
}

function action_admin_create_class(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    require_fields($data, ['class_id', 'teacher_name', 'teacher_password']);

    $class_id = validate_class_id((string)$data['class_id']);
    validate_password((string)$data['teacher_password'], 'Lehrpersonen-Passwort');

    $stmt = $pdo->prepare('SELECT 1 FROM classes WHERE class_id = ?');
    $stmt->execute([$class_id]);
    if ($stmt->fetchColumn()) {
        throw new InvalidArgumentException("Die Klassen-ID «{$class_id}» existiert bereits");
    }

    $pdo->prepare(
        'INSERT INTO classes (class_id, gemini_api_key, teacher_name, teacher_password_hash)
         VALUES (?, ?, ?, ?)'
    )->execute([
        $class_id,
        trim((string)($data['gemini_api_key'] ?? '')),
        trim((string)$data['teacher_name']),
        password_hash((string)$data['teacher_password'], PASSWORD_DEFAULT),
    ]);

    return ['success' => true, 'class_id' => $class_id];
}

function action_admin_update_class(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    require_fields($data, ['class_id']);
    $class = require_existing_class($pdo, (string)$data['class_id']);

    $sets = [];
    $args = [];

    if (isset($data['teacher_name']) && trim((string)$data['teacher_name']) !== '') {
        $sets[] = 'teacher_name = ?';
        $args[] = trim((string)$data['teacher_name']);
    }
    // Leerer String = Key bewusst entfernen; Feld gar nicht gesendet = unverändert
    if (array_key_exists('gemini_api_key', $data)) {
        $sets[] = 'gemini_api_key = ?';
        $args[] = trim((string)$data['gemini_api_key']);
    }
    if (isset($data['teacher_password']) && $data['teacher_password'] !== '') {
        validate_password((string)$data['teacher_password'], 'Lehrpersonen-Passwort');
        $sets[] = 'teacher_password_hash = ?';
        $args[] = password_hash((string)$data['teacher_password'], PASSWORD_DEFAULT);
    }

    if (!$sets) throw new InvalidArgumentException('Keine Änderungen übermittelt');

    $args[] = $class['class_id'];
    $pdo->prepare('UPDATE classes SET ' . implode(', ', $sets) . ' WHERE class_id = ?')->execute($args);

    return ['success' => true];
}

/** Löscht eine Klasse inklusive aller Lernenden-Daten. Zur Sicherheit muss die ID bestätigt werden. */
function action_admin_delete_class(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    require_fields($data, ['class_id', 'confirm_class_id']);
    $class = require_existing_class($pdo, (string)$data['class_id']);

    if ((string)$data['confirm_class_id'] !== $class['class_id']) {
        throw new InvalidArgumentException('Bestätigung stimmt nicht mit der Klassen-ID überein');
    }

    $cid = $class['class_id'];
    $pdo->beginTransaction();
    try {
        // Kinder zuerst – foreign_keys ist aktiv
        $pdo->prepare(
            'DELETE FROM messages WHERE thread_id IN
                (SELECT t.id FROM threads t JOIN students s ON s.id = t.student_id WHERE s.class_id = ?)'
        )->execute([$cid]);
        $pdo->prepare(
            'DELETE FROM threads WHERE student_id IN (SELECT id FROM students WHERE class_id = ?)'
        )->execute([$cid]);
        $pdo->prepare(
            'DELETE FROM posten_status WHERE student_id IN (SELECT id FROM students WHERE class_id = ?)'
        )->execute([$cid]);
        $pdo->prepare(
            'DELETE FROM sessions WHERE student_id IN (SELECT id FROM students WHERE class_id = ?)'
        )->execute([$cid]);
        $pdo->prepare('DELETE FROM students WHERE class_id = ?')->execute([$cid]);
        $pdo->prepare('DELETE FROM class_prompts WHERE class_id = ?')->execute([$cid]);
        $pdo->prepare('DELETE FROM classes WHERE class_id = ?')->execute([$cid]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return ['success' => true, 'class_id' => $cid];
}

// ── Allgemeine Einstellungen ────────────────────────────────────────────────

function action_admin_settings(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    [$min, $max] = reply_delay_range($pdo);
    return [
        'reply_delay_min_seconds' => $min,
        'reply_delay_max_seconds' => $max,
    ];
}

function action_admin_save_settings(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);

    $min = (int)($data['reply_delay_min_seconds'] ?? REPLY_DELAY_MIN_DEFAULT);
    $max = (int)($data['reply_delay_max_seconds'] ?? REPLY_DELAY_MAX_DEFAULT);

    if ($min < 0 || $max < 0)   throw new InvalidArgumentException('Die Wartezeit darf nicht negativ sein');
    if ($max > 600)             throw new InvalidArgumentException('Die Wartezeit darf höchstens 600 Sekunden betragen');
    if ($max < $min)            throw new InvalidArgumentException('Die längste Wartezeit muss mindestens so gross sein wie die kürzeste');

    setting_set($pdo, 'reply_delay_min_seconds', (string)$min);
    setting_set($pdo, 'reply_delay_max_seconds', (string)$max);

    return ['success' => true, 'reply_delay_min_seconds' => $min, 'reply_delay_max_seconds' => $max];
}

// ── Prompts / Starttexte der Posten ─────────────────────────────────────────

/** Titel der Posten – identisch zur Übersicht im Lernenden-Frontend. */
function posten_titles(): array {
    return [
        1  => 'Firmengründung',
        2  => 'Organigramm',
        4  => 'Platzkostenrechnung',
        6  => 'Offerte',
        8  => 'Konkurrenzangebot',
        9  => 'Papierpreise',
        11 => 'Reklamation',
        12 => 'Maschinenangebote',
    ];
}

/**
 * Welche Felder einer Thread-Vorlage die Lehrperson bearbeiten darf.
 * Alles andere (Trigger, Personen-Zuordnung, Auswertungslogik) bleibt fix,
 * damit die Spiellogik nicht kaputtkonfiguriert werden kann.
 */
function admin_editable_fields(): array {
    return [
        'subject' => [
            'label' => 'Betreff der Startmail',
            'type'  => 'text',
            'help'  => 'Erscheint als Betreffzeile im Postfach der Lernenden.',
            'max'   => 300,
        ],
        'initial_body' => [
            'label' => 'Starttext der Mail',
            'type'  => 'textarea',
            'help'  => 'Die Aufgabenstellung, welche die Lernenden als Mail erhalten.',
            'max'   => 20000,
        ],
        'ui_hint' => [
            'label' => 'Hinweis für Lernende',
            'type'  => 'textarea',
            'help'  => 'Kurzer Hinweis, was in diesem Posten zu tun ist (bei selbst geschriebenen Mails).',
            'max'   => 2000,
        ],
        'system_prompt' => [
            'label' => 'KI-Prompt der Persona',
            'type'  => 'textarea',
            'help'  => 'Rolle und Verhalten der KI-Figur. Firmen- und Personendaten der Lernenden werden automatisch angehängt.',
            'max'   => 20000,
        ],
        'follow_up_system_prompt' => [
            'label' => 'KI-Prompt für Rückfragen',
            'type'  => 'textarea',
            'help'  => 'Gilt ab der zweiten Antwort, wenn die erste Antwort aus einer festen Liste stammt.',
            'max'   => 20000,
        ],
        'max_rounds' => [
            'label' => 'Maximale Antworten der KI',
            'type'  => 'number',
            'help'  => 'Danach wird der Mailverlauf automatisch geschlossen (0–10).',
            'min'   => 0,
            'max'   => 10,
        ],
    ];
}

/** JSON speichert Zeilenumbrüche als literal \n – zum Bearbeiten echte Umbrüche zeigen. */
function prompt_text_for_editing(string $text): string {
    return str_replace('\n', "\n", $text);
}

function persona_display_names(): array {
    try {
        $data = load_json('personas.json');
    } catch (Throwable $e) {
        return [];
    }
    $names = [];
    foreach ($data['personas'] as $p) {
        $names[$p['id']] = trim(($p['vorname'] ?? '') . ' ' . ($p['nachname'] ?? ''))
            . (isset($p['firma']) ? ', ' . $p['firma'] : '');
    }
    return $names;
}

function template_persona_label(array $tpl, array $names): string {
    if (isset($tpl['persona_id']))  return $names[$tpl['persona_id']] ?? $tpl['persona_id'];
    if (isset($tpl['persona_ids'])) {
        return implode(' / ', array_map(fn($id) => $names[$id] ?? $id, $tpl['persona_ids']));
    }
    if (isset($tpl['variants'])) {
        return implode(' / ', array_map(fn($v) => $names[$v['persona_id']] ?? $v['persona_id'], $tpl['variants']));
    }
    return '';
}

/**
 * Baut die Feldliste einer Vorlage: Standardwert aus JSON + aktuell gültiger Wert.
 * Varianten (Posten 12) erhalten Felder mit Pfad "variants.0.subject".
 */
function admin_prompt_fields(array $default_tpl, array $current_tpl, array $names): array {
    $editable = admin_editable_fields();
    $fields   = [];

    $uses_ki = !empty($default_tpl['ki_required']) || !empty($default_tpl['follow_up_ki_required']);

    foreach ($editable as $key => $meta) {
        if (!array_key_exists($key, $default_tpl)) continue;
        // Leere Starttexte gibt es bei selbst initiierten Posten – nicht anbieten
        if ($key === 'initial_body' && trim((string)$default_tpl[$key]) === '') continue;
        // Ohne KI-Antworten ist die Rundenzahl bedeutungslos
        if ($key === 'max_rounds' && !$uses_ki) continue;

        $fields[] = $meta + [
            'key'        => $key,
            'default'    => prompt_field_value($default_tpl[$key], $key),
            'value'      => prompt_field_value($current_tpl[$key] ?? $default_tpl[$key], $key),
            'group'      => '',
        ];
    }

    // Weiterleitung: das Postenwissen des Berufskollegen
    foreach ($default_tpl['posten_hinweise'] ?? [] as $nr => $text) {
        $titles = posten_titles();
        $fields[] = [
            'key'     => "posten_hinweise.{$nr}",
            'label'   => 'Posten ' . $nr . ($titles[(int)$nr] ?? '' ? ' – ' . $titles[(int)$nr] : ''),
            'type'    => 'textarea',
            'help'    => '',
            'max'     => 4000,
            'default' => prompt_text_for_editing((string)$text),
            'value'   => prompt_text_for_editing((string)($current_tpl['posten_hinweise'][$nr] ?? $text)),
            'group'   => 'Was der Berufskollege über die Posten weiss',
        ];
    }

    foreach ($default_tpl['variants'] ?? [] as $i => $variant) {
        $group = 'Variante: ' . ($names[$variant['persona_id']] ?? $variant['persona_id'])
            . ' (Hauptmaschine ' . ($variant['when_main_machine_family'] ?? '?') . ')';

        foreach (['subject', 'initial_body'] as $key) {
            if (!array_key_exists($key, $variant)) continue;
            $meta = $editable[$key];
            $fields[] = $meta + [
                'key'     => "variants.{$i}.{$key}",
                'default' => prompt_field_value($variant[$key], $key),
                'value'   => prompt_field_value($current_tpl['variants'][$i][$key] ?? $variant[$key], $key),
                'group'   => $group,
            ];
        }
    }

    return $fields;
}

function prompt_field_value(mixed $raw, string $key): string|int {
    $base = basename(str_replace('.', '/', $key)); // "variants.0.subject" → "subject"
    if ($base === 'max_rounds') return (int)$raw;
    return prompt_text_for_editing((string)$raw);
}

function action_admin_prompts(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    require_fields($data, ['class_id']);
    $class = require_existing_class($pdo, (string)$data['class_id']);

    $defaults = load_json('mailthreads.json')['threads'];
    $current  = load_mailthreads($pdo, $class['class_id'])['threads'];
    $names    = persona_display_names();
    $titles   = posten_titles();

    $stmt = $pdo->prepare('SELECT thread_key, field FROM class_prompts WHERE class_id = ?');
    $stmt->execute([$class['class_id']]);
    $overridden = [];
    foreach ($stmt->fetchAll() as $row) {
        $overridden[$row['thread_key']][$row['field']] = true;
    }

    $posten = [];
    foreach ($defaults as $thread_key => $tpl) {
        $fields = admin_prompt_fields($tpl, $current[$thread_key] ?? $tpl, $names);
        foreach ($fields as &$f) {
            $f['customized'] = isset($overridden[$thread_key][$f['key']]);
        }
        unset($f);

        $posten[] = [
            'thread_key'    => $thread_key,
            'posten_nr'     => (int)($tpl['posten_nr'] ?? 0),
            'posten_title'  => $tpl['titel'] ?? ($titles[(int)($tpl['posten_nr'] ?? 0)] ?? ''),
            'persona_label' => template_persona_label($tpl, $names),
            'trigger'       => $tpl['trigger'] ?? '',
            'ki_required'   => !empty($tpl['ki_required']) || !empty($tpl['follow_up_ki_required']),
            'customized'    => !empty($overridden[$thread_key]),
            'fields'        => $fields,
        ];
    }

    usort($posten, fn($a, $b) => [$a['posten_nr'], $a['thread_key']] <=> [$b['posten_nr'], $b['thread_key']]);

    return [
        'class_id'     => $class['class_id'],
        'posten'       => $posten,
        'placeholders' => [
            '{vorname}'    => 'Vorname der lernenden Person',
            '{nachname}'   => 'Nachname der lernenden Person',
            '{firmenname}' => 'Firmenname aus dem Setup',
            '{standort}'   => 'Standort der Firma',
        ],
    ];
}

function action_admin_save_prompts(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    require_fields($data, ['class_id', 'thread_key']);
    $class = require_existing_class($pdo, (string)$data['class_id']);

    $thread_key = (string)$data['thread_key'];
    $defaults   = load_json('mailthreads.json')['threads'];
    if (!isset($defaults[$thread_key])) throw new InvalidArgumentException('Unbekannter Posten');

    $fields = $data['fields'] ?? [];
    if (!is_array($fields) || !$fields) throw new InvalidArgumentException('Keine Felder übermittelt');

    $allowed = [];
    foreach (admin_prompt_fields($defaults[$thread_key], $defaults[$thread_key], persona_display_names()) as $f) {
        $allowed[$f['key']] = $f;
    }

    $saved = 0;
    $reset = 0;
    foreach ($fields as $key => $value) {
        if (!isset($allowed[$key])) throw new InvalidArgumentException("Feld nicht bearbeitbar: {$key}");
        $meta  = $allowed[$key];
        $value = normalize_prompt_value($value, $meta);

        // Entspricht der Wert wieder dem Standard, wird die Anpassung entfernt
        if ((string)$value === (string)$meta['default']) {
            $pdo->prepare('DELETE FROM class_prompts WHERE class_id=? AND thread_key=? AND field=?')
                ->execute([$class['class_id'], $thread_key, $key]);
            $reset++;
            continue;
        }

        $pdo->prepare(
            "INSERT INTO class_prompts (class_id, thread_key, field, value, updated_at)
             VALUES (?, ?, ?, ?, datetime('now'))
             ON CONFLICT(class_id, thread_key, field)
             DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at"
        )->execute([$class['class_id'], $thread_key, $key, (string)$value]);
        $saved++;
    }

    return ['success' => true, 'saved' => $saved, 'reset_to_default' => $reset];
}

function normalize_prompt_value(mixed $value, array $meta): string|int {
    if ($meta['type'] === 'number') {
        $n = (int)$value;
        if ($n < ($meta['min'] ?? 0) || $n > ($meta['max'] ?? 10)) {
            throw new InvalidArgumentException(
                "«{$meta['label']}» muss zwischen {$meta['min']} und {$meta['max']} liegen"
            );
        }
        return $n;
    }

    $text = trim(str_replace("\r\n", "\n", (string)$value));
    if ($text === '') throw new InvalidArgumentException("«{$meta['label']}» darf nicht leer sein");
    if (mb_strlen($text) > ($meta['max'] ?? 20000)) {
        throw new InvalidArgumentException("«{$meta['label']}» ist zu lang (max. {$meta['max']} Zeichen)");
    }
    return $text;
}

/** Setzt einen Posten – oder nur ein einzelnes Feld – auf den Standard aus mailthreads.json zurück. */
function action_admin_reset_prompts(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    require_fields($data, ['class_id', 'thread_key']);
    $class = require_existing_class($pdo, (string)$data['class_id']);

    if (isset($data['field']) && $data['field'] !== '') {
        $stmt = $pdo->prepare('DELETE FROM class_prompts WHERE class_id=? AND thread_key=? AND field=?');
        $stmt->execute([$class['class_id'], (string)$data['thread_key'], (string)$data['field']]);
    } else {
        $stmt = $pdo->prepare('DELETE FROM class_prompts WHERE class_id=? AND thread_key=?');
        $stmt->execute([$class['class_id'], (string)$data['thread_key']]);
    }

    return ['success' => true, 'removed' => $stmt->rowCount()];
}

/** Kopiert alle Anpassungen einer Klasse in eine andere – praktisch bei einer neuen Klasse. */
function action_admin_copy_prompts(PDO $pdo, array $data): array {
    auth_admin($pdo, $data);
    require_fields($data, ['from_class_id', 'to_class_id']);
    $from = require_existing_class($pdo, (string)$data['from_class_id']);
    $to   = require_existing_class($pdo, (string)$data['to_class_id']);

    if ($from['class_id'] === $to['class_id']) {
        throw new InvalidArgumentException('Quell- und Zielklasse sind identisch');
    }

    $stmt = $pdo->prepare('SELECT thread_key, field, value FROM class_prompts WHERE class_id = ?');
    $stmt->execute([$from['class_id']]);
    $rows = $stmt->fetchAll();

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM class_prompts WHERE class_id = ?')->execute([$to['class_id']]);
        $ins = $pdo->prepare(
            "INSERT INTO class_prompts (class_id, thread_key, field, value, updated_at)
             VALUES (?, ?, ?, ?, datetime('now'))"
        );
        foreach ($rows as $r) {
            $ins->execute([$to['class_id'], $r['thread_key'], $r['field'], $r['value']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return ['success' => true, 'copied' => count($rows)];
}
