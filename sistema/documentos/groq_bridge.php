<?php
// El navegador no recibe claves: PHP llama a n8n y n8n usa su credencial de Groq.
function validarResultadoGroqChat(array $result, bool $permitirCompacto = false): array {
    if (($result['reintentar_compacto'] ?? false) === true && $permitirCompacto) return $result;
    if (is_string($result['error'] ?? null) && trim($result['error']) !== '') return $result;
    if (($result['reintentar_compacto'] ?? false) === true || !is_string($result['texto'] ?? null) || trim($result['texto']) === '') {
        return ['error'=>'No se recibió una respuesta completa de la IA. Vuelve a intentarlo o pide un resumen más breve.', 'uso_tokens'=>$result['uso_tokens'] ?? []];
    }
    return $result;
}
require_once __DIR__.'/chat_presupuesto.php';
function llamarGroq($modelo, $mensajes, $timeout = 75, ?callable $transport = null, int $maxSalida = 500) {
    if(!in_array($maxSalida,[350,500,600,900],true))throw new InvalidArgumentException('Presupuesto de respuesta no válido.');
    $perfil=(string)$modelo!==''?'chat':'interno';   // 05/11/2026: el chat usa el perfil amplio de n8n; reportes y WhatsApp (sin modelo) no cambian
    $request=$transport ?? 'consultarPuenteGroq';
    $resultado = validarResultadoGroqChat($request(['messages' => $mensajes, 'perfil'=>$perfil, 'salida_tokens'=>$maxSalida], $timeout), true);
    if (esEntradaGrandeGroqChat($resultado) && ($reduced=reducirEntradaGroqChat($mensajes))) {
        // A rejected request has no generated answer. Retry once with less
        // input, keeping the output allowance and both source text blocks.
        $mensajes=$reduced;
        $resultado=validarResultadoGroqChat($request(['messages'=>$mensajes,'perfil'=>$perfil,'salida_tokens'=>$maxSalida],$timeout), true);
        $resultado['entrada_ajustada']=true;
    }
    if(esEntradaGrandeGroqChat($resultado))return ['error'=>'La información seleccionada todavía supera el límite de entrada de Groq. Pide comparar aspectos o secciones concretas de los archivos.'];
    if (($resultado['reintentar_compacto'] ?? false) !== true) return validarResultadoGroqChat($resultado);
    // Un solo reintento compacto; el techo depende de la extensión validada.
    // La respuesta parcial nunca se devuelve al navegador.
    $breve = $request(['messages' => $mensajes, 'perfil'=>$perfil, 'compacto' => true, 'salida_tokens'=>$maxSalida], $timeout);
    $uso = $breve['uso_tokens'] ?? [];
    foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $clave) {
        $uso[$clave] = ($uso[$clave] ?? 0) + ($resultado['uso_tokens'][$clave] ?? 0);
    }
    $breve['uso_tokens'] = $uso;
    return validarResultadoGroqChat($breve);
}

function consultarPuenteGroq($payload, $timeout = 75) {
    $configFile = dirname(__DIR__, 3) . '/groq-chat-config.php';
    if (!is_file($configFile)) return ['error' => 'Falta la configuración de GroqCloud en el servidor.'];
    $config = require $configFile;
    $ch = curl_init($config['url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => min(80, max(10, $timeout)),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Chat-Token: ' . $config['token']],
    ]);
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $failed = $response === false;
    curl_close($ch);
    if ($failed) return ['error' => 'No se pudo conectar con GroqCloud a través de n8n. Comprueba que n8n esté encendido.'];
    if ($status === 404) return ['error' => 'El flujo Chat PHP - GroqCloud no está publicado en n8n.'];
    $data = json_decode($response, true);
    if ($status < 200 || $status >= 300 || !is_array($data)) return ['error' => 'n8n no pudo completar la consulta. Revisa el flujo Chat PHP - GroqCloud.'];
    return $data;
}

function rutaDocumentoChat($nombre) {
    if(!is_string($nombre))return null;$doc=sg_current($nombre);return $doc?$doc['text_path']:null;
}

function leerContextoChat($ruta, $limite = 16000) {
    $texto = file_get_contents($ruta);
    if ($texto === false) return '';
    if (mb_strlen($texto) <= $limite) return $texto;
    return mb_substr($texto, 0, $limite) . "\n\n[CONTEXTO PARCIAL: el documento supera el límite de esta consulta. Indica esta limitación al responder.]";
}

function historialChatValido($historial) {
    if (!is_array($historial)) return [];
    $validos = [];
    foreach (array_slice($historial, -6) as $mensaje) {
        if (!is_array($mensaje) || !in_array($mensaje['role'] ?? '', ['user', 'assistant'], true) || !is_string($mensaje['content'] ?? null)) continue;
        $validos[] = ['role' => $mensaje['role'], 'content' => mb_substr($mensaje['content'], 0, 3000)];
    }
    return $validos;
}
