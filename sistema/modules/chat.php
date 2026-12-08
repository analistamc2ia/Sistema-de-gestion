<?php
require_once dirname(__DIR__) . '/auth.php';
require_once dirname(__DIR__).'/includes/app.php';
sg_user(false);
$nombre = $_SESSION['nombre'];
$rol = $_SESSION['rol'];
$active_module = 'chat';
define('CHAT_SOLO_DATOS', true);
require dirname(__DIR__) . '/documentos/chat.php';
require_once dirname(__DIR__) . '/includes/ui.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Asistente IA — Sistema de Gestión</title>
<link rel="stylesheet" href="/sistema/theme.css?v=20261029t1">
<link rel="stylesheet" href="/sistema/modules/shared_styles.css">
<link rel="stylesheet" href="/sistema/design-system.css?v=20261022m1">
<link rel="stylesheet" href="/sistema/documentos/chat_estilos.css?v=20261026g2">
<link rel="stylesheet" href="/sistema/assets/workspace.css?v=20261022n2">
<link rel="stylesheet" href="/sistema/documentos/chat_analisis.css?v=20261026g2">
<link rel="stylesheet" href="/sistema/modules/chat.css?v=20261022n2">
<script src="/sistema/assets/shell.js?v=20261020r3" defer></script>
<script src="/sistema/assets/workspace.js?v=20261022n2" defer></script>
</head>
<body class="system-chat-page">
<script src="/sistema/theme.js?v=20261029t1"></script>
<?php require __DIR__ . '/sidebar.php'; ?>
<div class="main">
  <header class="topbar chat-topbar">
    <h1>Asistente IA</h1>
    <div class="topbar-right">
      <div class="chat-connection" role="status" aria-live="polite"><span class="ia-dot cargando" id="ia-dot"></span><span id="ia-status-text">Conectando IA...</span></div>
      <?php if(tieneAcceso(['admin','gerente'])):?><a class="chat-upload" href="/sistema/modules/documentos.php" title="Subir archivos"><?= ui_icon('upload',16) ?><span>Subir archivos</span></a><?php endif;?>
      <button class="theme-btn" onclick="toggleTheme()" id="theme-icon" title="Cambiar tema">🌙</button>
    </div>
  </header>
  <main class="chat-page chat-integrated" id="asistente-documental" aria-label="Asistente documental">
    <?php require dirname(__DIR__) . '/documentos/chat_vista.php'; ?>
  </main>
</div>
</body>
</html>
