<?php
require_once '../auth.php';
require_once __DIR__ . '/reportes_lib.php';
ini_set('memory_limit', '256M'); set_time_limit(180);
header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
function responder(array $body, int $status = 200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
if (!isset($_SESSION['usuario'])) responder(['ok' => false, 'error' => 'Tu sesión terminó. Inicia sesión para generar reportes.'], 401);
if (!in_array($_SESSION['rol'] ?? '', ['admin', 'gerente'], true)) responder(['ok' => false, 'error' => 'Tu cuenta no tiene permiso para generar reportes.'], 403);
$owner = (string) $_SESSION['usuario']; $csrf = $_SESSION['reportes_csrf'] ?? ''; $method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST' && (!$csrf || !hash_equals($csrf, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) responder(['ok'=>false, 'error'=>'La página caducó. Actualízala e inténtalo de nuevo.'], 403);
session_write_close();
try {
    $input = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ? json_decode(file_get_contents('php://input'), true) : $_POST;
    $input = is_array($input) ? $input : [];
    $action = $method === 'GET' ? ($_GET['accion'] ?? '') : ($input['accion'] ?? 'generar');
    if ($method === 'GET' && in_array($action, ['pdf', 'csv'], true)) {
        $report = reportes_load((string) ($_GET['id'] ?? ''), $owner);
        if ($action === 'pdf') {
            $pdf = reportes_pdf($report); header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="reporte.pdf"'); readfile($pdf);
        } else {
            $ti = filter_var($_GET['tabla'] ?? $report['settings']['table'], FILTER_VALIDATE_INT);
            if ($ti === false || !isset($report['tables'][$ti])) throw new RuntimeException('Tabla no válida.');
            $table = $report['tables'][$ti]; header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="tabla-reporte.csv"'); $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
            $safe = fn($value) => preg_match('/^[\s]*[=+@\-]/u', $value) ? "'" . $value : $value;
            fputcsv($out, array_map($safe, $table['headers']));
            foreach ($table['rows'] as $row) fputcsv($out, array_map(fn($c) => $c['number'] !== null ? $c['text'] : $safe($c['text']), $row));
            fclose($out);
        }
        exit;
    }
    if ($method !== 'POST') responder(['ok' => false, 'error' => 'Método no permitido.'], 405);
    if ($action === 'generar') {
        $indexed = false;
        if (isset($_FILES['archivo']) && $_FILES['archivo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $file = $_FILES['archivo'];
            if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('No se pudo recibir el archivo. Tamaño máximo: 20 MB.');
            $path = $file['tmp_name']; $filename = basename(str_replace('\\', '/', (string) $file['name']));
        } else [$path, $filename, $indexed] = reportes_source((string) ($input['documento'] ?? ''));
        if (filesize($path) > 20 * 1024 * 1024) throw new RuntimeException('El archivo supera 20 MB. Divide el documento.');
        if (mb_strlen($filename) > 200 || preg_match('/[\x00-\x1f]/', $filename)) throw new RuntimeException('El nombre del archivo no es válido.');
        $report = reportes_engine(['action' => 'parse', 'path' => $path, 'filename' => $filename])['report'];
        $report['id'] = bin2hex(random_bytes(16)); $report['owner'] = hash('sha256', $owner); $report['created_ts'] = time();
        $report['created'] = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('d/m/Y H:i');
        if ($indexed) $report['warnings'][] = 'Se utilizó el texto indexado porque no se encontró el archivo original. Para conservar la estructura de tablas, carga el archivo original aquí.';
        reportes_summary($report, filter_var($input['usar_ia'] ?? false, FILTER_VALIDATE_BOOLEAN)); reportes_save($report);
        responder(['ok' => true, 'reporte' => reportes_public($report)]);
    }
    $report = reportes_load((string) ($input['id'] ?? ''), $owner);
    if ($action === 'configurar') {
        if (!is_array($input['configuracion'] ?? null)) throw new RuntimeException('Falta la configuración de la gráfica.');
        $report = reportes_engine(['action' => 'configure', 'report' => $report, 'settings' => $input['configuracion']])['report'];
        reportes_save($report); responder(['ok' => true, 'reporte' => reportes_public($report)]);
    }
    if ($action === 'enviar') {
        $recipients = reportes_emails((string) ($input['destinatarios'] ?? '')); reportes_send($report, $recipients);
        responder(['ok' => true, 'mensaje' => 'n8n confirmó el envío del PDF a: ' . $recipients]);
    }
    throw new RuntimeException('Acción no válida.');
} catch (Throwable $error) {
    responder(['ok' => false, 'error' => $error instanceof RuntimeException ? $error->getMessage() : 'No se pudo completar el reporte. Revisa el archivo e inténtalo de nuevo.'], 422);
}
