<?php
// Ruta por defecto: el .env de producción en el servidor (cPanel); pase otra ruta como argumento para otro entorno.
// Uso: printf '%s' "$CLAVE" | php ~/bin/poner-clave-correo.php [ruta .env]
// Escribe MAIL_PASSWORD en el .env sin mostrarla.
$f = $argv[1] ?? '/home/oroillznoi/procesalia/.env';
$p = rtrim((string) stream_get_contents(STDIN), "\r\n");
if ($p === '') { fwrite(STDERR, "No se recibió contraseña.\n"); exit(1); }
if (str_contains($p, "'") || str_contains($p, "\n")) { fwrite(STDERR, "La contraseña no puede contener comillas simples ni saltos de línea. Cámbiela en Spacemail.\n"); exit(1); }
$s = file_get_contents($f);
$n = 0;
$s = preg_replace_callback('/^MAIL_PASSWORD=.*$/m', fn () => "MAIL_PASSWORD='" . $p . "'", $s, -1, $n);
if ($n === 0) { $s = rtrim($s, "\n") . "\nMAIL_PASSWORD='" . $p . "'\n"; }
file_put_contents($f, $s);
chmod($f, 0600);
echo "Contraseña del correo guardada en .env\n";
