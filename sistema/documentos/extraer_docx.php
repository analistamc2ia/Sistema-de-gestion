<?php
require_once dirname(__DIR__).'/includes/app.php';
sg_internal_or_user();
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido']);
    exit;
}

if (
    !isset($_FILES['archivo']) ||
    ($_FILES['archivo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
) {
    http_response_code(400);
    echo json_encode(['error' => 'No se recibió correctamente el archivo']);
    exit;
}

$archivoTemporal = $_FILES['archivo']['tmp_name'];
$nombreOriginal = $_FILES['archivo']['name'] ?? '';
$extension = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));

if ($extension !== 'docx') {
    http_response_code(415);
    echo json_encode(['error' => 'Este extractor solo acepta archivos .docx']);
    exit;
}

try {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP no tiene habilitada la extensión ZIP.');
    }

    if (!class_exists('DOMDocument')) {
        throw new RuntimeException('PHP no tiene habilitada la extensión XML/DOM.');
    }

    $zip = new ZipArchive();

    if ($zip->open($archivoTemporal) !== true) {
        throw new RuntimeException('No se pudo abrir el archivo DOCX.');
    }

    $xml = $zip->getFromName('word/document.xml');
    $zip->close();

    if ($xml === false) {
        throw new RuntimeException('El DOCX no contiene word/document.xml.');
    }

    $dom = new DOMDocument();

    if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new RuntimeException('No se pudo leer el XML interno del DOCX.');
    }

    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace(
        'w',
        'http://schemas.openxmlformats.org/wordprocessingml/2006/main'
    );

    $parrafos = [];

    foreach ($xpath->query('//w:body//w:p') as $parrafo) {
        $trozos = [];

        foreach ($xpath->query('.//w:t', $parrafo) as $nodo) {
            $trozos[] = $nodo->textContent;
        }

        $linea = trim(implode('', $trozos));

        if ($linea !== '') {
            $parrafos[] = $linea;
        }
    }

    $texto = trim(implode("\n", $parrafos));

    if ($texto === '') {
        http_response_code(422);
        echo json_encode([
            'error' => 'No se encontró texto legible dentro del documento Word.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'texto' => $texto
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log('Error al extraer DOCX: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'error' => 'No se pudo extraer el texto del documento Word.'
    ], JSON_UNESCAPED_UNICODE);
}