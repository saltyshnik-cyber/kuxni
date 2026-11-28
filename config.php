<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

/* ---------- Настройки ---------- */
const SITE_NAME      = 'Mebels.krd';
const ADMIN_PASSWORD = 'admin123';                  // смените на хостинге
const ADMIN_EMAIL    = 'kzotova84@mail.ru';         // куда приходят заявки
const MAIL_FROM      = '';                          // пусто — возьмётся домен сайта
const MAIL_FROM_NAME = 'Mebels.krd';

const APP_ROOT     = __DIR__;
const DATA_DIR     = APP_ROOT . '/data';
const UPLOADS_DIR  = APP_ROOT . '/uploads';
const CONTENT_FILE = DATA_DIR . '/content.json';
const LEADS_FILE   = DATA_DIR . '/leads.json';
const SETTINGS_FILE = DATA_DIR . '/settings.php';

/** Telegram-уведомления: можно задать здесь или во вкладке «Настройки» админки (она приоритетнее). */
const TELEGRAM_BOT_TOKEN = '';
const TELEGRAM_CHAT_ID   = '';

/**
 * SMTP для писем о заявках. Если в админке задан пароль, письма уходят через
 * ssl://smtp.spaceweb.ru:465 с авторизацией (так Mail.ru их принимает),
 * иначе используется обычная mail().
 */
const SMTP_HOST = 'smtp.spaceweb.ru';
const SMTP_PORT = '465';
const SMTP_PASS = '';

/** .jfif — тот же JPEG, просто другое расширение. */
const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'jfif', 'png', 'webp'];

const LEAD_STATUSES = [
    'new'    => 'Новая',
    'inwork' => 'В работе',
    'done'   => 'Завершена',
];

/** Слоты фотографий: ключ => подпись (плоский список, используется сайтом). */
const PHOTO_SLOTS = [
    'hero' => 'Главный экран',
    'g1'   => 'Работы — 1',
    'g2'   => 'Работы — 2',
    'g3'   => 'Работы — 3',
    'g4'   => 'Работы — 4',
    'g5'   => 'Работы — 5',
    'k1'   => 'Кухни — большая',
    'k2'   => 'Кухни — 2',
    'k3'   => 'Кухни — 3',
];

/** Блоки сайта для админки: заголовок, подсказка по пропорциям, слоты. */
const PHOTO_GROUPS = [
    [
        'title' => '1. Главный экран (Hero)',
        'hint'  => 'Вертикальное или квадратное, 4:5 (например 1200×1500). Кухня по центру кадра.',
        'slots' => ['hero'],
    ],
    [
        'title' => '2. Каталог / Наши работы',
        'hint'  => 'Вертикальные, 4:5 (например 1000×1250). Листаются в галерее вбок.',
        'slots' => ['g1', 'g2', 'g3', 'g4', 'g5'],
    ],
    [
        'title' => '3. Кухни и цены',
        'hint'  => 'Большое фото 4:5, остальные 3:2 (например 1200×800). Показываются сеткой.',
        'slots' => ['k1', 'k2', 'k3'],
    ],
];

/* ---------- Базовые помощники ---------- */

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function ensure_data_dir(): void
{
    foreach ([DATA_DIR, UPLOADS_DIR] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Не удалось создать папку ' . basename($dir));
        }
    }
    if (!is_file(LEADS_FILE)) {
        @file_put_contents(LEADS_FILE, "[]\n", LOCK_EX);
    }
}

function phone_ok(string $phone): bool
{
    $digits = preg_replace('/\D+/', '', $phone);

    return $digits !== null && mb_strlen($digits) >= 10 && mb_strlen($digits) <= 15;
}

/* ---------- CSRF и сессия ---------- */

function start_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }

    return $_SESSION['csrf'];
}

function csrf_ok(?string $token): bool
{
    start_session();

    return is_string($token) && $token !== '' && !empty($_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $token);
}

/* ---------- Контент ---------- */

function content(): array
{
    $raw  = @file_get_contents(CONTENT_FILE);
    $data = $raw === false ? null : json_decode($raw, true);

    if (!is_array($data)) {
        http_response_code(500);
        exit('data/content.json не найден или повреждён.');
    }

    return $data;
}

function save_content(array $data): bool
{
    ensure_data_dir();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

    return $json !== false && @file_put_contents(CONTENT_FILE, $json . "\n", LOCK_EX) !== false;
}

/** Путь вида "hero.title" -> значение (или '' если нет). */
function get_path(array $data, string $path): mixed
{
    foreach (explode('.', $path) as $key) {
        if (!is_array($data) || !array_key_exists($key, $data)) {
            return '';
        }
        $data = $data[$key];
    }

    return $data;
}

function set_path(array &$data, string $path, mixed $value): void
{
    $keys = explode('.', $path);
    $last = (string)array_pop($keys);
    $ref  = &$data;

    foreach ($keys as $key) {
        if (!isset($ref[$key]) || !is_array($ref[$key])) {
            $ref[$key] = [];
        }
        $ref = &$ref[$key];
    }

    $ref[$last] = $value;
}

/** Строки «поле | поле» -> список записей. */
function lines_to_items(string $text, array $keys): array
{
    $items = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = array_map('trim', explode('|', $line, count($keys)));
        $item  = [];
        foreach ($keys as $index => $key) {
            $item[$key] = $parts[$index] ?? '';
        }
        $items[] = $item;
    }

    return $items;
}

function items_to_lines(array $items, array $keys): string
{
    $lines = [];
    foreach ($items as $item) {
        $row = [];
        foreach ($keys as $key) {
            $row[] = (string)($item[$key] ?? '');
        }
        $lines[] = implode(' | ', $row);
    }

    return implode("\n", $lines);
}

function plain_lines(string $text): array
{
    $lines = array_map('trim', preg_split('/\R/u', $text) ?: []);

    return array_values(array_filter($lines, static fn(string $line): bool => $line !== ''));
}

/* ---------- Заявки ---------- */

function leads(): array
{
    if (!is_file(LEADS_FILE)) {
        return [];
    }
    $data = json_decode((string)@file_get_contents(LEADS_FILE), true);

    return is_array($data) ? $data : [];
}

function save_leads(array $leads): void
{
    ensure_data_dir();
    $json = json_encode($leads, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $handle = fopen(LEADS_FILE, 'c+');
    if ($handle === false || $json === false) {
        throw new RuntimeException('Не удалось записать data/leads.json');
    }
    flock($handle, LOCK_EX);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, $json . "\n");
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
}

function add_lead(array $lead): void
{
    $leads = leads();
    array_unshift($leads, $lead);
    save_leads(array_slice($leads, 0, 5000));
}

function update_lead_status(string $id, string $status): void
{
    if (!isset(LEAD_STATUSES[$status])) {
        return;
    }
    $leads = leads();
    foreach ($leads as &$lead) {
        if (($lead['id'] ?? '') === $id) {
            $lead['status']     = $status;
            $lead['updated_at'] = date('Y-m-d H:i:s');
            break;
        }
    }
    unset($lead);
    save_leads($leads);
}

function delete_lead(string $id): void
{
    save_leads(array_values(array_filter(
        leads(),
        static fn(array $lead): bool => ($lead['id'] ?? '') !== $id
    )));
}

function leads_from_ip(string $ip, int $seconds = 3600): int
{
    $limit = time() - $seconds;
    $count = 0;
    foreach (leads() as $lead) {
        if (($lead['ip'] ?? '') !== $ip) {
            continue;
        }
        if (strtotime((string)($lead['created_at'] ?? '')) > $limit) {
            $count++;
        }
    }

    return $count;
}

/** Кому слать заявки: адрес из «Настроек», иначе ADMIN_EMAIL. '' — адрес не задан или неверен. */
function lead_recipient(): string
{
    $email = trim(app_settings()['lead_email']);
    if ($email === '') {
        $email = trim((string)ADMIN_EMAIL);
    }

    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
}

function mail_from_address(): string
{
    $settings = app_settings();

    if ($settings['mail_from'] !== '' && filter_var($settings['mail_from'], FILTER_VALIDATE_EMAIL) !== false) {
        return $settings['mail_from'];
    }
    if (MAIL_FROM !== '' && filter_var(MAIL_FROM, FILTER_VALIDATE_EMAIL) !== false) {
        return MAIL_FROM;
    }

    $host = preg_replace('/[^a-z0-9.-]/i', '', (string)preg_replace('/^www\./', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')));
    if ($host === null || $host === '') {
        $host = 'localhost';
    }

    return 'no-reply@' . $host;
}

/** Параметры SMTP. Пустой пароль — SMTP выключен, письма идут через mail(). */
function smtp_settings(): array
{
    $settings = app_settings();

    $host = trim($settings['smtp_host']);
    if ($host === '') {
        $host = SMTP_HOST;
    }
    $port = (int)$settings['smtp_port'];
    if ($port < 1 || $port > 65535) {
        $port = 465;
    }

    return [
        'host' => $host,
        'port' => $port,
        'user' => trim($settings['mail_from']),
        'pass' => $settings['smtp_pass'],
        'from' => trim($settings['mail_from']),
    ];
}

function smtp_configured(): bool
{
    $smtp = smtp_settings();

    return $smtp['pass'] !== ''
        && $smtp['user'] !== ''
        && filter_var($smtp['user'], FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Отправка через SMTP по сокету, без Composer-библиотек.
 * SSL сразу для порта 465, STARTTLS — для 587.
 *
 * @param string[] $headers Заголовки письма вместе с Subject.
 * @return array{ok: bool, error: string} error — понятный ответ сервера для админки.
 */
function smtp_send(string $to, array $headers, string $body): array
{
    $smtp = smtp_settings();

    if ($smtp['pass'] === '' || $smtp['user'] === '') {
        return ['ok' => false, 'error' => 'SMTP не настроен: нужны Email отправителя и пароль.'];
    }
    if (filter_var($smtp['user'], FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'error' => 'Email отправителя для SMTP указан неверно.'];
    }

    $ssl     = $smtp['port'] === 465;
    $remote  = ($ssl ? 'ssl://' : 'tcp://') . $smtp['host'] . ':' . $smtp['port'];
    $context = stream_context_create([
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'SNI_enabled'      => true,
        ],
    ]);

    $errno  = 0;
    $errstr = '';
    $socket = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        return [
            'ok'    => false,
            'error' => 'Не удалось подключиться к ' . $remote . ': ' . ($errstr !== '' ? $errstr : 'код ' . $errno),
        ];
    }
    stream_set_timeout($socket, 12);

    $write = static function (string $line) use ($socket): void {
        @fwrite($socket, $line . "\r\n");
    };

    $read = static function () use ($socket): array {
        $code  = 0;
        $lines = [];
        while (($line = fgets($socket, 1024)) !== false) {
            $line    = rtrim($line, "\r\n");
            $lines[] = $line;
            if (preg_match('/^(\d{3})([ -]?)/', $line, $match) === 1) {
                $code = (int)$match[1];
                if (($match[2] ?? '') !== '-') {
                    break;
                }
            } else {
                break;
            }
        }

        return [
            'code' => $code,
            'text' => $lines === [] ? '(сервер не ответил)' : implode(' ', $lines),
        ];
    };

    $fail = static function (string $message) use ($socket): array {
        @fclose($socket);

        return ['ok' => false, 'error' => $message];
    };

    $greeting = $read();
    if ($greeting['code'] !== 220) {
        return $fail('SMTP-сервер не поприветствовал: ' . $greeting['text']);
    }

    $hello = 'EHLO localhost';
    $write($hello);
    $response = $read();
    if ($response['code'] !== 250) {
        $write('HELO localhost');
        $response = $read();
        if ($response['code'] !== 250) {
            return $fail('HELO отклонён: ' . $response['text']);
        }
    }

    if (!$ssl && $smtp['port'] === 587) {
        $write('STARTTLS');
        $tls = $read();
        if ($tls['code'] !== 220) {
            return $fail('STARTTLS отклонён: ' . $tls['text']);
        }
        if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            return $fail('Не удалось установить TLS после STARTTLS.');
        }
        $write($hello);
        $response = $read();
        if ($response['code'] !== 250) {
            return $fail('EHLO после STARTTLS отклонён: ' . $response['text']);
        }
    }

    // AUTH LOGIN, при отказе — AUTH PLAIN.
    $write('AUTH LOGIN');
    $auth = $read();

    if ($auth['code'] === 334) {
        $write(base64_encode($smtp['user']));
        $login = $read();
        if ($login['code'] !== 334) {
            return $fail('Авторизация SMTP (логин): ' . $login['text']);
        }
        $write(base64_encode($smtp['pass']));
        $password = $read();
        if ($password['code'] !== 235) {
            return $fail('Авторизация SMTP (пароль): ' . $password['text']);
        }
    } else {
        $write('AUTH PLAIN ' . base64_encode("\0" . $smtp['user'] . "\0" . $smtp['pass']));
        $plain = $read();
        if ($plain['code'] !== 235) {
            return $fail('Сервер не принял AUTH: ' . $plain['text']);
        }
    }

    $write('MAIL FROM:<' . $smtp['from'] . '>');
    $mailFrom = $read();
    if ($mailFrom['code'] !== 250) {
        return $fail('MAIL FROM отклонён: ' . $mailFrom['text']);
    }

    $write('RCPT TO:<' . $to . '>');
    $rcpt = $read();
    if ($rcpt['code'] !== 250 && $rcpt['code'] !== 251) {
        return $fail('RCPT TO отклонён: ' . $rcpt['text']);
    }

    $write('DATA');
    $data = $read();
    if ($data['code'] !== 354) {
        return $fail('DATA отклонён: ' . $data['text']);
    }

    $normalized = str_replace(["\r\n", "\r"], "\n", $body);
    $normalized = str_replace("\n", "\r\n", $normalized);
    $normalized = (string)preg_replace('/^\./m', '..', $normalized);

    $write(implode("\r\n", $headers) . "\r\n\r\n" . $normalized . "\r\n.");
    $sent = $read();
    if ($sent['code'] !== 250) {
        return $fail('Письмо не принято: ' . $sent['text']);
    }

    $write('QUIT');
    $read();
    @fclose($socket);

    return ['ok' => true, 'error' => ''];
}

function lead_mail_subject(): string
{
    return '=?UTF-8?B?' . base64_encode('Заявка с сайта ' . SITE_NAME) . '?=';
}

function lead_mail_body(array $lead): string
{
    $service = (string)($lead['service'] ?? '');
    $comment = (string)($lead['comment'] ?? '');
    $source  = (string)($lead['source'] ?? '');

    $body = "Новая заявка с сайта\n\n"
        . 'Имя: ' . ($lead['name'] ?? '—') . "\n"
        . 'Телефон: ' . ($lead['phone'] ?? '—') . "\n"
        . 'Услуга: ' . ($service !== '' ? $service : '—') . "\n"
        . 'Комментарий: ' . ($comment !== '' ? $comment : '—') . "\n";

    if ($source !== '') {
        $body .= 'Источник: ' . $source . "\n";
    }

    return $body
        . 'Дата: ' . ($lead['created_at'] ?? date('Y-m-d H:i:s')) . "\n"
        . 'IP: ' . ($lead['ip'] ?? '—') . "\n";
}

/**
 * @return string[]
 */
function lead_mail_headers(string $from, string $to, bool $withSubject): array
{
    $name   = '=?UTF-8?B?' . base64_encode(MAIL_FROM_NAME) . '?=';
    $domain = strrchr($from, '@');
    $domain = $domain !== false ? substr($domain, 1) : 'localhost';

    $headers = [
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . $domain . '>',
        'From: ' . $name . ' <' . $from . '>',
        'To: <' . $to . '>',
        'Reply-To: ' . $from,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'X-Mailer: PHP/' . PHP_VERSION,
    ];

    if ($withSubject) {
        $headers[] = 'Subject: ' . lead_mail_subject();
    }

    return $headers;
}

/**
 * Письмо о заявке: SMTP при заданном пароле, иначе mail() с From и флагом -f.
 * При сбое SMTP — фоллбэк на mail(), если он разрешён.
 * Исключений не бросает: заявка к этому моменту уже сохранена в data/leads.json.
 *
 * @return array{ok: bool, transport: string, error: string, to: string}
 */
function send_lead_mail_detailed(array $lead, bool $allowFallback = true): array
{
    $to = lead_recipient();
    if ($to === '') {
        error_log('Mebels.krd: адрес получателя заявок пуст или неверен — письмо не отправлено.');

        return ['ok' => false, 'transport' => 'none', 'error' => 'Адрес получателя не задан или неверен.', 'to' => ''];
    }

    $from      = mail_from_address();
    $subject   = lead_mail_subject();
    $body      = lead_mail_body($lead);
    $smtpError = '';

    if (smtp_configured()) {
        $result = smtp_send($to, lead_mail_headers($from, $to, true), $body);
        if ($result['ok']) {
            return ['ok' => true, 'transport' => 'smtp', 'error' => '', 'to' => $to];
        }

        $smtpError = $result['error'];
        error_log('Mebels.krd: SMTP не отправил письмо о заявке ' . ($lead['id'] ?? '') . ': ' . $smtpError);

        if (!$allowFallback) {
            return ['ok' => false, 'transport' => 'smtp', 'error' => $smtpError, 'to' => $to];
        }
    }

    $sent = @mail($to, $subject, $body, implode("\r\n", lead_mail_headers($from, $to, false)), '-f' . $from);

    if ($sent) {
        return ['ok' => true, 'transport' => 'mail', 'error' => $smtpError, 'to' => $to];
    }

    $error = $smtpError !== '' ? $smtpError . ' | mail(): письмо не отправлено' : 'mail() не смог отправить письмо.';
    error_log('Mebels.krd: ' . $error . ' (заявка ' . ($lead['id'] ?? '') . ', получатель ' . $to . ')');

    return ['ok' => false, 'transport' => 'mail', 'error' => $error, 'to' => $to];
}

function send_lead_mail(array $lead): bool
{
    return send_lead_mail_detailed($lead)['ok'];
}

/* ---------- Настройки приложения (Telegram и почта) ---------- */

/**
 * Каналы уведомлений. Значения из data/settings.php (вкладка «Настройки»)
 * приоритетнее констант в этом файле; пустое значение в файле отключает канал
 * (для почты пустой адрес означает «писать на ADMIN_EMAIL из config.php»).
 *
 * @return array{
 *     telegram_bot_token: string, telegram_chat_id: string,
 *     lead_email: string, mail_from: string,
 *     smtp_host: string, smtp_port: string, smtp_pass: string
 * }
 */
function app_settings(bool $reload = false): array
{
    static $settings = null;
    if ($settings !== null && !$reload) {
        return $settings;
    }
    $settings = [
        'telegram_bot_token' => trim((string)TELEGRAM_BOT_TOKEN),
        'telegram_chat_id'   => trim((string)TELEGRAM_CHAT_ID),
        'lead_email'         => trim((string)ADMIN_EMAIL),
        'mail_from'          => trim((string)MAIL_FROM),
        'smtp_host'          => trim((string)SMTP_HOST),
        'smtp_port'          => trim((string)SMTP_PORT),
        'smtp_pass'          => trim((string)SMTP_PASS),
    ];

    if (!is_file(SETTINGS_FILE)) {
        return $settings;
    }

    $saved = @include SETTINGS_FILE;
    if (!is_array($saved)) {
        error_log('Mebels.krd: data/settings.php не вернул массив — использую константы config.php.');

        return $settings;
    }

    foreach (array_keys($settings) as $key) {
        if (array_key_exists($key, $saved)) {
            $settings[$key] = trim((string)$saved[$key]);
        }
    }

    return $settings;
}

/** Записывает data/settings.php как PHP-файл, возвращающий массив. */
function save_app_settings(array $values): bool
{
    ensure_data_dir();

    $settings = app_settings();
    foreach (array_keys($settings) as $key) {
        if (array_key_exists($key, $values)) {
            $settings[$key] = trim((string)$values[$key]);
        }
    }

    $php = "<?php\n"
        . "// Сгенерировано админкой " . date('Y-m-d H:i:s') . ". Файл не для публикации.\n"
        . "return [\n";
    foreach ($settings as $key => $value) {
        $php .= '    ' . var_export($key, true) . ' => ' . var_export($value, true) . ",\n";
    }
    $php .= "];\n";

    if (@file_put_contents(SETTINGS_FILE, $php, LOCK_EX) === false) {
        return false;
    }
    @chmod(SETTINGS_FILE, 0640);

    // Сбрасываем кэш, чтобы flash-сообщение и проверки видели новые значения сразу.
    app_settings(true);

    return true;
}

/** Отправка текста в чат через Bot API. false — не настроено, сеть или API не ответили ok. */
function telegram_send_message(string $token, string $chatId, string $text): bool
{
    $token  = trim($token);
    $chatId = trim($chatId);

    if ($chatId === '' || !preg_match('/^\d{5,}:[A-Za-z0-9_-]{20,}$/', $token)) {
        error_log('Mebels.krd: Telegram-токен или chat_id пустые либо неверного формата.');

        return false;
    }

    $url  = 'https://api.telegram.org/bot' . $token . '/sendMessage';
    $body = http_build_query([
        'chat_id'                  => $chatId,
        'text'                     => $text,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => 'true',
    ]);

    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle === false) {
            return false;
        }
        curl_setopt_array($handle, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $response = (string)curl_exec($handle);
        $status   = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error    = (string)curl_error($handle);
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
        if ($status !== 200) {
            error_log('Mebels.krd: Telegram HTTP ' . $status . ' — ' . ($error !== '' ? $error : mb_substr($response, 0, 300)));

            return false;
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content'       => $body,
                'timeout'       => 8,
                'ignore_errors' => true,
            ],
        ]);
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            error_log('Mebels.krd: Telegram недоступен (нет curl и file_get_contents не смог).');

            return false;
        }
    }

    $decoded = json_decode((string)$response, true);
    if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
        error_log('Mebels.krd: Telegram ответил ошибкой — ' . mb_substr((string)$response, 0, 300));

        return false;
    }

    return true;
}

/** Уведомление о заявке в Telegram. Никогда не бросает исключений. */
function send_lead_telegram(array $lead): bool
{
    $settings = app_settings();
    $token    = $settings['telegram_bot_token'];
    $chatId   = $settings['telegram_chat_id'];

    if ($token === '' || $chatId === '') {
        error_log('Mebels.krd: Telegram не настроен — заполните вкладку «Настройки» в админке.');

        return false;
    }

    $lines = [
        '<b>Новая заявка с сайта ' . e(SITE_NAME) . '</b>',
        'Имя: ' . e((string)($lead['name'] ?? '—')),
        'Телефон: ' . e((string)($lead['phone'] ?? '—')),
    ];

    $service = (string)($lead['service'] ?? '');
    if ($service !== '') {
        $lines[] = 'Услуга: ' . e($service);
    }

    $comment = (string)($lead['comment'] ?? '');
    if ($comment !== '') {
        $lines[] = 'Комментарий: ' . e($comment);
    }

    $lines[] = 'Дата: ' . e((string)($lead['created_at'] ?? date('Y-m-d H:i:s')));

    $ip = (string)($lead['ip'] ?? '');
    if ($ip !== '') {
        $lines[] = 'IP: ' . e($ip);
    }

    try {
        return telegram_send_message($token, $chatId, implode("\n", $lines));
    } catch (Throwable $exception) {
        error_log('Mebels.krd: сбой отправки в Telegram — ' . $exception->getMessage());

        return false;
    }
}

/* ---------- Фотографии ---------- */

function upload_files(): array
{
    $files = [];
    foreach (glob(UPLOADS_DIR . '/*') ?: [] as $file) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (in_array($ext, IMAGE_EXTENSIONS, true)) {
            $files[] = 'uploads/' . basename($file);
        }
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);

    return $files;
}

/**
 * Раскладка фото по слотам без повторов: приоритет у выбора из админки,
 * свободные слоты занимают ещё не использованные файлы из uploads/.
 */
function page_photos(array $content): array
{
    $chosen = is_array($content['photos'] ?? null) ? $content['photos'] : [];
    $result = [];
    $used   = [];

    foreach (array_keys(PHOTO_SLOTS) as $slot) {
        $path = (string)($chosen[$slot] ?? '');
        if ($path !== '' && is_safe_upload_path($path) && !isset($used[$path])) {
            $result[$slot] = $path;
            $used[$path]   = true;
            continue;
        }
        $result[$slot] = '';
    }

    $free = array_values(array_filter(
        upload_files(),
        static fn(string $file): bool => !isset($used[$file])
    ));

    foreach (array_keys(PHOTO_SLOTS) as $slot) {
        if ($result[$slot] !== '') {
            continue;
        }
        $path = array_shift($free);
        if ($path === null) {
            break;
        }
        $result[$slot] = $path;
        $used[$path]   = true;
    }

    return $result;
}

function save_uploaded_image(array $file): ?string
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Файл не загрузился, попробуйте ещё раз.');
    }
    if (($file['size'] ?? 0) > 12 * 1024 * 1024) {
        throw new RuntimeException('Файл больше 12 МБ.');
    }

    $info = @getimagesize($file['tmp_name']);
    if ($info === false) {
        throw new RuntimeException('Это не изображение.');
    }

    $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!isset($extensions[$info[2]])) {
        throw new RuntimeException('Разрешены только JPG, PNG и WebP.');
    }

    ensure_data_dir();
    $name = 'photo-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $extensions[$info[2]];

    if (!move_uploaded_file($file['tmp_name'], UPLOADS_DIR . '/' . $name)) {
        throw new RuntimeException('Не удалось сохранить файл в uploads/.');
    }

    return 'uploads/' . $name;
}

function is_safe_upload_path(string $path): bool
{
    return $path !== ''
        && str_starts_with($path, 'uploads/')
        && basename($path) === substr($path, strlen('uploads/'))
        && is_file(APP_ROOT . '/' . $path);
}