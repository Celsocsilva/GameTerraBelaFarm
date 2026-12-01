<?php
// Endereço do site -> ambiente (arquivo .env.<ambiente>). Curingas no estilo fnmatch.
// Endereço que não aparece aqui é tratado como produção.
return [
    'local' => ['localhost', '127.0.0.1', '::1', '192.168.*', '10.*', '172.16.*', '*.test', '*.localhost'],
    'staging' => ['staging.*', 'homolog.*', 'qa.skyplan.com.br'],
    'production' => ['skyplan.com.br', 'www.skyplan.com.br'],
];
