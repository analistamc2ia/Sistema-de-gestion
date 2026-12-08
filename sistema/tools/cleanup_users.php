<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(count($argv)!==2||!in_array($argv[1],['--run','--preview'],true)){fwrite(STDERR,"Usa --run o --preview.\n");exit(2);}
require dirname(__DIR__).'/includes/accounts.php';
try{echo json_encode(sg_users_purge_expired($argv[1]==='--preview'),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;}
catch(Throwable){fwrite(STDERR,"No se completó la limpieza de usuarios. Revisa el acceso a la base de datos.\n");exit(1);}
