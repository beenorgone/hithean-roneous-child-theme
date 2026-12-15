<?php
defined('ABSPATH') || exit;

/**
 * AI provider abstraction dùng chung cho các feature trong theme.
 * Hỗ trợ Gemini, OpenAI (Chat Completions / Responses), Claude (Anthropic),
 * Qwen (Alibaba Cloud Model Studio / DashScope — endpoint tương thích OpenAI).
 *
 * Cách dùng cho mỗi feature (quyết định gọi AI + cấp quyền tại thời điểm gọi):
 *   1. Feature tự khai báo provider/model riêng qua constant hoặc filter,
 *      VD: ORDER_CREATOR_AI_PROVIDER / ORDER_CREATOR_AI_MODEL.
 *   2. Feature gọi theme_ai_call_provider(...) hoặc
 *      theme_ai_call_provider_with_documents(...) và truyền model override.
 *   3. API key đặt trong wp-config.php: CLAUDE_API_KEY / GEMINI_API_KEY /
 *      OPENAI_API_KEY (hoặc biến môi trường cùng tên).
 *      Riêng Gemini có 2 bậc: GEMINI_API_KEY (free — tính năng đơn giản)
 *      và GEMINI_API_KEY_BILLING (đã bật billing — tính năng trả phí,
 *      provider 'gemini_billing', mặc định gemini-2.5-flash).
 *      Qwen: QWEN_API_KEY (hoặc DASHSCOPE_API_KEY); QWEN_API_BASE để đổi vùng
 *      (mặc định Singapore/quốc tế); QWEN_CHAT_MODEL / QWEN_VISION_MODEL.
 *
 * File này chỉ được require khi feature cần AI thật sự chạy — không load global.
 *
 * Messages format: [{role: 'user'|'assistant', content: string}]
 */

function theme_ai_get_api_key(string $provider): string
{
    $provider = sanitize_key($provider);

    if ($provider === 'openai') {
        if (defined('OPENAI_API_KEY') && OPENAI_API_KEY) {
            return (string) OPENAI_API_KEY;
        }
        return (string) getenv('OPENAI_API_KEY');
    }

    if ($provider === 'gemini') {
        if (defined('GEMINI_API_KEY') && GEMINI_API_KEY) {
            return (string) GEMINI_API_KEY;
        }
        return (string) getenv('GEMINI_API_KEY');
    }

    // Gemini với key ĐÃ BẬT BILLING — dành cho tính năng xác định trả phí
    // (data không bị dùng để train, không giới hạn quota free).
    if ($provider === 'gemini_billing') {
        if (defined('GEMINI_API_KEY_BILLING') && GEMINI_API_KEY_BILLING) {
            return (string) GEMINI_API_KEY_BILLING;
        }
        $env = (string) getenv('GEMINI_API_KEY_BILLING');
        if ($env !== '') {
            return $env;
        }
        return theme_ai_get_api_key('gemini'); // chưa có key billing → tạm dùng key free
    }

    if ($provider === 'claude') {
        if (defined('CLAUDE_API_KEY') && CLAUDE_API_KEY) {
            return (string) CLAUDE_API_KEY;
        }
        return (string) getenv('CLAUDE_API_KEY');
    }

    if ($provider === 'qwen') {
        foreach (['QWEN_API_KEY', 'DASHSCOPE_API_KEY'] as $name) {
            $key = defined($name) && constant($name) ? (string) constant($name) : (string) getenv($name);
            if ($key !== '') {
                return $key;
            }
        }
    }

    return '';
}

/**
 * Model mặc định theo provider. Feature nên truyền $model riêng khi gọi;
 * đây chỉ là fallback khi feature không chỉ định.
 */
function theme_ai_get_model(string $provider): string
{
    $provider = sanitize_key($provider);

    if ($provider === 'gemini') {
        if (defined('GEMINI_CHAT_MODEL') && GEMINI_CHAT_MODEL) {
            return (string) GEMINI_CHAT_MODEL;
        }
        // 2.5-flash đã bị Google khóa với API key mới (07/2026).
        return 'gemini-3.1-flash-lite';
    }

    if ($provider === 'gemini_billing') {
        if (defined('GEMINI_BILLING_CHAT_MODEL') && GEMINI_BILLING_CHAT_MODEL) {
            return (string) GEMINI_BILLING_CHAT_MODEL;
        }
        return 'gemini-2.5-flash'; // key billing/tài khoản cũ vẫn dùng được — rẻ, ổn định
    }

    if ($provider === 'openai') {
        if (defined('OPENAI_CHAT_MODEL') && OPENAI_CHAT_MODEL) {
            return (string) OPENAI_CHAT_MODEL;
        }
        return 'gpt-4o-mini';
    }

    if ($provider === 'claude') {
        if (defined('CLAUDE_CHAT_MODEL') && CLAUDE_CHAT_MODEL) {
            return (string) CLAUDE_CHAT_MODEL;
        }
        return 'claude-opus-4-8';
    }

    if ($provider === 'qwen') {
        if (defined('QWEN_CHAT_MODEL') && QWEN_CHAT_MODEL) {
            return (string) QWEN_CHAT_MODEL;
        }
        return 'qwen-plus';
    }

    return '';
}

/** Danh sách provider hợp lệ (dùng chung cho settings + resolve). */
function theme_ai_providers(): array
{
    return ['claude', 'gemini', 'gemini_billing', 'openai', 'qwen'];
}

/**
 * 'auto' → chọn provider đầu tiên đang có API key (ưu tiên claude → gemini → openai).
 */
function theme_ai_resolve_provider(string $requested): string
{
    $requested = sanitize_key($requested ?: 'auto');
    if (in_array($requested, theme_ai_providers(), true)) {
        return $requested;
    }

    foreach (['claude', 'gemini', 'openai', 'qwen'] as $p) {
        if (theme_ai_get_api_key($p) !== '') {
            return $p;
        }
    }

    return 'claude';
}

/**
 * Entry point chat text. Trả về text trả lời hoặc WP_Error.
 *
 * @param string $provider  gemini | openai | claude | auto
 * @param string $system    System instruction
 * @param array  $messages  [{role, content}, ...]
 * @param int    $max_tokens
 * @param string $model     Model override cho feature; '' = mặc định của provider
 * @param array  $options   api_key (override key), google_search (chỉ Gemini).
 * @return string|WP_Error
 */
function theme_ai_call_provider(string $provider, string $system, array $messages, int $max_tokens = 2000, string $model = '', array $options = [])
{
    $provider = theme_ai_resolve_provider($provider);
    $api_key  = (string) ($options['api_key'] ?? '') ?: theme_ai_get_api_key($provider);

    if ($api_key === '') {
        $key_hint = ['gemini_billing' => 'GEMINI_API_KEY_BILLING', 'qwen' => 'QWEN_API_KEY'][$provider] ?? strtoupper($provider) . '_API_KEY';
        return new WP_Error(
            'theme_ai_missing_key',
            sprintf('Chưa có API key cho %s. Thêm %s vào wp-config.php.', strtoupper($provider), $key_hint),
            ['provider' => $provider]
        );
    }

    if ($model === '') {
        $model = theme_ai_get_model($provider);
    }

    if ($provider === 'gemini' || $provider === 'gemini_billing') {
        return theme_ai_call_gemini($api_key, $model, $system, $messages, $max_tokens, $options);
    }

    if ($provider === 'openai') {
        return theme_ai_call_openai($api_key, $model, $system, $messages, $max_tokens);
    }

    if ($provider === 'qwen') {
        return theme_ai_call_qwen($api_key, $model, $system, $messages, $max_tokens);
    }

    return theme_ai_call_claude($api_key, $model, $system, $messages, $max_tokens);
}

/**
 * thinkingConfig tương thích theo đời model Gemini:
 * 2.x nhận thinkingBudget (0 = tắt hẳn); 3.x nhận thinkingLevel
 * (không tắt hẳn được — dùng mức thấp nhất; bản pro không có 'minimal').
 */
function theme_ai_gemini_thinking_config(string $model): array
{
    if (strpos($model, 'gemini-2.') === 0) {
        return ['thinkingBudget' => 0];
    }

    return ['thinkingLevel' => strpos($model, 'pro') !== false ? 'low' : 'minimal'];
}

/**
 * Chỉ thêm các built-in tool Gemini đã được allowlist rõ ràng.
 * Dùng object rỗng để wp_json_encode tạo đúng `google_search: {}` theo REST API.
 */
function theme_ai_gemini_apply_options(array $payload, array $options): array
{
    if (!empty($options['google_search'])) {
        $payload['tools'] = array_merge((array) ($payload['tools'] ?? []), [
            ['google_search' => (object) []],
        ]);
    }

    return $payload;
}

/**
 * @return string|WP_Error
 */
function theme_ai_call_gemini(string $api_key, string $model, string $system, array $messages, int $max_tokens = 2000, array $options = [])
{
    $contents = [];
    foreach ($messages as $msg) {
        $role = $msg['role'] === 'assistant' ? 'model' : 'user';
        $contents[] = [
            'role'  => $role,
            'parts' => [['text' => (string) $msg['content']]],
        ];
    }

    $payload = [
        'system_instruction' => ['parts' => [['text' => $system]]],
        'contents'           => $contents,
        'generationConfig'   => [
            'temperature'     => 0,
            'maxOutputTokens' => $max_tokens,
            'thinkingConfig'  => theme_ai_gemini_thinking_config($model),
        ],
    ];
    $payload = theme_ai_gemini_apply_options($payload, $options);

    $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
    $response = wp_remote_post($endpoint, [
        'timeout' => 60,
        'headers' => [
            'x-goog-api-key' => $api_key,
            'Content-Type'   => 'application/json',
        ],
        'body' => wp_json_encode($payload),
    ]);

    if (is_wp_error($response)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);

    if ($code < 200 || $code >= 300) {
        $msg = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : 'Gemini request failed.';
        return new WP_Error('theme_ai_gemini_error', $msg, ['status' => $code, 'provider' => 'gemini']);
    }

    $parts = (array) ($data['candidates'][0]['content']['parts'] ?? []);
    $text  = '';
    foreach ($parts as $part) {
        if (!empty($part['thought'])) {
            continue;
        }
        if (isset($part['text']) && is_string($part['text'])) {
            $text .= $part['text'];
        }
    }

    $text = trim($text);
    if ($text === '') {
        return new WP_Error('theme_ai_gemini_empty', 'Gemini trả về nội dung rỗng.', ['provider' => 'gemini']);
    }

    return $text;
}

/**
 * @return string|WP_Error
 */
function theme_ai_call_openai(string $api_key, string $model, string $system, array $messages, int $max_tokens = 2000)
{
    $oai_messages = [['role' => 'system', 'content' => $system]];
    foreach ($messages as $msg) {
        $oai_messages[] = [
            'role'    => in_array($msg['role'], ['user', 'assistant'], true) ? $msg['role'] : 'user',
            'content' => (string) $msg['content'],
        ];
    }

    $payload = [
        'model'      => $model,
        'messages'   => $oai_messages,
        'max_tokens' => $max_tokens,
    ];

    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', [
        'timeout' => 60,
        'headers' => [
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json',
        ],
        'body' => wp_json_encode($payload),
    ]);

    if (is_wp_error($response)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);

    if ($code < 200 || $code >= 300) {
        $msg = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : 'OpenAI request failed.';
        return new WP_Error('theme_ai_openai_error', $msg, ['status' => $code, 'provider' => 'openai']);
    }

    $text = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
    if ($text === '') {
        return new WP_Error('theme_ai_openai_empty', 'OpenAI trả về nội dung rỗng.', ['provider' => 'openai']);
    }

    return $text;
}

/**
 * @return string|WP_Error
 */
function theme_ai_call_claude(string $api_key, string $model, string $system, array $messages, int $max_tokens = 2000)
{
    $claude_messages = [];
    foreach ($messages as $msg) {
        $claude_messages[] = [
            'role'    => in_array($msg['role'], ['user', 'assistant'], true) ? $msg['role'] : 'user',
            'content' => (string) $msg['content'],
        ];
    }

    $payload = [
        'model'      => $model,
        'max_tokens' => $max_tokens,
        'system'     => $system,
        'messages'   => $claude_messages,
    ];

    $response = wp_remote_post('https://api.anthropic.com/v1/messages', [
        'timeout' => 60,
        'headers' => [
            'x-api-key'         => $api_key,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ],
        'body' => wp_json_encode($payload),
    ]);

    if (is_wp_error($response)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);

    if ($code < 200 || $code >= 300) {
        $msg = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : 'Claude request failed.';
        return new WP_Error('theme_ai_claude_error', $msg, ['status' => $code, 'provider' => 'claude']);
    }

    if (($data['stop_reason'] ?? '') === 'refusal') {
        return new WP_Error('theme_ai_claude_refusal', 'Claude từ chối xử lý nội dung này.', ['provider' => 'claude']);
    }

    $text = '';
    foreach ((array) ($data['content'] ?? []) as $block) {
        if (($block['type'] ?? '') === 'text' && isset($block['text'])) {
            $text .= (string) $block['text'];
        }
    }

    $text = trim($text);
    if ($text === '') {
        return new WP_Error('theme_ai_claude_empty', 'Claude trả về nội dung rỗng.', ['provider' => 'claude']);
    }

    return $text;
}

/**
 * Ảnh người dùng tải lên cho AI (multipart): nhận cả field đơn (`image`) lẫn mảng (`images[]`). Một chỗ kiểm cho mọi
 * tính năng AI nhận ảnh (Tạo đơn, trợ lý hướng dẫn nhân sự…): ≤ $max ảnh, ≤ 5MB/ảnh, chỉ JPG/PNG/WebP/GIF (đọc MIME thật).
 * Kết quả đưa thẳng vào theme_ai_call_provider_with_documents(). $action = chữ trong câu báo vượt số ảnh.
 *
 * @return array<int,array{path:string,mime_type:string}>|WP_Error
 */
function theme_ai_uploaded_images(string $field, int $max, string $action = 'gửi AI')
{
    if (empty($_FILES[$field]['tmp_name'])) {
        return [];
    }
    $files = $_FILES[$field];
    $count = is_array($files['tmp_name']) ? count($files['tmp_name']) : 1;
    if ($count > $max) {
        return new WP_Error('theme_ai_too_many_images', sprintf('Tối đa %d ảnh mỗi lần %s.', $max, $action));
    }

    $images = [];
    for ($i = 0; $i < $count; $i++) {
        $tmp   = is_array($files['tmp_name']) ? (string) $files['tmp_name'][$i] : (string) $files['tmp_name'];
        $error = is_array($files['error']) ? (int) $files['error'][$i] : (int) $files['error'];
        $size  = is_array($files['size']) ? (int) $files['size'][$i] : (int) $files['size'];
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            continue;
        }
        if ($error) {
            return new WP_Error('theme_ai_upload', 'Tải ảnh lên thất bại.');
        }
        if ($size > 5 * MB_IN_BYTES) {
            return new WP_Error('theme_ai_upload', 'Ảnh vượt quá 5MB.');
        }
        $mime = function_exists('mime_content_type') ? (string) mime_content_type($tmp) : '';
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return new WP_Error('theme_ai_upload', 'Chỉ hỗ trợ ảnh JPG/PNG/WebP/GIF.');
        }
        $images[] = ['path' => $tmp, 'mime_type' => $mime];
    }

    return $images;
}

/**
 * Entry point cho extraction từ tập tin (ảnh / PDF): tự chọn provider như
 * theme_ai_call_provider nhưng gửi kèm documents.
 *
 * @param string $provider  gemini | openai | claude | auto
 * @param array<int,array{path:string,mime_type?:string,title?:string}> $documents
 * @param string $model     Model override cho feature; '' = mặc định provider
 * @param array  $options   api_key (override key), google_search (chỉ Gemini).
 * @return string|WP_Error
 */
function theme_ai_call_provider_with_documents(string $provider, string $system, string $prompt, array $documents, int $max_tokens = 2000, int $timeout = 120, string $model = '', array $options = [])
{
    $provider = theme_ai_resolve_provider($provider);
    $api_key  = (string) ($options['api_key'] ?? '') ?: theme_ai_get_api_key($provider);

    if ($api_key === '') {
        $key_hint = ['gemini_billing' => 'GEMINI_API_KEY_BILLING', 'qwen' => 'QWEN_API_KEY'][$provider] ?? strtoupper($provider) . '_API_KEY';
        return new WP_Error(
            'theme_ai_missing_key',
            sprintf('Chưa có API key cho %s. Thêm %s vào wp-config.php.', strtoupper($provider), $key_hint),
            ['provider' => $provider]
        );
    }

    if ($model === '') {
        $model = $provider === 'qwen' ? theme_ai_qwen_vision_model() : theme_ai_get_model($provider);
    }

    if ($provider === 'qwen') {
        return theme_ai_call_qwen_with_documents($api_key, $model, $system, $prompt, $documents, $max_tokens, $timeout);
    }

    if ($provider === 'gemini' || $provider === 'gemini_billing') {
        return theme_ai_call_gemini_with_documents($api_key, $model, $system, $prompt, $documents, $max_tokens, $timeout, $options);
    }

    if ($provider === 'openai') {
        return theme_ai_call_openai_with_documents($api_key, $model, $system, $prompt, $documents, $max_tokens, $timeout);
    }

    return theme_ai_call_claude_with_documents($api_key, $model, $system, $prompt, $documents, $max_tokens, $timeout);
}

/**
 * @param array<int,array{path:string,mime_type?:string,title?:string}> $documents
 * @return array{0:string,1:string}|WP_Error [$base64, $mime]
 */
function theme_ai_read_document(array $document, string $provider)
{
    $path = isset($document['path']) ? (string) $document['path'] : '';
    if ($path === '' || !is_readable($path) || !is_file($path)) {
        return new WP_Error('theme_ai_document_unreadable', 'Không đọc được tập tin gửi cho AI.', ['provider' => $provider]);
    }

    $bytes = file_get_contents($path);
    if (!is_string($bytes) || $bytes === '') {
        return new WP_Error('theme_ai_document_empty', 'Tập tin gửi cho AI đang rỗng.', ['provider' => $provider]);
    }

    return [base64_encode($bytes), (string) ($document['mime_type'] ?? 'application/pdf')];
}

/**
 * @param array<int,array{path:string,mime_type?:string,title?:string}> $documents
 * @return string|WP_Error
 */
function theme_ai_call_claude_with_documents(string $api_key, string $model, string $system, string $prompt, array $documents, int $max_tokens = 2000, int $timeout = 120)
{
    $content = [];
    foreach ($documents as $document) {
        $read = theme_ai_read_document($document, 'claude');
        if (is_wp_error($read)) {
            return $read;
        }
        [$b64, $mime] = $read;
        // Claude phân biệt block ảnh và block document (PDF).
        $content[] = [
            'type'   => strpos($mime, 'image/') === 0 ? 'image' : 'document',
            'source' => [
                'type'       => 'base64',
                'media_type' => $mime,
                'data'       => $b64,
            ],
        ];
    }

    $content[] = ['type' => 'text', 'text' => $prompt];

    $payload = [
        'model'      => $model,
        'max_tokens' => $max_tokens,
        'system'     => $system,
        'messages'   => [['role' => 'user', 'content' => $content]],
    ];

    $response = wp_remote_post('https://api.anthropic.com/v1/messages', [
        'timeout' => max(30, $timeout),
        'headers' => [
            'x-api-key'         => $api_key,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ],
        'body' => wp_json_encode($payload),
    ]);

    if (is_wp_error($response)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);

    if ($code < 200 || $code >= 300) {
        $msg = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : 'Claude document request failed.';
        return new WP_Error('theme_ai_claude_document_error', $msg, ['status' => $code, 'provider' => 'claude']);
    }

    if (($data['stop_reason'] ?? '') === 'refusal') {
        return new WP_Error('theme_ai_claude_refusal', 'Claude từ chối xử lý nội dung này.', ['provider' => 'claude']);
    }

    $text = '';
    foreach ((array) ($data['content'] ?? []) as $block) {
        if (($block['type'] ?? '') === 'text' && isset($block['text'])) {
            $text .= (string) $block['text'];
        }
    }

    $text = trim($text);
    if ($text === '') {
        return new WP_Error('theme_ai_claude_document_empty', 'Claude trả về nội dung rỗng.', ['provider' => 'claude']);
    }

    return $text;
}

/**
 * @param array<int,array{path:string,mime_type?:string,title?:string}> $documents
 * @return string|WP_Error
 */
function theme_ai_call_gemini_with_documents(string $api_key, string $model, string $system, string $prompt, array $documents, int $max_tokens = 2000, int $timeout = 120, array $options = [])
{
    $parts = [];
    foreach ($documents as $document) {
        $read = theme_ai_read_document($document, 'gemini');
        if (is_wp_error($read)) {
            return $read;
        }
        [$b64, $mime] = $read;
        $parts[] = [
            'inlineData' => [
                'mimeType' => $mime,
                'data'     => $b64,
            ],
        ];
    }
    $parts[] = ['text' => $prompt];

    $payload = [
        'system_instruction' => ['parts' => [['text' => $system]]],
        'contents'           => [['role' => 'user', 'parts' => $parts]],
        'generationConfig'   => [
            'temperature'     => 0,
            'maxOutputTokens' => $max_tokens,
            'thinkingConfig'  => theme_ai_gemini_thinking_config($model),
        ],
    ];
    $payload = theme_ai_gemini_apply_options($payload, $options);

    $response = wp_remote_post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
        'timeout' => max(30, $timeout),
        'headers' => ['x-goog-api-key' => $api_key, 'Content-Type' => 'application/json'],
        'body'    => wp_json_encode($payload),
    ]);
    if (is_wp_error($response)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) {
        $message = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : 'Gemini document request failed.';
        return new WP_Error('theme_ai_gemini_document_error', $message, ['status' => $code, 'provider' => 'gemini']);
    }

    $text = '';
    foreach ((array) ($data['candidates'][0]['content']['parts'] ?? []) as $part) {
        if (empty($part['thought']) && isset($part['text']) && is_string($part['text'])) {
            $text .= $part['text'];
        }
    }

    return trim($text) !== '' ? trim($text) : new WP_Error('theme_ai_gemini_document_empty', 'Gemini trả về nội dung rỗng.', ['provider' => 'gemini']);
}

/**
 * @param array<int,array{path:string,mime_type?:string,title?:string}> $documents
 * @return string|WP_Error
 */
function theme_ai_call_openai_with_documents(string $api_key, string $model, string $system, string $prompt, array $documents, int $max_tokens = 2000, int $timeout = 120)
{
    $content = [];
    foreach ($documents as $document) {
        $read = theme_ai_read_document($document, 'openai');
        if (is_wp_error($read)) {
            return $read;
        }
        [$b64, $mime] = $read;
        if (strpos($mime, 'image/') === 0) {
            $content[] = [
                'type'      => 'input_image',
                'image_url' => 'data:' . $mime . ';base64,' . $b64,
            ];
        } else {
            $content[] = [
                'type'      => 'input_file',
                'filename'  => (string) ($document['title'] ?? basename((string) $document['path'])),
                'file_data' => 'data:' . $mime . ';base64,' . $b64,
            ];
        }
    }
    $content[] = ['type' => 'input_text', 'text' => $prompt];

    $payload = [
        'model'             => $model,
        'instructions'      => $system,
        'input'             => [['role' => 'user', 'content' => $content]],
        'max_output_tokens' => $max_tokens,
    ];

    $response = wp_remote_post('https://api.openai.com/v1/responses', [
        'timeout' => max(30, $timeout),
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => wp_json_encode($payload),
    ]);
    if (is_wp_error($response)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) {
        $message = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : 'OpenAI document request failed.';
        return new WP_Error('theme_ai_openai_document_error', $message, ['status' => $code, 'provider' => 'openai']);
    }

    $text = isset($data['output_text']) && is_string($data['output_text']) ? $data['output_text'] : '';
    if ($text === '') {
        foreach ((array) ($data['output'] ?? []) as $item) {
            foreach ((array) ($item['content'] ?? []) as $block) {
                if (($block['type'] ?? '') === 'output_text' && isset($block['text'])) {
                    $text .= (string) $block['text'];
                }
            }
        }
    }

    return trim($text) !== '' ? trim($text) : new WP_Error('theme_ai_openai_document_empty', 'OpenAI trả về nội dung rỗng.', ['provider' => 'openai']);
}

// ================================================================
// QWEN (Alibaba Cloud Model Studio — OpenAI-compatible mode)
// ================================================================

function theme_ai_qwen_endpoint(): string
{
    $base = defined('QWEN_API_BASE') && QWEN_API_BASE ? (string) QWEN_API_BASE : (string) getenv('QWEN_API_BASE');
    if ($base === '') {
        // Vùng quốc tế (Singapore). Key vùng Trung Quốc: https://dashscope.aliyuncs.com/compatible-mode/v1
        $base = 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1';
    }

    return rtrim($base, '/') . '/chat/completions';
}

/** Model đọc ảnh — model text (qwen-plus...) không nhận ảnh. */
function theme_ai_qwen_vision_model(): string
{
    return defined('QWEN_VISION_MODEL') && QWEN_VISION_MODEL ? (string) QWEN_VISION_MODEL : 'qwen3-vl-plus'; // qwen-vl-plus báo "Model not exist" với key vùng quốc tế (10/2026)
}

/**
 * @return string|WP_Error
 */
function theme_ai_qwen_request(string $api_key, array $payload, int $timeout)
{
    $response = wp_remote_post(theme_ai_qwen_endpoint(), [
        'timeout' => max(30, $timeout),
        'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
        'body'    => wp_json_encode($payload),
    ]);
    if (is_wp_error($response)) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) {
        $msg = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : 'Qwen request failed.';
        return new WP_Error('theme_ai_qwen_error', $msg, ['status' => $code, 'provider' => 'qwen']);
    }

    $text = trim((string) ($data['choices'][0]['message']['content'] ?? ''));

    return $text !== '' ? $text : new WP_Error('theme_ai_qwen_empty', 'Qwen trả về nội dung rỗng.', ['provider' => 'qwen']);
}

/**
 * @return string|WP_Error
 */
function theme_ai_call_qwen(string $api_key, string $model, string $system, array $messages, int $max_tokens = 2000)
{
    $qwen_messages = [['role' => 'system', 'content' => $system]];
    foreach ($messages as $msg) {
        $qwen_messages[] = [
            'role'    => in_array($msg['role'], ['user', 'assistant'], true) ? $msg['role'] : 'user',
            'content' => (string) $msg['content'],
        ];
    }

    return theme_ai_qwen_request($api_key, [
        'model'       => $model,
        'messages'    => $qwen_messages,
        'max_tokens'  => $max_tokens,
        'temperature' => 0,
    ], 60);
}

/**
 * Chỉ hỗ trợ ảnh (qwen-vl-*); PDF trả lỗi để fallback/feature xử lý.
 *
 * @param array<int,array{path:string,mime_type?:string,title?:string}> $documents
 * @return string|WP_Error
 */
function theme_ai_call_qwen_with_documents(string $api_key, string $model, string $system, string $prompt, array $documents, int $max_tokens = 2000, int $timeout = 120)
{
    $content = [];
    foreach ($documents as $document) {
        $read = theme_ai_read_document($document, 'qwen');
        if (is_wp_error($read)) {
            return $read;
        }
        [$b64, $mime] = $read;
        if (strpos($mime, 'image/') !== 0) {
            return new WP_Error('theme_ai_qwen_unsupported_document', 'Qwen chỉ hỗ trợ tập tin ảnh.', ['provider' => 'qwen']);
        }
        $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $b64]];
    }
    $content[] = ['type' => 'text', 'text' => $prompt];

    return theme_ai_qwen_request($api_key, [
        'model'       => $model,
        'messages'    => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $content],
        ],
        'max_tokens'  => $max_tokens,
        'temperature' => 0,
    ], $timeout);
}

// ================================================================
// FALLBACK KHI KEY BỊ LIMIT
// ================================================================

/**
 * Key phụ cho cùng provider (VD nhiều key Gemini free) trong wp-config.php:
 *   define('GEMINI_API_KEYS_EXTRA', ['key2', 'key3']); // hoặc chuỗi 'key2,key3'
 * Tương tự QWEN_API_KEYS_EXTRA / CLAUDE_API_KEYS_EXTRA / OPENAI_API_KEYS_EXTRA.
 */
function theme_ai_extra_api_keys(string $provider): array
{
    $const = strtoupper(sanitize_key($provider)) . '_API_KEYS_EXTRA';
    $raw   = defined($const) ? constant($const) : (string) getenv($const);
    $keys  = is_array($raw) ? $raw : explode(',', (string) $raw);

    return array_values(array_filter(array_map('trim', array_map('strval', $keys))));
}

/**
 * Danh sách [provider, model, api_key] thử lần lượt: provider chính (key chính → key phụ),
 * sau đó các provider khác đang có key. Key trùng nhau chỉ thử 1 lần
 * (VD gemini_billing chưa có key riêng sẽ dùng lại key free → bỏ qua).
 * Model feature chỉ áp cho provider chính; provider dự phòng dùng model mặc định.
 */
function theme_ai_fallback_chain(string $primary, string $model = ''): array
{
    // Không chọn provider (auto) → bắt đầu từ free; key thiếu sẽ tự bị bỏ qua bên dưới.
    $primary = in_array(sanitize_key($primary), ['', 'auto'], true) ? 'gemini' : theme_ai_resolve_provider($primary);
    $chain   = [];
    $seen    = [];

    // Free trước (Gemini free, Qwen), trả phí sau.
    foreach (array_unique([$primary, 'gemini', 'qwen', 'gemini_billing', 'claude', 'openai']) as $provider) {
        foreach (array_merge([theme_ai_get_api_key($provider)], theme_ai_extra_api_keys($provider)) as $key) {
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $chain[]    = [
                'provider' => $provider,
                'model'    => $provider === $primary ? $model : '',
                'api_key'  => $key,
            ];
        }
    }

    return (array) apply_filters('theme_ai_fallback_chain', $chain, $primary, $model);
}

/**
 * Lỗi do key hết quota / bị rate limit / provider quá tải → nên chuyển sang key khác.
 */
function theme_ai_is_limit_error($error): bool
{
    if (!is_wp_error($error)) {
        return false;
    }

    $status = (int) (((array) $error->get_error_data())['status'] ?? 0);
    if ($status === 429 || $status >= 500) {
        return true;
    }

    return in_array($status, [400, 402, 403], true)
        && (bool) preg_match('/quota|rate.?limit|exhausted|billing|credit balance|insufficient/i', $error->get_error_message());
}

function theme_ai_cooldown_transient(array $entry): string
{
    return 'theme_ai_cd_' . md5($entry['provider'] . '|' . $entry['api_key']);
}

/**
 * Gọi AI có fallback: key bị limit → đánh dấu nghỉ một lúc (transient) và thử key/provider kế tiếp.
 * Key đang nghỉ được bỏ qua ở các request sau để không tốn thêm 1 lượt gọi hỏng;
 * nếu mọi key đều đang nghỉ thì vẫn thử lại toàn bộ.
 *
 * @param callable $call  fn(string $provider, string $model, string $api_key): string|WP_Error
 * @param array|null $used Nhận entry đã trả lời thành công (provider/model).
 * @return string|WP_Error
 */
function theme_ai_call_with_fallback(string $provider, string $model, callable $call, ?array &$used = null)
{
    $chain = theme_ai_fallback_chain($provider, $model);
    if (!$chain) {
        return $call(theme_ai_resolve_provider($provider), $model, ''); // trả lỗi thiếu key chuẩn
    }

    $ready = array_values(array_filter($chain, static function (array $entry): bool {
        return !get_transient(theme_ai_cooldown_transient($entry));
    }));
    $chain = $ready ?: $chain;

    $error = null;
    foreach ($chain as $entry) {
        $result = $call($entry['provider'], (string) $entry['model'], $entry['api_key']);
        if (!is_wp_error($result)) {
            $used = $entry;
            unset($used['api_key']);
            return $result;
        }

        $error = $result;
        if ($result->get_error_code() === 'theme_ai_qwen_unsupported_document') {
            continue; // provider không đọc được loại tập tin này → thử provider kế tiếp, không cần cooldown
        }
        if (!theme_ai_is_limit_error($result)) {
            return $result; // lỗi nội dung/cấu hình → đổi key cũng không giải quyết
        }

        set_transient(
            theme_ai_cooldown_transient($entry),
            1,
            (int) apply_filters('theme_ai_limit_cooldown', 5 * MINUTE_IN_SECONDS, $entry, $result)
        );
    }

    if (!theme_ai_is_limit_error($error)) {
        return $error;
    }

    return new WP_Error(
        'theme_ai_all_limited',
        'Tất cả API key AI đang bị giới hạn, thử lại sau ít phút. (' . $error->get_error_message() . ')',
        $error->get_error_data()
    );
}

/**
 * Entry point cho feature: $cfg = ['provider' => ..., 'model' => ..., 'pinned' => bool].
 * pinned = feature tự chọn chính xác provider (constant riêng / setting riêng) → gọi đúng provider đó,
 * không fallback. Còn lại → theme_ai_call_with_fallback().
 *
 * @param callable $call  fn(string $provider, string $model, string $api_key): string|WP_Error
 *                        ($api_key rỗng = key mặc định của provider)
 * @return string|WP_Error
 */
function theme_ai_feature_call(array $cfg, callable $call, ?array &$used = null)
{
    $provider = (string) ($cfg['provider'] ?? 'auto');
    $model    = (string) ($cfg['model'] ?? '');

    if (!empty($cfg['pinned'])) {
        $provider = theme_ai_resolve_provider($provider);
        $used     = ['provider' => $provider, 'model' => $model];
        return $call($provider, $model, '');
    }

    return theme_ai_call_with_fallback($provider, $model, $call, $used);
}

/**
 * Bóc JSON object đầu tiên từ text AI trả về (chịu được ```json fence, chú thích thừa).
 *
 * @return array|WP_Error
 */
function theme_ai_parse_json_object(string $text)
{
    $text = trim($text);
    // Bỏ code fence nếu có.
    $text = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $text);

    $start = strpos($text, '{');
    $end   = strrpos($text, '}');
    if ($start === false || $end === false || $end <= $start) {
        return new WP_Error(
            'theme_ai_bad_json',
            $start !== false ? 'AI trả về JSON bị cắt giữa chừng (vượt giới hạn độ dài), thử lại.' : 'AI không trả về JSON hợp lệ.'
        );
    }

    $json    = substr($text, $start, $end - $start + 1);
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        // Model hay xuống dòng/tab thật bên trong chuỗi (nội dung nhiều đoạn) → escape rồi thử lại.
        $decoded = json_decode(theme_ai_escape_json_string_controls($json), true);
    }
    if (!is_array($decoded)) {
        return new WP_Error('theme_ai_bad_json', 'AI không trả về JSON hợp lệ.');
    }

    return $decoded;
}

/**
 * Escape ký tự điều khiển (\n, \r, \t...) nằm TRONG chuỗi JSON; giữ nguyên whitespace giữa các token.
 */
function theme_ai_escape_json_string_controls(string $json): string
{
    $out       = '';
    $in_string = false;
    $escaped   = false;
    $len       = strlen($json);
    for ($i = 0; $i < $len; $i++) {
        $ch = $json[$i];
        if (!$in_string) {
            $in_string = $ch === '"';
            $out      .= $ch;
            continue;
        }
        if ($escaped) {
            $escaped = false;
            $out    .= $ch;
            continue;
        }
        if ($ch === '\\') {
            $escaped = true;
        } elseif ($ch === '"') {
            $in_string = false;
        } elseif (ord($ch) < 0x20) {
            $map  = ["\n" => '\n', "\r" => '\r', "\t" => '\t'];
            $out .= $map[$ch] ?? sprintf('\u%04x', ord($ch));
            continue;
        }
        $out .= $ch;
    }

    return $out;
}
