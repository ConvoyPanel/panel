<?php

/*
 * The other end of the billing example's requests in BillingExampleTest, run with `php -S`. It
 * answers with what it received, or, below a path such as `/429`, with that status.
 */

if (preg_match('#^/(\d{3})/#', $_SERVER['REQUEST_URI'], $match)) {
    http_response_code((int) $match[1]);
    header('Retry-After: 7');
    echo $match[1] === '200' ? '<h1>Welcome</h1>' : json_encode(['code' => 'rate_limited', 'message' => 'Slow down.']);

    return;
}

header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    // Named the way a request to the panel is made in a test.
    'headers' => array_filter(
        $_SERVER,
        fn (string $name): bool => $name !== 'HTTP_HOST' && (str_starts_with($name, 'HTTP_') || str_starts_with($name, 'CONTENT_')),
        ARRAY_FILTER_USE_KEY,
    ),
    'body' => file_get_contents('php://input'),
]);
