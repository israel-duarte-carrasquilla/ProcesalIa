<?php

namespace App\Support;

/**
 * Filtro de enlaces salientes de la ficha: solo https a un subdominio de ramajudicial.gov.co.
 * Cualquier otra cosa (otro dominio, http, javascript:, relativa, con usuario) se muestra como texto.
 */
final class EnlaceRama
{
    private const DOMINIO = '.ramajudicial.gov.co';

    /** Etiqueta DNS válida: sin vacías (".."), sin guion al inicio o al final. */
    private const ETIQUETA = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/';

    public static function seguro(?string $url): ?string
    {
        if ($url === null || $url === '' || $url !== trim($url) || preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return null;
        }

        $partes = parse_url($url);
        if ($partes === false
            || strtolower($partes['scheme'] ?? '') !== 'https'
            || isset($partes['user']) || isset($partes['pass'])
            || ! isset($partes['host'])
            || ! str_starts_with(strtolower($url), 'https://')) {
            return null;
        }

        $host = strtolower($partes['host']);
        if (! str_ends_with($host, self::DOMINIO) || strlen($host) <= strlen(self::DOMINIO)) {
            return null;
        }
        foreach (explode('.', $host) as $etiqueta) {
            if (preg_match(self::ETIQUETA, $etiqueta) !== 1) {
                return null;
            }
        }

        return $url;
    }
}
