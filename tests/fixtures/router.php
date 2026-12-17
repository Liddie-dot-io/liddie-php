<?php

declare(strict_types=1);

// Router for PHP's built-in server, used by CurlTransportTest.
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url(\is_string($uri) ? $uri : '/', PHP_URL_PATH);

switch ($path) {
    case '/echo':
        header('Content-Type: application/json');
        echo json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'body' => file_get_contents('php://input')]);
        break;
    case '/redirect':
        header('Location: http://127.0.0.1:' . getenv('LIDDIE_TEST_PORT') . '/captured', true, 302);
        break;
    case '/captured':
        file_put_contents((string) getenv('LIDDIE_CAPTURE_FILE'), $_SERVER['HTTP_AUTHORIZATION'] ?? 'none');
        echo 'captured';
        break;
    case '/slow':
        sleep(3);
        echo 'late';
        break;
    default:
        http_response_code(404);
        echo '{"error":"Not found"}';
}
