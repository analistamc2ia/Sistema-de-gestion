<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/app.php';
require_once dirname(__DIR__).'/includes/ia_quota.php';
$user=sg_user();
if(!sg_ia_can_view($user))sg_json(['ok'=>false,'error'=>'Tu cuenta no tiene permiso para ver estos indicadores.'],403);
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')sg_json(['ok'=>false,'error'=>'Método no permitido.'],405);
session_write_close();
sg_json(sg_ia_report(sg_config()['private_root']));
