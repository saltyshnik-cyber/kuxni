<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const LEADS_FILE = __DIR__ . '/data/leads.json';
const CONFIG_FILE = __DIR__ . '/config.local.php';

function respond($status, $ok, $message)
{
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function loadConfig()
{
    $file = is_file(CONFIG_FILE) ? require CONFIG_FILE : [];
    return [
        'token' => getenv('TELEGRAM_BOT_TOKEN') ?: ($file['TELEGRAM_BOT_TOKEN'] ?? ''),
        'chat_id' => getenv('TELEGRAM_CHAT_ID') ?: ($file['TELEGRAM_CHAT_ID'] ?? ''),
    ];
}

function readInput()
{
    if (!empty($_POST)) {
        return $_POST;
    }
    $json = json_decode((string) file_get_contents('php://input'), true);
    return is_array($json) ? $json : [];
}

function cleanText($value, $maxLength)
{
    $value = trim(preg_replace('/\s+/u', ' ', (string) $value));
    return mb_substr($value, 0, $maxLength);
}

function validate($input)
{
    $name = cleanText($input['name'] ?? '', 60);
    $phone = cleanText($input['phone'] ?? '', 30);
    $digits = preg_replace('/\D+/', '', $phone);

    if (mb_strlen($name) < 2) {
        return [null, 'Укажите имя (минимум 2 символа).'];
    }
    if (strlen($digits) < 10 || strlen($digits) > 15) {
        return [null, 'Укажите телефон полностью, например +7 900 000-00-00.'];
    }

    return [[
        'name' => $name,
        'phone' => $phone,
        'message' => cleanText($input['message'] ?? '', 1000),
        'source' => cleanText($input['source'] ?? '', 100),
    ], null];
}

function saveLead($lead)
{
    $dir = dirname(LEADS_FILE);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return false;
    }

    $handle = fopen(LEADS_FILE, 'c+');
    if (!$handle) {
        return false;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return false;
    }

    $leads = json_decode((string) stream_get_contents($handle), true);
    if (!is_array($leads)) {
        $leads = [];
    }
    $leads[] = $lead;

    ftruncate($handle, 0);
    rewind($handle);
    $written = fwrite($handle, json_encode($leads, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $written !== false;
}

function httpPost($url, $fields)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $response !== false && $status === 200;
    }

    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => 'Content-Type: application/x-www-form-urlencoded',
        'content' => http_build_query($fields),
        'timeout' => 8,
    ]]);
    return @file_get_contents($url, false, $context) !== false;
}

function notifyTelegram($lead, $config)
{
    if ($config['token'] === '' || $config['chat_id'] === '') {
        error_log('send.php: TELEGRAM_BOT_TOKEN или TELEGRAM_CHAT_ID не заданы');
        return false;
    }

    $esc = function ($text) {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    };
    $lines = [
        '<b>Новая заявка</b>',
        'Имя: ' . $esc($lead['name']),
        'Телефон: ' . $esc($lead['phone']),
    ];
    if ($lead['message'] !== '') {
        $lines[] = 'Сообщение: ' . $esc($lead['message']);
    }
    if ($lead['source'] !== '') {
        $lines[] = 'Форма: ' . $esc($lead['source']);
    }
    $lines[] = 'Время: ' . $lead['created_at'];

    $sent = httpPost(
        'https://api.telegram.org/bot' . $config['token'] . '/sendMessage',
        [
            'chat_id' => $config['chat_id'],
            'text' => implode("\n", $lines),
            'parse_mode' => 'HTML',
        ]
    );
    if (!$sent) {
        error_log('send.php: Telegram sendMessage не удался');
    }
    return $sent;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, false, 'Метод не поддерживается.');
}

$input = readInput();

if (!empty($input['website'])) {
    respond(200, true, 'Спасибо! Заявка принята, скоро свяжемся с вами');
}

list($lead, $error) = validate($input);
if ($error !== null) {
    respond(422, false, $error);
}

$lead['id'] = bin2hex(random_bytes(6));
$lead['created_at'] = date('Y-m-d H:i:s');

if (!saveLead($lead)) {
    respond(500, false, 'Не удалось сохранить заявку. Позвоните нам, пожалуйста.');
}

notifyTelegram($lead, loadConfig());

respond(200, true, 'Спасибо! Заявка принята, скоро свяжемся с вами');