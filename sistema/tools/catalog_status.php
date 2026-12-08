<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/app.php';
echo (int)sg_one("SELECT COUNT(*) AS n FROM jobs WHERE status NOT IN ('listo','error','revision_pendiente')")['n'];
