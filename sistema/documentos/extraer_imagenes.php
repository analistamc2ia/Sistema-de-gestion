<?php
require_once dirname(__DIR__).'/includes/app.php';
sg_internal_or_user();
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
// ============================================================
//  Extractor de imágenes para PDFs, DOCX e imágenes sueltas
//  Devuelve array de imágenes en base64
// ============================================================

// Ghostscript: clave opcional 'ghostscript' en config.json; si falta, la versión más reciente instalada.
$GHOSTSCRIPT = sg_config()['ghostscript'] ?? '';
if (!is_file($GHOSTSCRIPT)) {
    if (PHP_OS_FAMILY === 'Windows') {
        $instalados = glob('C:/Program Files/gs/gs*/bin/gswin64c.exe') ?: []; natsort($instalados); $GHOSTSCRIPT = (string)end($instalados);
    } else {
        $GHOSTSCRIPT = '/usr/bin/gs';
    }
}
$TEMP_DIR = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'n8n_imgs' . DIRECTORY_SEPARATOR;

if (!is_dir($TEMP_DIR)) mkdir($TEMP_DIR, 0777, true);

function extraerImagenesPDF($rutaPDF, $tempDir, $gs, $limite = 0) {
    $imagenes = [];
    $prefijo  = $tempDir . 'page_' . uniqid();

    // Convertir cada página del PDF a PNG
    $cmd = [$gs, '-dSAFER', '-dNOPAUSE', '-dBATCH', '-sDEVICE=png16m', '-r150'];
    if ($limite > 0) array_push($cmd, '-dFirstPage=1', '-dLastPage=' . (int)$limite);
    array_push($cmd, '-sOutputFile=' . $prefijo . '_%03d.png', $rutaPDF);
    $process = proc_open($cmd, [0=>['pipe','r'], 1=>['pipe','w'], 2=>['redirect',1]], $pipes, null, null, ['bypass_shell'=>true]);
    if (!is_resource($process)) throw new RuntimeException('No se pudo iniciar el lector de PDF.');
    fclose($pipes[0]); stream_get_contents($pipes[1]); fclose($pipes[1]);
    $code = proc_close($process);

    // Recoger las imágenes generadas
    $archivos = glob($prefijo . '_*.png');
    foreach ($archivos as $archivo) {
        $imagenes[] = base64_encode(file_get_contents($archivo));
        unlink($archivo);
    }
    if ($code !== 0) throw new RuntimeException('No se pudo convertir el PDF en imágenes.');
    return $imagenes;
}

function extraerImagenesDocx($rutaDocx, $tempDir, $limite = 0) {
    $imagenes = [];
    $zip = new ZipArchive();
    if ($zip->open($rutaDocx) !== true) return $imagenes;

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $nombre = $zip->getNameIndex($i);
        // Las imágenes en DOCX están en word/media/
        if (strpos($nombre, 'word/media/') === 0) {
            $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp'])) {
                $datos = $zip->getFromIndex($i);
                if ($datos) {
                    $imagenes[] = base64_encode($datos);
                    if ($limite > 0 && count($imagenes) >= $limite) break;
                }
            }
        }
    }
    $zip->close();
    return $imagenes;
}

function extraerImagenDirecta($rutaImagen) {
    if (file_exists($rutaImagen)) {
        return [base64_encode(file_get_contents($rutaImagen))];
    }
    return [];
}

// ── Manejo del POST ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    if (empty($_FILES['archivo'])) {
        echo json_encode(['error' => 'No se recibió archivo', 'imagenes' => []]);
        exit;
    }

    $archivo  = $_FILES['archivo']['tmp_name'];
    $nombre   = $_FILES['archivo']['name'];
    $ext      = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    $limite   = isset($_POST['max_imagenes']) ? max(1, min(3, (int)$_POST['max_imagenes'])) : 0;
    $imagenes = [];

    try {
        if ($ext === 'pdf') {
            $imagenes = extraerImagenesPDF($archivo, $TEMP_DIR, $GHOSTSCRIPT, $limite);
        } elseif (in_array($ext, ['docx', 'doc'])) {
            $imagenes = extraerImagenesDocx($archivo, $TEMP_DIR, $limite);
        } elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'])) {
            $imagenes = extraerImagenDirecta($archivo);
        }

        echo json_encode([
            'ok'       => true,
            'total'    => count($imagenes),
            'imagenes' => $imagenes
        ]);
    } catch (Exception $e) {
        echo json_encode([
            'error'    => $e->getMessage(),
            'imagenes' => []
        ]);
    }
    exit;
}
?>
