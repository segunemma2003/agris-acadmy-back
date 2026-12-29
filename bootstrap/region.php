<?php

/*
| One address, one database per region. The UK has its own copy of the backend
| beside this one (deploy/uk/README.md). This returns that copy's front
| controller when the request is for the UK, and null for the main site.
|
| API:    /api/uk/... or the header "X-Region: uk". Nothing passed = main site.
| Panels: the region menu, which opens a page with ?region=uk and is remembered
|         in a cookie. The API never reads the cookie.
*/
return (function (): ?string {
    $here = dirname(__DIR__);
    $uk = dirname($here) . '/agrisiti-uk';
    if (realpath($uk) === realpath($here) || ! is_file("$uk/.ready")) {
        return null;
    }

    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (preg_match('#^/api(/|$)#i', $path)) {
        $region = preg_match('#^/api/(uk|ng)(/|$)#i', $path, $m) ? $m[1] : ($_SERVER['HTTP_X_REGION'] ?? '');
    } else {
        $region = $_COOKIE['site_region'] ?? '';
        if (in_array($_GET['region'] ?? null, ['uk', 'ng'], true)) {
            $region = $_GET['region'];
            setcookie('site_region', $region, [
                'expires' => time() + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                'secure' => ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            ]);
        }
    }

    return is_string($region) && strtolower(trim($region)) === 'uk' ? "$uk/public/index.php" : null;
})();
