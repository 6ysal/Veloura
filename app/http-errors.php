<?php

function renderForbiddenPage(): never
{
    http_response_code(403);
    require __DIR__ . '/views/errors/403.php';
    exit;
}
