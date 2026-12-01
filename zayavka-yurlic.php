<?php
/* Заявки юрлиц со страницы /zakaz-pizzy-dlya-yurlic/.
   Заявка уходит в группу заявок в Телеграме и сохраняется в orders/corp.log
   (папка orders/ не попадает в Git и не перезаписывается деплоем). */

require dirname(__FILE__) . '/lib.php';

header('Content-Type: application/json; charset=utf-8');

function fr_out($code, $arr) {
    http_response_code($code);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fr_out(405, array('ok' => false, 'error' => 'method'));
}

/* не чаще одной заявки в 30 секунд с одного адреса */
$ip   = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'x';
$lock = sys_get_temp_dir() . '/pzcorp_' . md5($ip);
if (file_exists($lock) && (time() - filemtime($lock)) < 30) {
    fr_out(429, array('ok' => false, 'error' => 'too_fast'));
}

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) { $data = $_POST; }

function fr_clean($d, $k, $max) {
    $v = isset($d[$k]) && is_string($d[$k]) ? $d[$k] : '';
    $v = str_replace(array('<', '>'), '', strip_tags($v));
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $v)), 0, $max);
}

/* скрытое поле-ловушка: люди его не видят, боты заполняют */
if (fr_clean($data, 'website', 100) !== '') {
    fr_out(200, array('ok' => true));
}

$name    = fr_clean($data, 'name', 80);
$phone   = fr_clean($data, 'phone', 30);
$comment = fr_clean($data, 'comment', 600);

if ($name === '' || strlen(preg_replace('/\D/', '', $phone)) < 10) {
    fr_out(400, array('ok' => false, 'error' => 'no_contact'));
}
@touch($lock);

$h = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };

$text = "🏢 <b>Заявка от юрлица</b>\n\n"
      . 'Имя: <b>' . $h($name) . "</b>\n"
      . 'Телефон: ' . $h($phone) . "\n"
      . ($comment !== '' ? "\nКомментарий: " . $h($comment) . "\n" : '')
      . "\n" . date('d.m.Y H:i') . ' · ' . $SITE . '/zakaz-pizzy-dlya-yurlic/';

@file_put_contents(
    $DIR . '/corp.log',
    json_encode(array('t' => time(), 'name' => $name, 'phone' => $phone, 'comment' => $comment), JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND
);

/* группа заявок t.me/c/4343764414, тема «Юрлица» (548); можно переопределить в config.local.php */
lead_send($text,
    !empty($CORP_CHAT) ? $CORP_CHAT : '-1004343764414',
    isset($CORP_THREAD) ? (string)$CORP_THREAD : '548');

fr_out(200, array('ok' => true));
