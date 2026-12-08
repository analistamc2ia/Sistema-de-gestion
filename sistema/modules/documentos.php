<?php
require_once '../auth.php';
require_once dirname(__DIR__).'/includes/app.php';
sg_user(false);
$nombre = $_SESSION['nombre'];
$rol    = $_SESSION['rol'];
$active_module = 'documentos';
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Gestión de Documentos — Sistema de Gestión</title>
<link rel="stylesheet" href="../theme.css?v=20261029t1">
<link rel="stylesheet" href="shared_styles.css">
<link rel="stylesheet" href="/sistema/design-system.css?v=20261022m1">
<script src="/sistema/assets/shell.js?v=20261020r3" defer></script>
</head>
<body>
<script src="../theme.js?v=20261029t1"></script>
<?php require_once 'sidebar.php'; ?>
<div class="main">
  <div class="topbar">
    <h1>📂 Gestión de Documentos</h1>
    <div class="topbar-right">
      <div class="breadcrumb"><a href="../home.php">Inicio</a> / Gestión de Documentos</div>
      <button class="theme-btn" onclick="toggleTheme()" id="theme-icon" title="Cambiar tema">🌙</button>
    </div>
  </div>
  <iframe src="/sistema/documentos/subir_archivos.php?v=20261022m1" title="Gestión de documentos" id="main-iframe"></iframe>
</div>
<script>
// Enviar tema al iframe cuando termine de cargar
document.getElementById('main-iframe').addEventListener('load', function() {
  const theme = localStorage.getItem('dashboard_theme') || 'light';
  this.contentWindow.postMessage({ type: 'set-theme', theme: theme }, '*');
});
</script>
</body>
</html>
