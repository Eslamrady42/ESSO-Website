<?php
declare(strict_types=1);
require_once __DIR__.'/functions.php';
require_once __DIR__.'/csrf.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail_json('Method not allowed.', 405);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    fail_json('Invalid request.');
}
if (!csrf_valid($input['csrf_token'] ?? null)) {
    fail_json('Invalid security token.', 403);
}
if (!rate_limit('analyze:'.client_ip(), RATE_LIMIT_ANALYZE_MAX, RATE_LIMIT_ANALYZE_PERIOD)) {
    fail_json('Too many analysis requests. Please try again later.', 429);
}

$files = clean_array($input['files'] ?? [], 10);
$requirements = clean_array($input['requirements'] ?? [], 30);
$project = is_array($input['project'] ?? null) ? $input['project'] : [];
$manualNotes = [];
$visualFiles = [];

/*
 * OpenAI Responses accepts a combined maximum of 50 MB of file inputs.
 * The browser currently allows up to ten 10 MB files, so enforce the API's
 * aggregate limit before uploading any PDFs to OpenAI.
 */
$totalPlanBytes = 0;
foreach ($files as $id) {
    $candidatePath = resolve_private_upload($id);
    if ($candidatePath && is_file($candidatePath)) {
        $totalPlanBytes += (int)filesize($candidatePath);
    }
}
if ($totalPlanBytes > 50 * 1024 * 1024) {
    fail_json('The combined floor-plan upload exceeds OpenAI’s 50 MB request limit. Please split the plans into smaller analysis batches.', 413);
}

/*
 * ESSO now uses OpenAI only. Provider selection happens before media preparation
 * so PDFs are uploaded as OpenAI user_data files and images are sent as image inputs.
 */
$aiProvider = OPENAI_API_KEY !== '' ? 'openai' : 'none';
$providerModel = $aiProvider === 'openai' ? OPENAI_MODEL : '';

foreach ($files as $id) {
    $path = resolve_private_upload($id);
    if (!$path) {
        $manualNotes[] = 'One uploaded file could not be resolved securely.';
        continue;
    }

    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (in_array($ext, ['dxf', 'dwg'], true)) {
        $manualNotes[] = strtoupper($ext).' is uploaded. Direct CAD geometry extraction is not enabled in this build; upload a rendered PDF/PNG/JPG export for visual AI analysis.';
        continue;
    }

    if (!in_array($ext, ['jpg','jpeg','png','pdf'], true)) {
        $manualNotes[] = 'Unsupported visual file type was ignored.';
        continue;
    }

    $data = @file_get_contents($path);
    if ($data === false) {
        $manualNotes[] = 'A visual file could not be read from private storage.';
        continue;
    }

    $mime = function_exists('mime_content_type') ? (mime_content_type($path) ?: '') : '';
    if ($mime === '') {
        $mime = $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg');
    }

    if ($aiProvider === 'openai') {
        if (in_array($ext, ['jpg','jpeg','png'], true)) {
            $visualFiles[] = [
                'path' => $path,
                'ext' => $ext,
                'mime' => $mime,
                'data' => $data,
            ];
        } elseif ($ext === 'pdf') {
            /* OpenAI file upload is used only when OpenAI is actually selected. */
            $ch = curl_init('https://api.openai.com/v1/files');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer '.OPENAI_API_KEY],
                CURLOPT_POSTFIELDS => [
                    'purpose' => 'user_data',
                    'file' => new CURLFile($path, 'application/pdf', basename($path)),
                ],
                CURLOPT_TIMEOUT => OPENAI_TIMEOUT,
            ]);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            $j = json_decode((string)$resp, true);
            if ($code >= 200 && $code < 300 && !empty($j['id'])) {
                $visualFiles[] = [
                    'openai_file_id' => $j['id'],
                    'ext' => 'pdf',
                    'mime' => 'application/pdf',
                ];
            } else {
                $manualNotes[] = 'PDF could not be sent to the OpenAI AI service.'.($error !== '' ? ' '.$error : '');
            }
        }
    }
}

$validVisualFiles = count($visualFiles);

if (!$visualFiles) {
    $fallback = [
        'project' => [
            'total_area_sqm' => is_numeric($project['area'] ?? null) ? (float)$project['area'] : null,
            'floors_count' => is_numeric($project['floors'] ?? null) && (int)$project['floors'] > 0 ? (int)$project['floors'] : 1,
        ],
        'floors' => [],
        'analysis_notes' => array_values(array_unique(array_merge([
            $aiProvider === 'none' ? 'No OpenAI API key is configured. Add OPENAI_API_KEY to the backend .env to enable ChatGPT-powered plan analysis.' : 'No visually analyzable floor-plan file was available to the selected AI provider.',
            'Upload a clear JPG/PNG/PDF floor plan for room detection and geometry reconstruction.',
        ], $manualNotes))),
        'needs_review' => ['Full floor-plan verification required before issuing construction drawings.'],
    ];

    $recommendations = build_recommendations($fallback, $requirements);
    json_response([
        'success' => true,
        'analysis' => $fallback,
        'recommendations' => $recommendations,
        'boq' => build_boq($recommendations),
        'review_required' => $fallback['needs_review'],
        'ai' => [
            'status' => 'not_run',
            'visual_files' => 0,
            'provider' => $aiProvider,
            'model' => $providerModel,
            'message' => implode(' ', array_filter($manualNotes)),
        ],
    ]);
}

$requestedArea = is_numeric($project['area'] ?? null) ? (float)$project['area'] : null;
$requestedFloors = is_numeric($project['floors'] ?? null) ? (int)$project['floors'] : null;

$schema = [
    'type' => 'object',
    'additionalProperties' => false,
    'properties' => [
        'project' => [
            'type' => 'object', 'additionalProperties' => false,
            'properties' => [
                'total_area_sqm' => ['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                'floors_count' => ['type'=>'integer'],
                'orientation' => ['type'=>'string'],
                'confidence' => ['type'=>'number'],
            ],
            'required' => ['total_area_sqm','floors_count','orientation','confidence'],
        ],
        'floors' => [
            'type'=>'array', 'items'=>[
                'type'=>'object','additionalProperties'=>false,
                'properties'=>[
                    'floor_number'=>['type'=>'integer'],
                    'width_m'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                    'depth_m'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                    'envelope'=>[
                        'type'=>'object','additionalProperties'=>false,
                        'properties'=>[
                            'points'=>['type'=>'array','items'=>['type'=>'object','additionalProperties'=>false,'properties'=>['x'=>['type'=>'number'],'y'=>['type'=>'number']],'required'=>['x','y']]],
                            'confidence'=>['type'=>'number'], 'needs_review'=>['type'=>'boolean'],
                        ],
                        'required'=>['points','confidence','needs_review'],
                    ],
                    'walls'=>[
                        'type'=>'array','items'=>[
                            'type'=>'object','additionalProperties'=>false,
                            'properties'=>[
                                'id'=>['type'=>'string'],'type'=>['type'=>'string'],
                                'points'=>['type'=>'array','items'=>['type'=>'object','additionalProperties'=>false,'properties'=>['x'=>['type'=>'number'],'y'=>['type'=>'number']],'required'=>['x','y']]],
                                'thickness_m'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                'confidence'=>['type'=>'number'],'needs_review'=>['type'=>'boolean'],
                            ],
                            'required'=>['id','type','points','thickness_m','confidence','needs_review'],
                        ],
                    ],
                    'rooms'=>[
                        'type'=>'array','items'=>[
                            'type'=>'object','additionalProperties'=>false,
                            'properties'=>[
                                'name'=>['type'=>'string'],'type'=>['type'=>'string'],
                                'area_sqm'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                'dimensions'=>[
                                    'type'=>'object','additionalProperties'=>false,
                                    'properties'=>['width'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],'length'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]]],
                                    'required'=>['width','length'],
                                ],
                                'doors'=>['type'=>'integer'],'windows'=>['type'=>'integer'],
                                'door_details'=>[
                                    'type'=>'array','items'=>[
                                        'type'=>'object','additionalProperties'=>false,
                                        'properties'=>[
                                            'x'=>['type'=>'number'],'y'=>['type'=>'number'],
                                            'width_pct'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                            'wall'=>['type'=>'string'],'swing'=>['type'=>'string'],'confidence'=>['type'=>'number'],
                                        ],
                                        'required'=>['x','y','width_pct','wall','swing','confidence'],
                                    ],
                                ],
                                'window_details'=>[
                                    'type'=>'array','items'=>[
                                        'type'=>'object','additionalProperties'=>false,
                                        'properties'=>[
                                            'x'=>['type'=>'number'],'y'=>['type'=>'number'],
                                            'width_pct'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                            'wall'=>['type'=>'string'],'confidence'=>['type'=>'number'],
                                        ],
                                        'required'=>['x','y','width_pct','wall','confidence'],
                                    ],
                                ],
                                'geometry'=>[
                                    'type'=>'object','additionalProperties'=>false,
                                    'properties'=>[
                                        'x'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                        'y'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                        'width'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                        'depth'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                        'points'=>['type'=>'array','items'=>['type'=>'object','additionalProperties'=>false,'properties'=>['x'=>['type'=>'number'],'y'=>['type'=>'number']],'required'=>['x','y']]],
                                    ],
                                    'required'=>['x','y','width','depth','points'],
                                ],
                                'confidence'=>['type'=>'number'],'status'=>['type'=>'string'],'needs_review'=>['type'=>'boolean'],
                                'evidence'=>[
                                    'type'=>'object','additionalProperties'=>false,
                                    'properties'=>[
                                        'label_detected'=>['type'=>'boolean'],'label_text'=>['type'=>'string'],
                                        'boundary_detected'=>['type'=>'boolean'],'visual_context'=>['type'=>'string'],
                                        'fixtures_detected'=>['type'=>'array','items'=>['type'=>'string']],
                                        'doors_detected'=>['type'=>'integer'],'windows_detected'=>['type'=>'integer'],
                                        'adjacency_evidence'=>['type'=>'array','items'=>['type'=>'string']],
                                    ],
                                    'required'=>['label_detected','label_text','boundary_detected','visual_context','fixtures_detected','doors_detected','windows_detected','adjacency_evidence'],
                                ],
                                'adjacent_rooms'=>['type'=>'array','items'=>['type'=>'string']],
                            ],
                            'required'=>['name','type','area_sqm','dimensions','doors','windows','door_details','window_details','geometry','confidence','status','needs_review','evidence','adjacent_rooms'],
                        ],
                    ],
                    'stairs'=>[
                        'type'=>'array','items'=>[
                            'type'=>'object','additionalProperties'=>false,
                            'properties'=>[
                                'x'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                'y'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                'width_pct'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                'depth_pct'=>['anyOf'=>[['type'=>'number'],['type'=>'null']]],
                                'direction'=>['type'=>'string'],'confidence'=>['type'=>'number'],'needs_review'=>['type'=>'boolean'],
                            ],
                            'required'=>['x','y','width_pct','depth_pct','direction','confidence','needs_review'],
                        ],
                    ],
                ],
                'required'=>['floor_number','width_m','depth_m','envelope','walls','rooms','stairs'],
            ],
        ],
        'analysis_notes'=>['type'=>'array','items'=>['type'=>'string']],
        'needs_review'=>['type'=>'array','items'=>['type'=>'string']],
    ],
    'required'=>['project','floors','analysis_notes','needs_review'],
];

$promptFile = dirname(__DIR__).'/config/AI_PROMPT.txt';
if (!is_file($promptFile) || !is_readable($promptFile)) {
    fail_json('AI prompt configuration is missing or unreadable on the server.', 500);
}
$instructions = trim((string)file_get_contents($promptFile));
if ($instructions === '') {
    fail_json('AI prompt configuration is empty. Edit config/AI_PROMPT.txt.', 500);
}



$json_shape = <<<'JSON_SHAPE'
{
  "project": {"total_area_sqm": null, "floors_count": 1},
  "floors": [{
    "floor_number": 1,
    "width_m": null,
    "depth_m": null,
    "rooms": [{
      "name": "Reception",
      "type": "reception",
      "area_sqm": null,
      "dimensions": {"width": null, "length": null},
      "doors": 0,
      "windows": 0,
      "geometry": {"x": null, "y": null, "width": null, "depth": null, "points": []},
      "confidence": 0,
      "status": "unknown",
      "needs_review": true
    }]
  }],
  "analysis_notes": [],
  "needs_review": []
}
JSON_SHAPE;

if ($aiProvider === 'none') {
    $fallback = [
        'project' => [
            'total_area_sqm' => $requestedArea,
            'floors_count' => $requestedFloors && $requestedFloors > 0 ? $requestedFloors : 1,
        ],
        'floors' => [],
        'analysis_notes' => array_values(array_unique(array_merge([
            'No OpenAI API key is configured. Add OPENAI_API_KEY to the backend .env to enable ChatGPT-powered plan analysis.',
            'OpenAI is the only configured AI provider for ESSO floor-plan analysis.',
            'Upload a clear JPG/PNG/PDF floor plan for room detection and geometry reconstruction.',
        ], $manualNotes))),
        'needs_review' => ['AI analysis unavailable; configure an AI provider and retry.'],
    ];
    $recommendations = build_recommendations($fallback, $requirements);
    json_response([
        'success' => true,
        'analysis' => $fallback,
        'recommendations' => $recommendations,
        'boq' => build_boq($recommendations),
        'review_required' => $fallback['needs_review'],
        'ai' => [
            'status' => 'not_run',
            'provider' => 'none',
            'visual_files' => $validVisualFiles,
            'model' => '',
        ],
    ]);
}

$text = '';
$response = false;
$curlError = '';
$httpCode = 0;
$providerModel = '';
$serverMessage = '';

$providerModel = OPENAI_MODEL;

$buildOpenAiPayload = static function (string $prompt) use ($schema, $visualFiles, $providerModel): array {
    $content = [['type' => 'input_text', 'text' => $prompt]];
    foreach ($visualFiles as $vf) {
        if (!empty($vf['openai_file_id'])) {
            $content[] = [
                'type' => 'input_file',
                'file_id' => $vf['openai_file_id'],
                'detail' => 'high',
            ];
        } elseif (!empty($vf['data'])) {
            $content[] = [
                'type' => 'input_image',
                'detail' => 'high',
                'image_url' => 'data:'.$vf['mime'].';base64,'.base64_encode($vf['data']),
            ];
        }
    }

    return [
        'model' => $providerModel,
        'input' => [
            [
                'role' => 'system',
                'content' => [[
                    'type' => 'input_text',
                    'text' => 'You are ESSO architecture analysis and quality assurance. Inspect every attached floor plan carefully. Return only schema-compliant JSON. Never invent dimensions or move rooms.',
                ]],
            ],
            [
                'role' => 'user',
                'content' => $content,
            ],
        ],
        'text' => [
            'format' => [
                'type' => 'json_schema',
                'name' => 'esso_floor_plan_analysis',
                'strict' => true,
                'schema' => $schema,
            ],
        ],
        'reasoning' => [
            'effort' => OPENAI_REASONING_EFFORT,
        ],
        'max_output_tokens' => OPENAI_MAX_OUTPUT_TOKENS,
    ];
};

$sendOpenAiRequest = static function (string $prompt) use ($buildOpenAiPayload): array {
    $payload = $buildOpenAiPayload($prompt);
    $ch = @curl_init('https://api.openai.com/v1/responses');
    if ($ch === false) {
        return [
            'response' => false,
            'curl_error' => 'Could not initialize cURL.',
            'http_code' => 0,
            'server_message' => 'Could not initialize cURL.',
            'text' => '',
        ];
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer '.OPENAI_API_KEY,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT => OPENAI_TIMEOUT,
    ]);
    $apiResponse = curl_exec($ch);
    $apiCurlError = curl_error($ch);
    $apiHttpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = json_decode((string)$apiResponse, true);
    $message = is_array($decoded)
        ? clean_string($decoded['error']['message'] ?? '', 500)
        : '';
    $outputText = '';
    if (is_array($decoded)) {
        if (is_string($decoded['output_text'] ?? null)) {
            $outputText = $decoded['output_text'];
        }
        if ($outputText === '') {
            foreach (($decoded['output'] ?? []) as $item) {
                foreach (($item['content'] ?? []) as $itemContent) {
                    if (is_string($itemContent['text'] ?? null)) {
                        $outputText .= $itemContent['text'];
                    }
                    if (($itemContent['type'] ?? '') === 'refusal' && $message === '') {
                        $message = clean_string($itemContent['refusal'] ?? 'The model declined the request.', 500);
                    }
                }
            }
        }
        if ($outputText === '' && !empty($decoded['incomplete_details']['reason']) && $message === '') {
            $message = 'OpenAI response was incomplete: '.clean_string($decoded['incomplete_details']['reason'], 160);
        }
    }

    return [
        'response' => $apiResponse,
        'curl_error' => $apiCurlError,
        'http_code' => $apiHttpCode,
        'server_message' => $message !== '' ? $message : $apiCurlError,
        'text' => $outputText,
    ];
};

$firstPrompt = $instructions
    ."\n\nReturn ONLY one valid JSON object matching the supplied schema. Do not use Markdown or add explanations outside JSON.\n"
    .$json_shape;
$firstPass = $sendOpenAiRequest($firstPrompt);
$response = $firstPass['response'];
$curlError = $firstPass['curl_error'];
$httpCode = $firstPass['http_code'];
$serverMessage = $firstPass['server_message'];
$text = $firstPass['text'];

if ($response !== false && $httpCode >= 200 && $httpCode < 300 && trim($text) !== '') {
    $draftText = trim($text);
    $reviewPrompt = $instructions
        ."\n\nIMPORTANT: This is a second verification pass. Re-inspect the ORIGINAL attached floor plan visually and verify the draft below against the drawing. Correct room boundaries, labels, walls, doors, windows, envelope, stairs and adjacency only where the source supports a correction. Do NOT redesign, move, align or repack the building. Return ONLY the corrected JSON object matching the supplied schema.\n\nDRAFT FROM FIRST PASS:\n"
        .$draftText
        ."\n\nReturn ONLY the corrected JSON object.";

    $reviewPass = $sendOpenAiRequest($reviewPrompt);
    if ($reviewPass['response'] !== false && $reviewPass['http_code'] >= 200 && $reviewPass['http_code'] < 300 && trim($reviewPass['text']) !== '') {
        $response = $reviewPass['response'];
        $curlError = $reviewPass['curl_error'];
        $httpCode = $reviewPass['http_code'];
        $serverMessage = $reviewPass['server_message'];
        $text = trim($reviewPass['text']);
    } else {
        audit_log('OpenAI verification pass failed HTTP '.(int)$reviewPass['http_code'].' '.substr((string)$reviewPass['server_message'], 0, 180));
        // Keep the valid first-pass analysis if the verification request is unavailable.
        $response = $firstPass['response'];
        $curlError = $firstPass['curl_error'];
        $httpCode = $firstPass['http_code'];
        $serverMessage = $firstPass['server_message'];
        $text = $draftText;
    }
}
/*
 * PDF files are uploaded to OpenAI only for this analysis. Delete those
 * temporary provider-side copies after both the analysis and verification pass.
 */
foreach ($visualFiles as $vf) {
    $openAiFileId = (string)($vf['openai_file_id'] ?? '');
    if ($openAiFileId === '') {
        continue;
    }
    $cleanupCh = @curl_init('https://api.openai.com/v1/files/'.rawurlencode($openAiFileId));
    if ($cleanupCh === false) {
        audit_log('OpenAI temporary file cleanup could not initialize cURL.');
        continue;
    }
    curl_setopt_array($cleanupCh, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'DELETE',
        CURLOPT_HTTPHEADER => ['Authorization: Bearer '.OPENAI_API_KEY],
        CURLOPT_TIMEOUT => 15,
    ]);
    $cleanupResponse = curl_exec($cleanupCh);
    $cleanupCode = (int)curl_getinfo($cleanupCh, CURLINFO_HTTP_CODE);
    $cleanupError = curl_error($cleanupCh);
    curl_close($cleanupCh);
    if ($cleanupResponse === false || $cleanupCode < 200 || $cleanupCode >= 300) {
        audit_log('OpenAI temporary file cleanup failed HTTP '.$cleanupCode.' '.substr($cleanupError, 0, 160));
    }
}

if ($response !== false && $httpCode >= 200 && $httpCode < 300 && trim($text) === '') {
    $analysisMessage = $serverMessage !== '' ? $serverMessage : 'OpenAI returned no structured analysis content.';
    audit_log('OpenAI analysis empty response HTTP '.$httpCode.' '.$analysisMessage);
    $fallback = [
        'project' => [
            'total_area_sqm' => $requestedArea,
            'floors_count' => $requestedFloors && $requestedFloors > 0 ? $requestedFloors : 1,
        ],
        'floors' => [],
        'analysis_notes' => array_values(array_unique(array_merge([
            'AI service returned no analyzable structured result.',
            'AI service message: '.$analysisMessage,
            'Try a clearer JPG/PNG/PDF floor plan with the whole drawing visible.',
        ], $manualNotes))),
        'needs_review' => ['AI analysis returned no room data; verify the floor plan manually.'],
    ];
    $recommendations = build_recommendations($fallback, $requirements);
    json_response([
        'success' => true,
        'analysis' => $fallback,
        'recommendations' => $recommendations,
        'boq' => build_boq($recommendations),
        'review_required' => $fallback['needs_review'],
        'ai' => [
            'status' => 'error',
            'provider' => $aiProvider,
            'visual_files' => $validVisualFiles,
            'model' => $providerModel,
            'message' => $analysisMessage,
        ],
    ]);
}

if ($response === false || $httpCode < 200 || $httpCode >= 300) {
    audit_log(ucfirst($aiProvider).' analysis failure HTTP '.$httpCode.' '.$serverMessage.' '.substr($curlError, 0, 180));
    $fallback = [
        'project' => [
            'total_area_sqm' => $requestedArea,
            'floors_count' => $requestedFloors && $requestedFloors > 0 ? $requestedFloors : 1,
        ],
        'floors' => [],
        'analysis_notes' => array_values(array_unique(array_merge([
            'AI service could not complete the floor-plan analysis.',
            $serverMessage !== '' ? 'AI service message: '.$serverMessage : '',
            'The engineering team must verify rooms, dimensions, doors and windows manually.',
        ], $manualNotes))),
        'needs_review' => ['AI analysis unavailable; verify all rooms and dimensions before design approval.'],
    ];
    $recommendations = build_recommendations($fallback, $requirements);
    json_response([
        'success' => true,
        'analysis' => $fallback,
        'recommendations' => $recommendations,
        'boq' => build_boq($recommendations),
        'review_required' => $fallback['needs_review'],
        'ai' => [
            'status' => 'error',
            'provider' => $aiProvider,
            'visual_files' => $validVisualFiles,
            'model' => $providerModel,
            'message' => $serverMessage,
        ],
    ]);
}

$cleanText = trim($text);
if (str_starts_with($cleanText, '```')) {
    $cleanText = preg_replace('/^```(?:json)?\s*/i', '', $cleanText);
    $cleanText = preg_replace('/\s*```$/', '', $cleanText);
}
$firstBrace = strpos($cleanText, '{');
$lastBrace = strrpos($cleanText, '}');
$candidateJson = ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace)
    ? substr($cleanText, $firstBrace, $lastBrace - $firstBrace + 1)
    : $cleanText;
$analysis = json_decode($candidateJson, true);
if (!is_array($analysis)) {
    audit_log(ucfirst($aiProvider).' returned invalid structured analysis.');
    json_response([
        'success' => true,
        'analysis' => [
            'project' => [
                'total_area_sqm' => $requestedArea,
                'floors_count' => $requestedFloors && $requestedFloors > 0 ? $requestedFloors : 1,
            ],
            'floors' => [],
            'analysis_notes' => ['AI returned invalid structured data.', 'The engineering team must verify rooms, dimensions, doors and windows manually.'],
            'needs_review' => ['AI analysis unavailable; retry with a clear plan.'],
        ],
        'recommendations' => [],
        'boq' => [],
        'review_required' => ['AI analysis unavailable; retry with a clear plan.'],
        'ai' => [
            'status' => 'error',
            'provider' => $aiProvider,
            'visual_files' => $validVisualFiles,
            'model' => $providerModel,
            'message' => 'Invalid structured JSON returned by AI.',
        ],
    ]);
}

$analysis = validate_analysis($analysis);

if ($analysis['project']['total_area_sqm'] === null && $requestedArea !== null) {
    $analysis['project']['total_area_sqm'] = $requestedArea;
    $analysis['analysis_notes'][] = 'Project area came from customer input because the drawing did not provide a verified area.';
}
if ($analysis['project']['floors_count'] <= 0 && $requestedFloors !== null && $requestedFloors > 0) {
    $analysis['project']['floors_count'] = $requestedFloors;
}

$analysis['analysis_notes'] = array_values(array_unique(array_merge($analysis['analysis_notes'], $manualNotes)));
if (count($analysis['floors']) === 0) {
    $analysis['needs_review'][] = 'No reliable rooms were detected. Upload a clearer plan or provide an engineering-reviewed drawing.';
}
$analysis['needs_review'] = array_values(array_unique($analysis['needs_review']));

$recommendations = build_recommendations($analysis, $requirements);
json_response([
    'success' => true,
    'analysis' => $analysis,
    'recommendations' => $recommendations,
    'boq' => build_boq($recommendations),
    'review_required' => $analysis['needs_review'],
    'ai' => [
        'status' => 'completed',
        'visual_files' => $validVisualFiles,
        'provider' => $aiProvider,
        'model' => $providerModel,
    ],
]);
