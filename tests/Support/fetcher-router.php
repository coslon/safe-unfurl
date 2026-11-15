<?php declare(strict_types=1);

// Router for the PHP test server of the CurlPageFetcher tests. Every request is appended to the file named in FETCHER_HIT_LOG ("host path").
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents((string) getenv('FETCHER_HIT_LOG'), ($_SERVER['HTTP_HOST'] ?? '?') . ' ' . $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND | LOCK_EX);

switch ($path) {
    case '/ok':
        header('Content-Type: text/html; charset=utf-8');
        echo '<head><title>Hallo</title></head>';
        break;
    case '/redirect':
        header('Location: ' . ($_GET['to'] ?? '/ok'), true, 302);
        break;
    case '/loop':
        header('Location: /loop', true, 302);
        break;
    case '/json':
        header('Content-Type: application/json');
        echo '{}';
        break;
    case '/big':
        header('Content-Type: text/html');
        echo str_repeat('a', 2_000_000);
        break;
    case '/gzip':
        header('Content-Type: text/html');
        header('Content-Encoding: gzip');
        echo gzencode(str_repeat('a', 20_000_000), 9);
        break;
    case '/image':
        header('Content-Type: image/png');
        echo 'klein';
        break;
    case '/bigimage':
        header('Content-Type: image/png');
        echo str_repeat('x', 2_000_000);
        break;
    case '/slow':
        header('Content-Type: text/html');
        header('Content-Length: 100000');
        for ($i = 0; $i < 20; ++$i) {
            echo str_repeat('a', 10);
            flush();
            usleep(300_000);
        }
        break;
    default:
        http_response_code(404);
}
