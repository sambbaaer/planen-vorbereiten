<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/actions.php';

$action = $_GET['action'] ?? '';
$raw    = file_get_contents('php://input');
$data   = json_decode($raw ?: '{}', true) ?? [];

try {
    $pdo    = get_db();
    $result = match ($action) {
        'admin/create-class' => action_admin_create_class($pdo, $data),
        'login'              => action_login($pdo, $data),
        'setup'              => action_setup($pdo, $data),
        'upload-logo'        => action_upload_logo($pdo),
        'get-mails'          => action_get_mails($pdo, $data),
        'send-mail'          => action_send_mail($pdo, $data),
        'start-posten'       => action_start_posten($pdo, $data),
        'save-pkr'           => action_save_pkr($pdo, $data),
        'teacher-view'       => action_teacher_view($pdo, $data),
        default              => throw new InvalidArgumentException("Unbekannte Aktion: {$action}"),
    };
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
