<?php
require_once dirname(__DIR__).'/includes/documents.php';
sg_service();
try {$body=json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);sg_json(sg_job_event($body));}
catch(Throwable $e){sg_json(['ok'=>false,'error'=>'No se pudo confirmar el estado del documento.'],409);}
