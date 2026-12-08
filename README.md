# Sistema de Gestión

Portal interno de Grupo Especias Moy para documentos, asistente de IA, compras y precios, reportes, indicadores y bot de compras por WhatsApp.

Este repositorio sale de la instalación vigente en el servidor Ubuntu `10.17.9.123`, exportada el 8 de diciembre de 2026. **No incluye contraseñas, tokens, bases de datos ni documentos de la empresa.**

## Estructura

| Carpeta | Contenido | En el servidor |
|---|---|---|
| `sistema/` | Aplicación PHP, JS y Python | `/srv/sistema/web/sistema` |
| `servidor/compose.server.json` | Contenedores: n8n, ChromaDB, Evolution API y su PostgreSQL | `/srv/sistema/despliegue/` |
| `servidor/systemd/` | Servicios y temporizadores `sistema-*` (base de datos, embeddings, Green API, respaldo y limpieza) | `/etc/systemd/system/` |
| `servidor/apache/` | Configuración de Apache para `/sistema` | `/etc/apache2/conf-available/` |
| `servidor/mariadb.cnf` | MariaDB propia del sistema (puerto 3307, solo local) | `/etc/sistema-mariadb.cnf` |
| `servidor/config.example.json` | Plantilla de la configuración privada | `/srv/sistema/sistema-private/config.json` |
| `servidor/backup-config.example.json` | Plantilla de la configuración de respaldos | `/srv/sistema/despliegue/backup-config.json` |
| `servidor/docs/` | Guía del servidor y acta de migración | `/srv/sistema/despliegue/` |
| `n8n/workflows/` | Flujos de n8n exportados sin credenciales | Instancia `sistema-n8n` |

## Lo que no está en el repositorio

Estos archivos viven solo en el servidor y entran en los respaldos diarios de `/srv/sistema/respaldos`:

- `sistema-private/` (configuración real, catálogo y versiones de documentos) y `sistema-private/stack/*.env` (contraseñas de Evolution y PostgreSQL).
- `despliegue/mysql-app-password`, `despliegue/mysql-backup.cnf` y los valores reales de `backup-config.json`.
- Las bases de datos (MariaDB, PostgreSQL y SQLite), los documentos subidos, los reportes generados y los datos de n8n y WhatsApp.
- Las carpetas fechadas de `despliegue/` con respaldos de cada cambio, y las imágenes de Docker.

En las plantillas `*.example.json`, los secretos aparecen como `""`. Algunos valores que el filtro tomó por secretos (por ejemplo, nombres de contenedores) también quedaron vacíos y hay que completarlos con los del servidor.

## Marcadores en los flujos de n8n

Antes de importar un flujo, reemplaza estos marcadores:

- `<SECRETO>`: llave `apikey` de Evolution API (flujo «Notificaciones de paro»).
- `<CORREO>`: correo remitente o destinatario.
- `<ID_GRUPO_WHATSAPP>@g.us`: ID del grupo de WhatsApp.
- `<SUFIJO_SECRETO>`: sufijo aleatorio de la ruta del webhook de WhatsApp. Si cambia, hay que actualizar también la URL configurada en Evolution.

Las credenciales de n8n solo aparecen por nombre (`Header Auth account`, `SMTP account`, `Sistema interno - protegido`, etc.) y se crean dentro de n8n.

## Despliegue, a grandes rasgos

1. Copiar `sistema/` a `/srv/sistema/web/sistema` (propietario `root:www-data`, sin permiso de lectura para otros).
2. Crear `/srv/sistema/sistema-private/config.json` a partir de `servidor/config.example.json`.
3. Instalar las unidades de `servidor/systemd/` y la configuración de `servidor/apache/`.
4. Levantar los contenedores con `servidor/compose.server.json`.
5. Importar los flujos de `n8n/workflows/` y volver a crear sus credenciales.

Para el detalle, la recuperación y la convivencia con la plataforma MejoraContinua (puerto 3306, cookie `SISTEMA_GESTION`), consulta `servidor/docs/GUIA-SERVIDOR.txt`.

> Los archivos `.ps1`, `compose.local.json` y `tools/start_system.py` de `sistema/` son de la instalación anterior en Windows (XAMPP) y se conservan como referencia.
