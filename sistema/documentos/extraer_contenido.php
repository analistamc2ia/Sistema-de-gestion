<?php
require_once dirname(__DIR__).'/includes/app.php';
sg_internal_or_user();
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
set_time_limit(70);
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); throw new RuntimeException('Método no permitido.'); }
    $file = $_FILES['archivo'] ?? [];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('No se recibió correctamente el archivo.');
    if ($file['size'] > 20 * 1024 * 1024) throw new RuntimeException('El archivo supera 20 MB.');
    $name = basename(str_replace('\\','/', $file['name']));
    if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xlsx','docx','pdf'], true)) throw new RuntimeException('Formato no admitido por este extractor.');
    $config = require dirname(__DIR__, 3) . '/reportes-config.php';
    $pipes = [];
    $process = proc_open([$config['python'], '-X', 'utf8', dirname(__DIR__) . '/tools/extraer_contenido.py'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, null, ['bypass_shell'=>true]);
    if (!is_resource($process)) throw new RuntimeException('No se pudo iniciar el lector.');
    fwrite($pipes[0],json_encode(['path'=>$file['tmp_name'],'filename'=>$name],JSON_UNESCAPED_UNICODE)); fclose($pipes[0]);
    stream_set_blocking($pipes[1],false); stream_set_blocking($pipes[2],false);
    $body=''; $start=microtime(true);
    do {
        $body .= stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
        $state=proc_get_status($process);
        if (!$state['running']) break;
        if (microtime(true)-$start>55) { proc_terminate($process); break; }
        usleep(20000);
    } while (true);
    $body .= stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    $data=json_decode($body,true);
    if (!is_array($data) || empty($data['ok'])) throw new RuntimeException($data['error'] ?? 'No se completó la lectura del documento en el tiempo disponible.');
    echo json_encode($data,JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    if (http_response_code()===200) http_response_code(422);
    echo json_encode(['ok'=>false,'error'=>$error instanceof RuntimeException ? $error->getMessage() : 'No se pudo extraer el documento.'],JSON_UNESCAPED_UNICODE);
}
