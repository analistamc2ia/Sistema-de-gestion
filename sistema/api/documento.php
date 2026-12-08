<?php
require_once dirname(__DIR__).'/includes/documents.php';
$user=sg_user();$version=sg_version((string)($_GET['version'] ?? ''));
if (!$version || ($version['archived'] && $user['role']!=='admin') || (!$version['approved']&&$version['created_by']!==$user['id']&&$user['role']!=='admin') || !$version['original_path'] || !is_file($version['original_path'])) sg_json(['ok'=>false,'error'=>'El original no está disponible.'],404);
session_write_close();header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
$inline=($_GET['inline'] ?? '')==='1' && strtolower(pathinfo($version['name'],PATHINFO_EXTENSION))==='pdf';
header('Content-Type: '.($inline?'application/pdf':'application/octet-stream'));
header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="documento.'.strtolower(pathinfo($version['name'],PATHINFO_EXTENSION)).'"; filename*=UTF-8\'\''.rawurlencode($version['name']));
header('Content-Length: '.filesize($version['original_path']));readfile($version['original_path']);
