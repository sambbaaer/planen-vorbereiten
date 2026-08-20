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
require_once __DIR__ . '/lib/admin.php';

$action = $_GET['action'] ?? '';
$raw    = file_get_contents('php://input');
$data   = json_decode($raw ?: '{}', true) ?? [];

try {
    $pdo    = get_db();
    $result = match ($action) {
        // Lernenden-App
        'login'                 => action_login($pdo, $data),
        'setup'                 => action_setup($pdo, $data),
        'upload-logo'           => action_upload_logo($pdo),
        'get-mails'             => action_get_mails($pdo, $data),
        'send-mail'             => action_send_mail($pdo, $data),
        'start-posten'          => action_start_posten($pdo, $data),
        'save-pkr'              => action_save_pkr($pdo, $data),
        'escalate'              => action_escalate($pdo, $data),
        'teacher-view'          => action_teacher_view($pdo, $data),

        // Backend der Lehrperson (admin.html)
        'admin/status'          => action_admin_status($pdo, $data),
        'admin/setup'           => action_admin_setup($pdo, $data),
        'admin/login'           => action_admin_login($pdo, $data),
        'admin/logout'          => action_admin_logout($pdo, $data),
        'admin/change-password' => action_admin_change_password($pdo, $data),
        'admin/settings'        => action_admin_settings($pdo, $data),
        'admin/save-settings'   => action_admin_save_settings($pdo, $data),
        'admin/classes'         => action_admin_classes($pdo, $data),
        'admin/create-class'    => action_admin_create_class($pdo, $data),
        'admin/update-class'    => action_admin_update_class($pdo, $data),
        'admin/delete-class'    => action_admin_delete_class($pdo, $data),
        'admin/prompts'         => action_admin_prompts($pdo, $data),
        'admin/save-prompts'    => action_admin_save_prompts($pdo, $data),
        'admin/reset-prompts'   => action_admin_reset_prompts($pdo, $data),
        'admin/copy-prompts'    => action_admin_copy_prompts($pdo, $data),

        default                 => throw new InvalidArgumentException("Unbekannte Aktion: {$action}"),
    };
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
