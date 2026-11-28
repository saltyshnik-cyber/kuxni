<?php
declare(strict_types=1);

/**
 * Приём заявки с форм сайта.
 * Всегда отвечает JSON (кроме обычной отправки формы браузером — там редирект).
 */
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require __DIR__ . '/../config.php';

const SUCCESS_MESSAGE = 'Спасибо! Заявка принята, скоро свяжемся с вами';
const FAIL_MESSAGE    = 'Не удалось отправить заявку. Позвоните нам или напишите в WhatsApp.';

/** Любое необработанное исключение/ошибка — валидный JSON, а не пустая 500-я страница. */
set_exception_handler(static function (Throwable $error): void {
    error_log('Mebels.krd api/submit: ' . $error->getMessage()
        . ' в ' . $error->getFile() . ':' . $error->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode(
        ['ok' => false, 'message' => FAIL_MESSAGE, 'errors' => []],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
});

function respond(bool $ok, string $message, int $code = 200, bool $ajax = true, array $errors = []): never
{
    if (!$ajax) {
        redirect('/index.php?sent=' . ($ok ? '1' : '0') . '#lead');
    }

    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    echo json_encode(
        ['ok' => $ok, 'message' => $message, 'errors' => $errors],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

/** fetch() присылает широкий Accept, обычная отправка формы — text/html. */
function is_ajax_request(): bool
{
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        return true;
    }
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    if (str_contains($accept, 'application/json')) {
        return true;
    }

    return $accept !== '' && !str_contains($accept, 'text/html');
}

function request_input(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return [];
    }
    if ($_POST !== []) {
        return $_POST;
    }

    $raw = (string)file_get_contents('php://input');
    if ($raw === '') {
        return [];
    }
    $json = json_decode($raw, true);

    return is_array($json) ? $json : [];
}

$isAjax = is_ajax_request();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    respond(false, 'Метод не поддерживается.', 405, $isAjax);
}

$input = request_input();

// CSRF проверяем, если форма его прислала (страница была получена с сайта).
// Для прямых API-запросов без поля остаются ловушка и лимит по IP.
if (array_key_exists('csrf', $input) && !csrf_ok((string)$input['csrf'])) {
    respond(false, 'Страница устарела — обновите её и отправьте форму заново.', 419, $isAjax);
}

// Ловушка для ботов: скрытое поле должно остаться пустым.
if (trim((string)($input['company'] ?? $input['website'] ?? '')) !== '') {
    respond(true, SUCCESS_MESSAGE, 200, $isAjax);
}

$name    = trim((string)($input['name'] ?? ''));
$phone   = trim((string)($input['phone'] ?? ''));
$service = trim((string)($input['service'] ?? ''));
$comment = trim((string)($input['comment'] ?? $input['message'] ?? ''));
$source  = trim((string)($input['source'] ?? ''));

$name    = mb_substr(preg_replace('/\s+/u', ' ', $name) ?? $name, 0, 80);
$phone   = mb_substr($phone, 0, 40);
$service = mb_substr($service, 0, 80);
$comment = mb_substr(preg_replace('/[^\P{C}\n]+/u', '', $comment) ?? $comment, 0, 1000);
$source  = mb_substr(preg_replace('/\s+/u', ' ', $source) ?? $source, 0, 120);

$errors = [];
if (mb_strlen($name) < 2) {
    $errors['name'] = 'Укажите имя — хотя бы 2 символа.';
}
if (!phone_ok($phone)) {
    $errors['phone'] = 'Проверьте номер: нужно 10–15 цифр.';
}
if ($errors !== []) {
    respond(false, (string)reset($errors), 422, $isAjax, $errors);
}

$ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
$ip = trim((string)explode(',', $ip)[0]);

try {
    $tooMany = leads_from_ip($ip) >= 5;
} catch (Throwable $exception) {
    error_log('Mebels.krd api/submit: лимит заявок не проверен — ' . $exception->getMessage());
    $tooMany = false;
}

if ($tooMany) {
    respond(false, 'Слишком много заявок с этого адреса. Позвоните нам напрямую.', 429, $isAjax);
}

$lead = [
    'id'         => bin2hex(random_bytes(8)),
    'name'       => $name,
    'phone'      => $phone,
    'service'    => $service,
    'comment'    => $comment,
    'source'     => $source,
    'status'     => 'new',
    'ip'         => $ip,
    'created_at' => date('Y-m-d H:i:s'),
];

// Сначала сохраняем: заявка не потеряется, даже если уведомления не дойдут.
try {
    add_lead($lead);
} catch (Throwable $exception) {
    error_log('Mebels.krd api/submit: не удалось записать заявку — ' . $exception->getMessage());
    respond(false, 'Не удалось сохранить заявку. Позвоните нам или напишите в WhatsApp.', 500, $isAjax);
}

$telegramSent = false;
$mailSent     = false;

try {
    $telegramSent = send_lead_telegram($lead);
} catch (Throwable $exception) {
    error_log('Mebels.krd api/submit: Telegram — ' . $exception->getMessage());
}

try {
    $mailSent = send_lead_mail($lead);
} catch (Throwable $exception) {
    error_log('Mebels.krd api/submit: почта — ' . $exception->getMessage());
}

if (!$telegramSent && !$mailSent) {
    error_log('Mebels.krd: заявка ' . $lead['id'] . ' сохранена в data/leads.json, но уведомления не отправились.');
}

respond(true, SUCCESS_MESSAGE, 200, $isAjax);
