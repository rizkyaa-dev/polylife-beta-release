<?php

namespace App\Http\Controllers\Ai;

use Illuminate\Http\Response;

/**
 * Isolated HTML preview shell rendered inside <iframe sandbox="allow-scripts">.
 * Supplies its own HTTP CSP so external library CDNs work without loosening
 * the authenticated parent PolyLife page's Content-Security-Policy header.
 */
final class AiCodePreviewController
{
    public function __invoke(): Response
    {
        $html = <<<'HTML'
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Preview kode</title>
</head>
<body>
<script>
(() => {
    const handle = event => {
        if (event.source !== window.parent) return;
        const data = event.data;
        if (!data || data.type !== 'polylife:preview-render' || typeof data.html !== 'string') return;
        window.removeEventListener('message', handle);
        document.open();
        document.write(data.html);
        document.close();
    };
    window.addEventListener('message', handle);
    try {
        window.parent.postMessage({ type: 'polylife:preview-ready' }, '*');
    } catch {}
})();
</script>
</body>
</html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::contentSecurityPolicy(),
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    public static function contentSecurityPolicy(): string
    {
        $scriptCdns = self::origins('security.headers.code_preview_csp.script_cdns');
        $styleCdns = self::origins('security.headers.code_preview_csp.style_cdns');
        $fontCdns = self::origins('security.headers.code_preview_csp.font_cdns');

        return implode('; ', [
            "default-src 'none'",
            trim("style-src 'unsafe-inline' ".implode(' ', $styleCdns)),
            trim("script-src 'unsafe-inline' ".implode(' ', $scriptCdns)),
            'img-src data: blob:',
            trim('font-src data: '.implode(' ', $fontCdns)),
            'media-src data: blob:',
            "connect-src 'none'",
            "frame-src 'none'",
            "object-src 'none'",
            "form-action 'none'",
            "base-uri 'none'",
            "frame-ancestors 'self'",
        ]);
    }

    /**
     * @return list<string>
     */
    private static function origins(string $key): array
    {
        $values = config($key, []);

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            is_array($values) ? $values : []
        ))));
    }
}
