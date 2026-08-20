<?php
declare(strict_types=1);

require_once __DIR__ . '/gemini.php';

// ── Helpers ─────────────────────────────────────────────────────────────────

function require_fields(array $data, array $fields): void {
    foreach ($fields as $f) {
        if (!isset($data[$f]) || $data[$f] === '') {
            throw new InvalidArgumentException("Pflichtfeld fehlt: {$f}");
        }
    }
}

function auth_student(PDO $pdo, array $data): array {
    $token = $data['token'] ?? '';
    if (!$token) throw new InvalidArgumentException('Token fehlt');
    $stmt = $pdo->prepare(
        'SELECT s.* FROM sessions se JOIN students s ON s.id = se.student_id WHERE se.token = ?'
    );
    $stmt->execute([$token]);
    $student = $stmt->fetch();
    if (!$student) throw new InvalidArgumentException('Ungültiger Token – bitte neu einloggen');
    return $student;
}

function fill_placeholders(string $text, array $student): string {
    // JSON speichert Zeilenumbrüche als literal \n (zwei Zeichen) — in echte Newlines umwandeln
    $text = str_replace('\n', "\n", $text);
    $standort = $student['standort'] ?: 'Luzern';
    return strtr($text, [
        '{vorname}'      => $student['vorname'],
        '{nachname}'     => $student['nachname'],
        '{firmenname}'   => $student['firmenname'],
        '{standort}'     => $standort,
        '{standort_slug}' => strtolower(str_replace([' ', '.', ','], ['-', '', ''], $standort)),
    ]);
}

function load_json(string $filename): array {
    $path = CONTENT_PATH . '/' . $filename;
    if (!file_exists($path)) throw new RuntimeException("Datei nicht gefunden: {$filename}");
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Mail-Vorlagen einer Klasse: Standard aus content/mailthreads.json,
 * überschrieben mit den im Backend gesetzten Anpassungen der Lehrperson.
 */
function load_mailthreads(PDO $pdo, string $class_id): array {
    $data = load_json('mailthreads.json');

    $stmt = $pdo->prepare('SELECT thread_key, field, value FROM class_prompts WHERE class_id = ?');
    $stmt->execute([$class_id]);

    foreach ($stmt->fetchAll() as $row) {
        if (!isset($data['threads'][$row['thread_key']])) continue;
        apply_prompt_override($data['threads'][$row['thread_key']], $row['field'], $row['value']);
    }

    return $data;
}

/** Setzt einen Wert über einen Pfad wie "subject" oder "variants.0.initial_body". */
function apply_prompt_override(array &$template, string $field, string $value): void {
    $path   = explode('.', $field);
    $target = &$template;

    foreach ($path as $i => $segment) {
        $segment = ctype_digit($segment) ? (int)$segment : $segment;
        if ($i === count($path) - 1) {
            $target[$segment] = $segment === 'max_rounds' ? (int)$value : $value;
            return;
        }
        if (!isset($target[$segment]) || !is_array($target[$segment])) return; // unbekannter Pfad
        $target = &$target[$segment];
    }
}

// ── Login ────────────────────────────────────────────────────────────────────

/**
 * Vergleichsform eines Namens: ohne Rand-Leerzeichen, ohne doppelte Leerzeichen,
 * klein geschrieben. So führt «lea beispiel» nicht zu einem zweiten Datensatz.
 * mb_strtolower statt SQL – SQLites NOCASE kennt nur ASCII und würde Ä/ä trennen.
 */
function name_key(string $name): string {
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
}

function action_login(PDO $pdo, array $data): array {
    require_fields($data, ['class_id', 'vorname', 'nachname']);

    $vorname  = trim(preg_replace('/\s+/u', ' ', (string)$data['vorname']));
    $nachname = trim(preg_replace('/\s+/u', ' ', (string)$data['nachname']));
    if ($vorname === '' || $nachname === '') {
        throw new InvalidArgumentException('Bitte Vor- und Nachnamen eingeben');
    }

    // Klassen-ID ohne Rücksicht auf Gross-/Kleinschreibung suchen, danach aber
    // die gespeicherte Schreibweise verwenden (sie ist auch Ordnername für Logos)
    $stmt = $pdo->prepare('SELECT class_id FROM classes WHERE class_id = ? COLLATE NOCASE');
    $stmt->execute([trim((string)$data['class_id'])]);
    $class_id = $stmt->fetchColumn();
    if (!$class_id) throw new InvalidArgumentException('Klassen-ID nicht gefunden');

    // Bestehende Lernende über die Vergleichsform des Namens finden
    $stmt = $pdo->prepare('SELECT * FROM students WHERE class_id = ?');
    $stmt->execute([$class_id]);

    $student = null;
    foreach ($stmt->fetchAll() as $row) {
        if (name_key($row['vorname']) === name_key($vorname)
            && name_key($row['nachname']) === name_key($nachname)) {
            $student = $row;
            break;
        }
    }

    if (!$student) {
        $stmt = $pdo->prepare('INSERT INTO students (class_id, vorname, nachname) VALUES (?, ?, ?)');
        $stmt->execute([$class_id, $vorname, $nachname]);
        $student_id = (int)$pdo->lastInsertId();
    } else {
        $student_id = (int)$student['id'];
    }

    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO sessions (token, student_id) VALUES (?, ?)')->execute([$token, $student_id]);

    $stmt = $pdo->prepare('SELECT * FROM students WHERE id = ?');
    $stmt->execute([$student_id]);
    $s = $stmt->fetch();

    return [
        'success'        => true,
        'token'          => $token,
        'student_id'     => $student_id,
        'setup_complete' => (bool)$s['setup_complete'],
    ];
}

// ── Setup ────────────────────────────────────────────────────────────────────

function action_setup(PDO $pdo, array $data): array {
    $student = auth_student($pdo, $data);
    require_fields($data, ['firmenname', 'standort', 'hauptmaschine_id', 'brand_color_hex', 'mitarbeiter_count']);

    $pdo->prepare(
        'UPDATE students
         SET firmenname=?, standort=?, hauptmaschine_id=?, brand_color_hex=?,
             mitarbeiter_count=?, hourly_rate=?, setup_complete=1
         WHERE id=?'
    )->execute([
        $data['firmenname'],
        $data['standort'],
        $data['hauptmaschine_id'],
        $data['brand_color_hex'],
        (int)$data['mitarbeiter_count'],
        (int)($data['hourly_rate'] ?? 120),
        $student['id'],
    ]);

    $stmt = $pdo->prepare('SELECT * FROM students WHERE id = ?');
    $stmt->execute([$student['id']]);
    $updated = $stmt->fetch();

    // Begrüssungsmail nur einmal erstellen
    $stmt = $pdo->prepare('SELECT id FROM threads WHERE student_id=? AND posten_nr=1');
    $stmt->execute([$student['id']]);
    if (!$stmt->fetch()) {
        create_welcome_mail($pdo, $updated);
    }

    $pdo->prepare(
        'INSERT OR IGNORE INTO posten_status (student_id, posten_nr, status) VALUES (?, 1, "completed")'
    )->execute([$student['id']]);

    return ['success' => true];
}

function create_welcome_mail(PDO $pdo, array $student): void {
    $data    = load_mailthreads($pdo, $student['class_id']);
    $tpl     = $data['threads']['posten_1_begruessung'];
    $subject = fill_placeholders($tpl['subject'], $student);
    $body    = fill_placeholders($tpl['initial_body'], $student);

    $pdo->prepare(
        'INSERT INTO threads (student_id, persona_id, posten_nr, subject) VALUES (?, "heinz_mueller", 1, ?)'
    )->execute([$student['id'], $subject]);
    $tid = (int)$pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO messages (thread_id, sender, body, is_ai_generated) VALUES (?, "heinz_mueller", ?, 0)'
    )->execute([$tid, $body]);

    // Kein Reply nötig → Thread sofort schliessen
    $pdo->prepare('UPDATE threads SET status="closed" WHERE id=?')->execute([$tid]);
}

// ── Logo-Upload ──────────────────────────────────────────────────────────────

function action_upload_logo(PDO $pdo): array {
    $student = auth_student($pdo, ['token' => $_POST['token'] ?? '']);
    if (empty($_FILES['logo'])) throw new InvalidArgumentException('Keine Datei hochgeladen');

    $file    = $_FILES['logo'];
    $finfo   = new finfo(FILEINFO_MIME_TYPE);
    $mime    = $finfo->file($file['tmp_name']);
    $allowed = ['image/jpeg', 'image/png'];

    if (!in_array($mime, $allowed, true)) throw new InvalidArgumentException('Nur JPG/PNG erlaubt');
    if ($file['size'] > 1_048_576) throw new InvalidArgumentException('Datei zu gross (max. 1 MB)');

    $dir = UPLOADS_PATH . '/' . $student['class_id'] . '/' . $student['id'];
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $ext  = $mime === 'image/png' ? 'png' : 'jpg';
    $path = $dir . '/logo.' . $ext;

    if (!move_uploaded_file($file['tmp_name'], $path)) throw new RuntimeException('Upload fehlgeschlagen');

    $rel = 'uploads/' . $student['class_id'] . '/' . $student['id'] . '/logo.' . $ext;
    $pdo->prepare('UPDATE students SET logo_path=? WHERE id=?')->execute([$rel, $student['id']]);

    return ['success' => true, 'logo_path' => $rel];
}

// ── Mails laden ──────────────────────────────────────────────────────────────

function action_get_mails(PDO $pdo, array $data): array {
    $student = auth_student($pdo, $data);

    $stmt = $pdo->prepare(
        'SELECT * FROM threads WHERE student_id=? ORDER BY last_message_at DESC'
    );
    $stmt->execute([$student['id']]);
    $threads = $stmt->fetchAll();

    foreach ($threads as &$t) {
        $stmt = $pdo->prepare(
            "SELECT * FROM messages
             WHERE thread_id = ? AND (visible_at = '' OR visible_at <= datetime('now'))
             ORDER BY sent_at ASC"
        );
        $stmt->execute([$t['id']]);
        $t['messages']      = $stmt->fetchAll();
        $t['online_status'] = derive_thread_online_status($t);

        // Ist eine Antwort unterwegs, aber noch nicht zugestellt?
        $stmt = $pdo->prepare(
            "SELECT CAST(strftime('%s', MIN(visible_at)) - strftime('%s', 'now') AS INTEGER)
             FROM messages
             WHERE thread_id = ? AND visible_at <> '' AND visible_at > datetime('now')"
        );
        $stmt->execute([$t['id']]);
        $wartet = $stmt->fetchColumn();
        $t['pending_reply']   = $wartet !== null && $wartet !== false;
        $t['pending_seconds'] = $t['pending_reply'] ? max(1, (int)$wartet) : 0;
    }
    unset($t);

    $stmt = $pdo->prepare('SELECT * FROM posten_status WHERE student_id=?');
    $stmt->execute([$student['id']]);
    $posten_status = $stmt->fetchAll();

    return [
        'threads'          => $threads,
        'posten_status'    => $posten_status,
        'student'          => $student,
        'persona_statuses' => compute_persona_statuses($pdo, (int)$student['id']),
        'pkr'              => load_pkr($pdo, (int)$student['id']),
    ];
}

// ── Online-Status-Berechnung ─────────────────────────────────────────────────

/**
 * Berechnet den Online-Status eines einzelnen Threads:
 *   gruen  — abgeschlossen (Posten 11: nur wenn sabine_satisfied=1)
 *   gelb   — Gespräch läuft
 *   grau   — abgeschlossen ohne Erfolg (Posten 11 ungelöst)
 */
function derive_thread_online_status(array $thread): string {
    if ($thread['status'] === 'open') return 'gelb';
    // Geschlossener Thread – eine Weiterleitung gilt immer als erledigt
    if (!empty($thread['source_thread_id'])) return 'gruen';
    if ((int)$thread['posten_nr'] === 11) {
        return $thread['sabine_satisfied'] ? 'gruen' : 'grau';
    }
    return 'gruen';
}

/**
 * Gibt für jede Persona den besten Online-Status des Studenten zurück.
 * Priorität: gruen > gelb > grau
 */
function compute_persona_statuses(PDO $pdo, int $student_id): array {
    // Alle bekannten Personas mit Default grau
    $personas = load_json('personas.json');
    $statuses = [];
    foreach ($personas['personas'] as $p) {
        $statuses[$p['id']] = 'grau';
    }

    $stmt = $pdo->prepare(
        'SELECT persona_id, status, sabine_satisfied, posten_nr, source_thread_id
         FROM threads WHERE student_id=?'
    );
    $stmt->execute([$student_id]);
    $priority = ['gruen' => 2, 'gelb' => 1, 'grau' => 0];

    foreach ($stmt->fetchAll() as $t) {
        $pid = $t['persona_id'];
        if (!array_key_exists($pid, $statuses)) continue;
        $new = derive_thread_online_status($t);
        if (($priority[$new] ?? 0) > ($priority[$statuses[$pid]] ?? 0)) {
            $statuses[$pid] = $new;
        }
    }

    return $statuses;
}

// ── Mail senden ──────────────────────────────────────────────────────────────

function action_send_mail(PDO $pdo, array $data): array {
    $student = auth_student($pdo, $data);
    require_fields($data, ['body']);

    if (!empty($data['new_thread'])) {
        return send_mail_new_thread($pdo, $student, $data);
    }

    require_fields($data, ['thread_id']);
    $tid = (int)$data['thread_id'];

    $stmt = $pdo->prepare('SELECT * FROM threads WHERE id=? AND student_id=?');
    $stmt->execute([$tid, $student['id']]);
    $thread = $stmt->fetch();
    if (!$thread) throw new InvalidArgumentException('Thread nicht gefunden');
    if ($thread['status'] === 'closed') throw new InvalidArgumentException('Dieser Thread ist geschlossen');

    $pdo->prepare('INSERT INTO messages (thread_id, sender, body) VALUES (?, "student", ?)')->execute([$tid, $data['body']]);
    $pdo->prepare("UPDATE threads SET last_message_at=datetime('now') WHERE id=?")->execute([$tid]);

    $ai_error = '';
    try {
        maybe_generate_ai_response($pdo, $thread, $student);
    } catch (Throwable $e) {
        error_log('AI-Fehler Thread ' . $tid . ': ' . $e->getMessage());
        $ai_error = ai_error_message($e);
    }

    return ['success' => true, 'thread_id' => $tid, 'ai_error' => $ai_error];
}

function send_mail_new_thread(PDO $pdo, array $student, array $data): array {
    require_fields($data, ['persona_id', 'posten_nr', 'body']);
    $persona_id = $data['persona_id'];
    $posten_nr  = (int)$data['posten_nr'];
    $subject    = $data['subject'] ?? 'Anfrage';

    $pdo->prepare(
        'INSERT OR IGNORE INTO posten_status (student_id, posten_nr) VALUES (?, ?)'
    )->execute([$student['id'], $posten_nr]);

    $pdo->prepare(
        'INSERT INTO threads (student_id, persona_id, posten_nr, subject) VALUES (?, ?, ?, ?)'
    )->execute([$student['id'], $persona_id, $posten_nr, $subject]);
    $tid = (int)$pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO messages (thread_id, sender, body) VALUES (?, "student", ?)'
    )->execute([$tid, $data['body']]);

    // Posten 4 + 9: statische Erstantwort (kein KI-Call)
    $ai_error = '';
    $reply    = generate_static_response($persona_id, $posten_nr, $student);
    if ($reply) {
        $delay = reply_delay_modifier($pdo);
        $pdo->prepare(
            "INSERT INTO messages (thread_id, sender, body, is_ai_generated, visible_at)
             VALUES (?, ?, ?, 0, datetime('now', ?))"
        )->execute([$tid, $persona_id, $reply, $delay]);
        $pdo->prepare("UPDATE threads SET last_message_at=datetime('now', ?) WHERE id=?")
            ->execute([$delay, $tid]);
    } else {
        // Kein statischer Reply → KI-Antwort versuchen (sollte nicht für P4/P9 eintreten)
        $stmt = $pdo->prepare('SELECT * FROM threads WHERE id=?');
        $stmt->execute([$tid]);
        $thread = $stmt->fetch();
        try {
            maybe_generate_ai_response($pdo, $thread, $student);
        } catch (Throwable $e) {
            error_log('AI-Fehler neuer Thread ' . $tid . ': ' . $e->getMessage());
            $ai_error = ai_error_message($e);
        }
    }

    return ['success' => true, 'thread_id' => $tid, 'ai_error' => $ai_error];
}

// ── KI-Antwort generieren ────────────────────────────────────────────────────

function maybe_generate_ai_response(PDO $pdo, array $thread, array $student): void {
    // Thread-Template finden (inkl. Anpassungen der Lehrperson)
    $data = load_mailthreads($pdo, $student['class_id']);
    $tpl  = find_thread_template($data['threads'], (int)$thread['posten_nr'], $thread['persona_id']);
    if (!$tpl) return;

    // Anzahl bisheriger Persona-Nachrichten (inkl. Startnachricht)
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE thread_id=? AND sender != "student"');
    $stmt->execute([$thread['id']]);
    $persona_msg_count = (int)$stmt->fetchColumn();

    // Anzahl bisheriger KI-Antworten
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE thread_id=? AND is_ai_generated=1');
    $stmt->execute([$thread['id']]);
    $ai_count = (int)$stmt->fetchColumn();

    // Welcher Prompt? Direkt-KI oder Follow-up-KI?
    $system_prompt = '';
    $max_rounds    = (int)($tpl['max_rounds'] ?? 4);

    if (!empty($tpl['ki_required'])) {
        $system_prompt = $tpl['system_prompt'] ?? '';
        if ($ai_count >= $max_rounds) {
            $pdo->prepare('UPDATE threads SET status="closed" WHERE id=?')->execute([$thread['id']]);
            return;
        }
    } elseif (!empty($tpl['follow_up_ki_required']) && $persona_msg_count >= 1) {
        $system_prompt = $tpl['follow_up_system_prompt'] ?? '';
        if ($persona_msg_count >= $max_rounds) {
            $pdo->prepare('UPDATE threads SET status="closed" WHERE id=?')->execute([$thread['id']]);
            return;
        }
    }

    if (!$system_prompt) return;

    // Ab hier ist eine KI-Antwort fällig – jetzt muss ein Key vorhanden sein
    $stmt = $pdo->prepare('SELECT gemini_api_key FROM classes WHERE class_id=?');
    $stmt->execute([$student['class_id']]);
    $api_key = $stmt->fetchColumn();
    if (!$api_key) throw new RuntimeException('NO_API_KEY');

    // Gesprächs-History aufbauen
    $history = build_history($pdo, (int)$thread['id']);

    // System-Prompt mit Studentenkontext anreichern
    $full_prompt = build_system_prompt($system_prompt, $student);

    // Die postenspezifische Sonderlogik gehört zu den Posten selbst – ein
    // weitergeleiteter Verlauf mit dem Berufskollegen erbt sie nicht
    $ist_weiterleitung = !empty($tpl['gilt_fuer_alle_posten']);

    // Weiterleitung: Martin Kipfer braucht den fachlichen Hintergrund des Postens,
    // aus dem heraus weitergeleitet wurde
    if (!empty($tpl['posten_hinweise'])) {
        $hinweis = $tpl['posten_hinweise'][(int)$thread['posten_nr']] ?? '';
        if ($hinweis) {
            $full_prompt .= "\n\n[WORUM ES IN DIESEM POSTEN GEHT]\n" . $hinweis;
        }
    }

    // Posten 6: Offerten-Analyse anhängen
    if (!$ist_weiterleitung && (int)$thread['posten_nr'] === 6) {
        $last_msg = get_last_student_message($pdo, (int)$thread['id']);
        $full_prompt .= "\n\n" . parse_offer($last_msg, $tpl['evaluation_logic'] ?? []);
    }

    // Runden-Kontext in Prompt einbetten (hilft KI beim Zählen)
    $rounds_left  = $max_rounds - $ai_count - 1;
    $round_notice = "\n\n[SYSTEM GESPRÄCHSSTATUS: Antwort " . ($ai_count + 1) . " von maximal " . $max_rounds . "]";

    if ($rounds_left === 0) {
        $round_notice .= $ist_weiterleitung
            ? "\n[SYSTEM: Letzte Antwortmöglichkeit – fasse zum Schluss in einem Satz zusammen, was als Nächstes zu tun ist.]"
            : "\n[SYSTEM: Letzte Antwortmöglichkeit – beende den Thread mit einer klaren Entscheidung.]";
    }

    // Posten 11: ab Runde 2 explizit auf Zufriedenheits-Tag hinweisen
    if (!$ist_weiterleitung && (int)$thread['posten_nr'] === 11 && $ai_count >= 1) {
        $round_notice .= "\n[SYSTEM: Falls die Druckerei in dieser oder einer früheren Antwort alle drei Punkte "
            . "(RGB/CMYK-Unterschied, Pantone vs. CMYK-Skala, Papiereinfluss) vollständig und verständlich erklärt hat, "
            . "MUSS [STATUS:ZUFRIEDEN] jetzt in die Antwort eingefügt werden.]";
    }

    $full_prompt .= $round_notice;

    // Gemini aufrufen
    $response_text = call_gemini($api_key, $full_prompt, $history);

    // Posten 11: [STATUS:ZUFRIEDEN]-Tag verarbeiten
    $satisfied = false;
    if (!$ist_weiterleitung && (int)$thread['posten_nr'] === 11
        && preg_match('/\[STATUS:ZUFRIEDEN\]/i', $response_text)) {
        $satisfied     = true;
        $response_text = trim(preg_replace('/\[STATUS:ZUFRIEDEN\]/i', '', $response_text));
        $pdo->prepare('UPDATE threads SET sabine_satisfied=1 WHERE id=?')->execute([$thread['id']]);
    }

    // Antwort speichern – sie trifft bewusst erst nach kurzer Zeit ein
    $delay = reply_delay_modifier($pdo);
    $pdo->prepare(
        "INSERT INTO messages (thread_id, sender, body, is_ai_generated, visible_at)
         VALUES (?, ?, ?, 1, datetime('now', ?))"
    )->execute([$thread['id'], $thread['persona_id'], $response_text, $delay]);
    $pdo->prepare("UPDATE threads SET last_message_at=datetime('now', ?) WHERE id=?")
        ->execute([$delay, $thread['id']]);

    // Thread schliessen wenn fertig
    $is_last_round = ($rounds_left <= 0);
    if ($satisfied || $is_last_round) {
        $pdo->prepare('UPDATE threads SET status="closed" WHERE id=?')->execute([$thread['id']]);
    }
}

/**
 * Übersetzt einen KI-Fehler in einen Satz, der den Lernenden weiterhilft.
 * Die technischen Details stehen im Server-Log, nicht im Postfach.
 */
function ai_error_message(Throwable $e): string {
    if ($e->getMessage() === 'NO_API_KEY') {
        return 'Für diese Klasse ist kein KI-Zugang hinterlegt – bitte melden Sie sich bei Ihrer Lehrperson. '
             . 'Ihre Mail wurde gespeichert.';
    }
    return 'Die Antwort konnte gerade nicht erzeugt werden. Ihre Mail wurde gespeichert – '
         . 'versuchen Sie es in einem Moment nochmals oder melden Sie sich bei Ihrer Lehrperson.';
}

function find_thread_template(array $templates, int $posten_nr, string $persona_id): ?array {
    // Vorlagen ohne festen Posten (Weiterleitung) gelten für jeden Mailverlauf
    foreach ($templates as $tpl) {
        if (!empty($tpl['gilt_fuer_alle_posten']) && ($tpl['persona_id'] ?? '') === $persona_id) {
            return $tpl;
        }
    }
    foreach ($templates as $tpl) {
        if (($tpl['posten_nr'] ?? 0) !== $posten_nr) continue;
        if (isset($tpl['persona_id']) && $tpl['persona_id'] === $persona_id) return $tpl;
        if (isset($tpl['persona_ids']) && in_array($persona_id, $tpl['persona_ids'], true)) return $tpl;
        if (isset($tpl['variants'])) {
            foreach ($tpl['variants'] as $v) {
                if ($v['persona_id'] === $persona_id) return $tpl;
            }
        }
    }
    return null;
}

function build_history(PDO $pdo, int $thread_id): array {
    $stmt = $pdo->prepare('SELECT sender, body FROM messages WHERE thread_id=? ORDER BY sent_at ASC');
    $stmt->execute([$thread_id]);
    return array_map(fn($m) => [
        'role' => $m['sender'] === 'student' ? 'user' : 'model',
        'text' => $m['body'],
    ], $stmt->fetchAll());
}

function get_last_student_message(PDO $pdo, int $thread_id): string {
    $stmt = $pdo->prepare(
        'SELECT body FROM messages WHERE thread_id=? AND sender="student" ORDER BY sent_at DESC LIMIT 1'
    );
    $stmt->execute([$thread_id]);
    return $stmt->fetchColumn() ?: '';
}

function build_system_prompt(string $base_prompt, array $student): string {
    // Wie bei den Mailtexten speichert JSON Zeilenumbrüche als literal \n
    $base_prompt = str_replace('\n', "\n", $base_prompt);

    $machine_modell = '';
    if ($student['hauptmaschine_id']) {
        try {
            $machines = load_json('maschinen.json');
            foreach ($machines['maschinen'] as $m) {
                if ($m['id'] === $student['hauptmaschine_id']) {
                    $machine_modell = $m['modell'];
                    break;
                }
            }
        } catch (Exception $e) { /* ignore */ }
    }

    $context  = "\n\n[KONTEXT EMPFÄNGER]\n";
    $context .= "Name: {$student['vorname']} {$student['nachname']}\n";
    $context .= "Firma: {$student['firmenname']}\n";
    $context .= "Standort: {$student['standort']}\n";
    if ($machine_modell) $context .= "Hauptmaschine: {$machine_modell}\n";
    $context .= "\nWichtig: Sprich die Firma immer mit dem korrekten Namen an. Schreibe ausschliesslich Schweizer Hochdeutsch (kein ß, stattdessen ss).";

    return $base_prompt . $context;
}

function parse_offer(string $text, array $eval_logic): string {
    $lines = [];

    // Preis extrahieren (CHF 1'500, CHF 1500, Fr. 1500, 1500 CHF)
    // Tausendertrennung mit geradem Apostroph (1'800) und mit typografischem (1’800),
    // den Textverarbeitungen automatisch einsetzen
    $price = null;
    if (preg_match('/(?:CHF|Fr\.?)\s*([\d\'’.,]+)|(\b[\d\'’.,]+)\s*(?:CHF|Fr\.?)/u', $text, $m)) {
        $raw   = $m[1] ?: $m[2];
        $price = (float)str_replace(["\u{2019}", "'", "'", ' '], ['', '', '', ''], str_replace(',', '.', $raw));
    }

    if ($price !== null) {
        $lines[] = "Erkannter Netto-Preis: CHF " . number_format($price, 2, '.', "'");
        $thresholds = $eval_logic['warning_thresholds_chf'] ?? ['too_low' => 1200, 'too_high' => 2800];
        $range      = $eval_logic['expected_price_range_chf'] ?? [1400, 2600];
        if ($price < $thresholds['too_low']) {
            $lines[] = "Preis-Signal: TIEF (unter CHF {$thresholds['too_low']}) → Qualitäts- oder Vollständigkeitszweifel angebracht";
        } elseif ($price > $thresholds['too_high']) {
            $lines[] = "Preis-Signal: HOCH (über CHF {$thresholds['too_high']}) → Nachverhandlung oder weitere Offerten einholen";
        } else {
            $lines[] = "Preis-Signal: IM RAHMEN (CHF {$range[0]}–{$range[1]})";
        }
    } else {
        $lines[] = "Netto-Preis: nicht gefunden → nach konkretem Preis fragen";
    }

    // MwSt
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*%\s*(?:MwSt|MWST|Mehrwertsteuer)/ui', $text, $m)) {
        $lines[] = "MwSt-Satz: {$m[1]}% angegeben";
    } elseif (stripos($text, 'mwst') !== false || stripos($text, 'mehrwertsteuer') !== false) {
        $lines[] = "MwSt: erwähnt, Satz fehlt";
    } else {
        $lines[] = "MwSt-Satz: nicht angegeben";
    }

    // Lieferzeit
    if (preg_match('/(\d+)\s*(?:Werk|Arbeits|Kalender)?tage?/ui', $text, $m)) {
        $lines[] = "Lieferzeit: {$m[1]} Tage angegeben";
    } else {
        $lines[] = "Lieferzeit: nicht angegeben";
    }

    // Lieferadresse
    $addr = stripos($text, 'Pro Senectute') !== false || stripos($text, 'Bundesplatz') !== false;
    $lines[] = $addr ? "Lieferadresse: bestätigt" : "Lieferadresse: nicht bestätigt";

    return "<offer_analysis>\n" . implode("\n", $lines) . "\n</offer_analysis>";
}

function generate_static_response(string $persona_id, int $posten_nr, array $student): ?string {
    if ($posten_nr === 4) {
        $data = load_json('maschinen.json');
        foreach ($data['maschinen'] as $m) {
            if ($m['id'] === $student['hauptmaschine_id'] && $m['vertreter_id'] === $persona_id) {
                return fill_placeholders($m['antwort_text'], $student);
            }
        }
    }

    if ($posten_nr === 9) {
        $data  = load_json('papierpreise.json');
        $table = '';
        foreach ($data['preise_2026'] as $p) {
            $table .= "  - {$p['sorte']} {$p['grammatur']}, {$p['format']}: CHF {$p['preis_pro_100kg_chf']} / 100 kg\n";
        }
        $body = fill_placeholders($data['antwort_text'], $student);
        return str_replace('[Tabelle wird vom System generiert]', "\n" . $table, $body);
    }

    return null;
}

// ── Weiterleiten an den Berufskollegen ───────────────────────────────────────

/**
 * Leitet einen Mailverlauf an Martin Kipfer weiter. Es entsteht ein eigener
 * Mailverlauf mit zitiertem Original – der ursprüngliche Thread bleibt unberührt,
 * insbesondere seine Antwortrunden.
 */
function action_escalate(PDO $pdo, array $data): array {
    $student = auth_student($pdo, $data);
    require_fields($data, ['thread_id', 'note']);

    $stmt = $pdo->prepare('SELECT * FROM threads WHERE id=? AND student_id=?');
    $stmt->execute([(int)$data['thread_id'], $student['id']]);
    $original = $stmt->fetch();
    if (!$original) throw new InvalidArgumentException('Mailverlauf nicht gefunden');

    $templates = load_mailthreads($pdo, $student['class_id'])['threads'];
    $tpl = null;
    foreach ($templates as $t) {
        if (($t['trigger'] ?? '') === 'manual-escalation') { $tpl = $t; break; }
    }
    if (!$tpl) throw new RuntimeException('Keine Vorlage für die Weiterleitung hinterlegt');

    $note    = trim((string)$data['note']);
    $subject = ($tpl['subject_prefix'] ?? 'WG: ') . $original['subject'];

    // Bereits weitergeleitet? Dann denselben Verlauf weiterverwenden
    $stmt = $pdo->prepare('SELECT id FROM threads WHERE student_id=? AND source_thread_id=?');
    $stmt->execute([$student['id'], $original['id']]);
    $tid = (int)($stmt->fetchColumn() ?: 0);

    if (!$tid) {
        $pdo->prepare(
            'INSERT INTO threads (student_id, persona_id, posten_nr, subject, source_thread_id)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $student['id'], $tpl['persona_id'], (int)$original['posten_nr'], $subject, $original['id'],
        ]);
        $tid  = (int)$pdo->lastInsertId();
        $body = $note . "\n\n--- Weitergeleitete Nachricht ---\n" . quote_thread($pdo, (int)$original['id']);
    } else {
        // Folgefrage im bestehenden Weiterleitungs-Verlauf
        $body = $note;
    }

    $pdo->prepare(
        'INSERT INTO messages (thread_id, sender, body, escalation_note) VALUES (?, "student", ?, ?)'
    )->execute([$tid, $body, 'aus «' . $original['subject'] . '»']);
    $pdo->prepare("UPDATE threads SET last_message_at=datetime('now'), status='open' WHERE id=?")->execute([$tid]);

    $stmt = $pdo->prepare('SELECT * FROM threads WHERE id=?');
    $stmt->execute([$tid]);
    $thread = $stmt->fetch();

    $ai_error = '';
    try {
        maybe_generate_ai_response($pdo, $thread, $student);
    } catch (Throwable $e) {
        error_log('AI-Fehler Weiterleitung ' . $tid . ': ' . $e->getMessage());
        $ai_error = ai_error_message($e);
    }

    return ['success' => true, 'thread_id' => $tid, 'ai_error' => $ai_error];
}

/** Bereitet den bisherigen Verlauf als zitierten Mailtext auf. */
function quote_thread(PDO $pdo, int $thread_id): string {
    $stmt = $pdo->prepare(
        "SELECT sender, body, sent_at FROM messages
         WHERE thread_id = ? AND (visible_at = '' OR visible_at <= datetime('now'))
         ORDER BY sent_at ASC"
    );
    $stmt->execute([$thread_id]);

    $teile = [];
    foreach ($stmt->fetchAll() as $m) {
        $von     = $m['sender'] === 'student' ? 'Ich' : persona_name($m['sender']);
        $teile[] = "Von: {$von} ({$m['sent_at']})\n" . trim($m['body']);
    }
    return implode("\n\n", $teile);
}

function persona_name(string $persona_id): string {
    try {
        foreach (load_json('personas.json')['personas'] as $p) {
            if ($p['id'] === $persona_id) {
                return trim(($p['vorname'] ?? '') . ' ' . ($p['nachname'] ?? ''));
            }
        }
    } catch (Throwable $e) { /* Fallback unten */ }
    return $persona_id;
}

// ── Platzkostenrechnung ──────────────────────────────────────────────────────

/**
 * Liefert den gespeicherten PKR-Datensatz oder null.
 * eingaben wird als Objekt zurückgegeben, damit der Browser nicht doppelt parsen muss.
 */
function load_pkr(PDO $pdo, int $student_id): ?array {
    $stmt = $pdo->prepare('SELECT * FROM pkr WHERE student_id=?');
    $stmt->execute([$student_id]);
    $row = $stmt->fetch();
    if (!$row) return null;

    $row['eingaben'] = json_decode($row['eingaben'], true) ?: [];
    return $row;
}

function action_save_pkr(PDO $pdo, array $data): array {
    $student = auth_student($pdo, $data);

    if (!isset($data['eingaben']) || !is_array($data['eingaben'])) {
        throw new InvalidArgumentException('Pflichtfeld fehlt: eingaben');
    }
    $eingaben = json_encode($data['eingaben'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $db3      = round((float)($data['stundensatz_db3']  ?? 0), 2);
    $voll     = round((float)($data['stundensatz_voll'] ?? 0), 2);

    // Kein ON CONFLICT: läuft so auch auf älteren SQLite-Versionen im Shared-Hosting.
    $stmt = $pdo->prepare('SELECT id FROM pkr WHERE student_id=?');
    $stmt->execute([$student['id']]);

    if ($stmt->fetch()) {
        $pdo->prepare(
            'UPDATE pkr SET eingaben=?, stundensatz_db3=?, stundensatz_voll=?,
                            updated_at=datetime(\'now\')
             WHERE student_id=?'
        )->execute([$eingaben, $db3, $voll, $student['id']]);
    } else {
        $pdo->prepare(
            'INSERT INTO pkr (student_id, eingaben, stundensatz_db3, stundensatz_voll)
             VALUES (?, ?, ?, ?)'
        )->execute([$student['id'], $eingaben, $db3, $voll]);
    }

    return ['success' => true, 'pkr' => load_pkr($pdo, (int)$student['id'])];
}

// ── Posten starten ───────────────────────────────────────────────────────────

function action_start_posten(PDO $pdo, array $data): array {
    $student   = auth_student($pdo, $data);
    require_fields($data, ['posten_nr']);
    $posten_nr = (int)$data['posten_nr'];

    $stmt = $pdo->prepare('SELECT id FROM posten_status WHERE student_id=? AND posten_nr=?');
    $stmt->execute([$student['id'], $posten_nr]);
    if ($stmt->fetch()) throw new InvalidArgumentException("Posten {$posten_nr} ist bereits gestartet");

    $pdo->prepare(
        'INSERT INTO posten_status (student_id, posten_nr) VALUES (?, ?)'
    )->execute([$student['id'], $posten_nr]);

    $threads = create_auto_threads($pdo, $student, $posten_nr);
    return ['success' => true, 'threads_created' => count($threads), 'threads' => $threads];
}

function create_auto_threads(PDO $pdo, array $student, int $posten_nr): array {
    $data    = load_mailthreads($pdo, $student['class_id']);
    $created = [];
    foreach ($data['threads'] as $tpl) {
        if (($tpl['posten_nr'] ?? 0) !== $posten_nr) continue;
        if (($tpl['trigger'] ?? '') !== 'auto-on-posten-start') continue;

        $r = isset($tpl['variants'])
            ? create_variant_thread($pdo, $student, $posten_nr, $tpl)
            : create_simple_thread($pdo, $student, $posten_nr, $tpl);

        if ($r) $created[] = $r;
    }
    return $created;
}

function create_simple_thread(PDO $pdo, array $student, int $posten_nr, array $tpl): array {
    $subject = fill_placeholders($tpl['subject'], $student);
    $body    = fill_placeholders($tpl['initial_body'], $student);
    $pid     = $tpl['persona_id'];

    $pdo->prepare(
        'INSERT INTO threads (student_id, persona_id, posten_nr, subject) VALUES (?, ?, ?, ?)'
    )->execute([$student['id'], $pid, $posten_nr, $subject]);
    $tid = (int)$pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO messages (thread_id, sender, body, is_ai_generated) VALUES (?, ?, ?, 0)'
    )->execute([$tid, $pid, $body]);

    return ['thread_id' => $tid, 'persona_id' => $pid, 'subject' => $subject];
}

function create_variant_thread(PDO $pdo, array $student, int $posten_nr, array $tpl): ?array {
    $machines = load_json('maschinen.json');
    $family   = 'bogenoffset';
    foreach ($machines['maschinen'] as $m) {
        if ($m['id'] === $student['hauptmaschine_id']) {
            $family = $m['maschinenfamilie'];
            break;
        }
    }

    foreach ($tpl['variants'] as $v) {
        if ($v['when_main_machine_family'] !== $family) continue;
        $subject = fill_placeholders($v['subject'], $student);
        $body    = fill_placeholders($v['initial_body'], $student);
        $pid     = $v['persona_id'];

        $pdo->prepare(
            'INSERT INTO threads (student_id, persona_id, posten_nr, subject) VALUES (?, ?, ?, ?)'
        )->execute([$student['id'], $pid, $posten_nr, $subject]);
        $tid = (int)$pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO messages (thread_id, sender, body, is_ai_generated) VALUES (?, ?, ?, 0)'
        )->execute([$tid, $pid, $body]);

        return ['thread_id' => $tid, 'persona_id' => $pid, 'subject' => $subject];
    }
    return null;
}

// ── Lehrersicht ──────────────────────────────────────────────────────────────

function action_teacher_view(PDO $pdo, array $data): array {
    require_fields($data, ['class_id', 'teacher_password']);

    $stmt = $pdo->prepare('SELECT * FROM classes WHERE class_id=?');
    $stmt->execute([$data['class_id']]);
    $class = $stmt->fetch();
    if (!$class) throw new InvalidArgumentException('Klasse nicht gefunden');
    if (!password_verify($data['teacher_password'], $class['teacher_password_hash'])) {
        throw new InvalidArgumentException('Falsches Passwort');
    }

    // API-Key nicht an den Browser senden
    unset($class['teacher_password_hash'], $class['gemini_api_key']);

    $stmt = $pdo->prepare(
        'SELECT id, vorname, nachname, firmenname, standort, hauptmaschine_id,
                brand_color_hex, logo_path, mitarbeiter_count, hourly_rate,
                setup_complete, created_at
         FROM students WHERE class_id=?'
    );
    $stmt->execute([$data['class_id']]);
    $students = $stmt->fetchAll();

    foreach ($students as &$s) {
        $stmt = $pdo->prepare('SELECT * FROM posten_status WHERE student_id=?');
        $stmt->execute([$s['id']]);
        $s['posten_status'] = $stmt->fetchAll();

        $stmt = $pdo->prepare(
            'SELECT id, persona_id, posten_nr, subject, status, last_message_at, sabine_satisfied
             FROM threads WHERE student_id=? ORDER BY last_message_at DESC'
        );
        $stmt->execute([$s['id']]);
        $s['threads'] = $stmt->fetchAll();
    }
    unset($s);

    return ['class' => $class, 'students' => $students];
}
