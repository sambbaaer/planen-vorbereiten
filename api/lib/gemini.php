<?php
declare(strict_types=1);

define('GEMINI_MODEL', 'gemini-2.5-flash'); // free-tier verfügbar; gemini-2.0-flash hat Quota 0
define('GEMINI_BASE',  'https://generativelanguage.googleapis.com/v1beta/models/');

/**
 * @param array $history  [['role'=>'user'|'model', 'text'=>'...'], ...]
 */
function call_gemini(string $api_key, string $system_prompt, array $history): string {
    if (!$api_key) throw new RuntimeException('Kein Gemini-API-Key konfiguriert');

    $url = GEMINI_BASE . GEMINI_MODEL . ':generateContent?key=' . urlencode($api_key);

    $contents = array_map(fn($m) => [
        'role'  => $m['role'],
        'parts' => [['text' => $m['text']]],
    ], $history);

    $payload = [
        'system_instruction' => ['parts' => [['text' => $system_prompt]]],
        'contents'           => $contents,
        'generationConfig'   => [
            'temperature'     => 0.75,
            'maxOutputTokens' => 2048,
        ],
        'safetySettings' => [
            ['category' => 'HARM_CATEGORY_HARASSMENT',        'threshold' => 'BLOCK_NONE'],
            ['category' => 'HARM_CATEGORY_HATE_SPEECH',       'threshold' => 'BLOCK_NONE'],
            ['category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'threshold' => 'BLOCK_NONE'],
            ['category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'threshold' => 'BLOCK_NONE'],
        ],
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $body      = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err       = curl_error($ch);
    unset($ch);

    if ($err)            throw new RuntimeException("Gemini-Verbindungsfehler: {$err}");
    if (!$body)          throw new RuntimeException("Gemini hat keine Antwort geliefert");

    $data = json_decode($body, true);

    if ($http_code !== 200) {
        $msg = $data['error']['message'] ?? "HTTP {$http_code}";
        throw new RuntimeException("Gemini-API-Fehler: {$msg}");
    }

    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    if (!$text) throw new RuntimeException("Gemini: Leere Antwort (Sicherheitsfilter oder leerer Inhalt)");

    return trim($text);
}
