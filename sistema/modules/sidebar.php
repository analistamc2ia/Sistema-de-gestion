<?php
require_once dirname(__DIR__) . '/includes/ui.php';
$active_module = $active_module ?? '';
$navigation = [['home','home','Inicio','/sistema/home.php']];
if(tieneAcceso(['admin','gerente']))$navigation[]=['documentos','file','Documentos','/sistema/modules/documentos.php'];
$navigation[]=['chat','chat','Asistente IA','/sistema/modules/chat.php'];
if (tieneAcceso(['admin','gerente'])) { $navigation[]=['reportes','chart','Reportes','/sistema/modules/reportes.php']; $navigation[]=['kpis','activity','Indicadores','/sistema/modules/kpis.php']; }
if (tieneAcceso(['admin','gerente'])) { $navigation[]=['compras','chart','Compras y precios','/sistema/modules/compras.php']; }
if (tieneAcceso(['admin'])) { $navigation[]=['whatsapp','chat','Bot de compras','/sistema/modules/whatsapp.php']; }
?>
<aside class="sidebar" id="workspace-navigation" aria-label="Navegación principal">
  <a class="sidebar-logo" href="/sistema/home.php"><?= ui_brand() ?><div><div class="logo-text">Sistema de Gestión</div><div class="logo-sub">Planta de producción</div></div></a>
  <nav class="sidebar-nav">
    <div class="nav-section">Espacio de trabajo</div>
    <?php foreach ($navigation as [$key,$icon,$label,$href]): ?>
    <a href="<?= $href ?>" class="nav-item <?= $active_module===$key?'active':'' ?>" <?= $active_module===$key?'aria-current="page"':'' ?> title="<?= $label ?>"><span class="icon"><?= ui_icon($icon) ?></span><span class="nav-label"><?= $label ?></span></a>
    <?php endforeach; ?>
    <?php if (tieneAcceso(['admin'])): ?><div class="nav-section">Administración</div><a href="/sistema/modules/usuarios.php" class="nav-item <?= $active_module==='usuarios'?'active':'' ?>" <?= $active_module==='usuarios'?'aria-current="page"':'' ?> title="Usuarios"><span class="icon"><?= ui_icon('users') ?></span><span class="nav-label">Usuarios</span></a><?php endif; ?>
    <?php if (tieneAcceso(['admin'])): ?><a href="/sistema/modules/operacion.php" class="nav-item <?= $active_module==='operacion'?'active':'' ?>" <?= $active_module==='operacion'?'aria-current="page"':'' ?> title="Respaldos y servicios"><span class="icon"><?= ui_icon('layers') ?></span><span class="nav-label">Respaldos y servicios</span></a><?php endif; ?>
  </nav>
  <div class="nav-context"><span><?= ui_icon('layers',15) ?> Tu espacio de información</span>Documentos, procesos y conocimiento en un mismo lugar.</div>
  <div class="sidebar-footer">
    <div class="user-info"><div class="user-avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr($nombre,0,1))) ?></div><div><div class="user-name"><?= htmlspecialchars($nombre) ?></div><div class="user-role"><?= htmlspecialchars(['admin'=>'Administrador','gerente'=>'Gerente','usuario'=>'Usuario normal'][$rol] ?? ucfirst($rol)) ?></div></div></div>
    <form method="POST" action="/sistema/auth.php"><input type="hidden" name="accion" value="logout"><input type="hidden" name="csrf" value="<?=htmlspecialchars(sg_csrf(),ENT_QUOTES)?>"><button type="submit" class="btn-logout" title="Cerrar sesión"><?= ui_icon('logout',15) ?><span>Cerrar sesión</span></button></form>
  </div>
</aside>
<div class="nav-backdrop" aria-hidden="true"></div>
