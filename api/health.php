<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    fail_json('Method not allowed.', 405);
}

json_response([
    'success' => true,
    'php' => PHP_VERSION,
    'ai_provider' => OPENAI_API_KEY !== '' ? 'openai' : 'none',
    'openai_configured' => OPENAI_API_KEY !== '',
    'openai_model' => OPENAI_MODEL,
    'openai_reasoning_effort' => OPENAI_REASONING_EFFORT,
    'env_file_expected' => dirname(__DIR__).'/.env',
    'env_file_readable' => is_readable(dirname(__DIR__).'/.env'),
    'curl_available' => function_exists('curl_init'),
]);
