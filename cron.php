<?php
/* Проверка непринятых заказов и утренняя сводка.
   Запускается планировщиком раз в минуту. */

require dirname(__FILE__) . '/lib.php';

$now = time();
$log = array();

/* не чаще раза в минуту, чтобы посетители не дёргали лишний раз */
$tick = $DIR . '/tick.txt';
if (!isset($_GET['force']) && file_exists($tick) && ($now - filemtime($tick)) < 55) {
    echo 'skip'; exit;
}
@touch($tick);

/* досылка сообщений, которые не ушли в Телеграм сразу */
tg_queue_flush();

/* ---------- непринятые заказы ---------- */

foreach (orders_all(300) as $o) {
    if ($o['status'] !== 'new') { continue; }
    /* предзаказ: напоминаем только после наступления его времени, а не ночью */
    $start = !empty($o['pre']) ? max((int)$o['pre'], (int)$o['created']) : (int)$o['created'];
    if ($now < $start) { continue; }
    $age = $now - $start;

    if ($age >= $WARN_2 && empty($o['warn2'])) {
        $o['warn2'] = $now;
        order_save($o);
        $mins = round($age / 60);
        tg_call('sendMessage', array(
            'chat_id' => $OWNER_ID,
            'parse_mode' => 'HTML',
            'text' => "🚨 <b>Заказ №{$o['no']} не принят {$mins} мин</b>\n\n"
                . "{$o['name']} · {$o['phone']}\n"
                . 'Сумма: ' . money($o['total']) . "\n"
                . ($o['fulfil'] === 'pickup' ? 'Самовывоз' : $o['addr']) . "\n\n"
                . "Кухня не нажала «Подтвердить». Клиент ждёт.\n"
                . $SITE . '/admin.php'
        ));
        $log[] = "владельцу: №{$o['no']}";
    }
    elseif ($age >= $WARN_1 && empty($o['warn1'])) {
        $o['warn1'] = $now;
        order_save($o);
        $mins = round($age / 60);
        $send = array(
            'chat_id' => $CHAT_ID,
            'parse_mode' => 'HTML',
            'text' => "⏰ <b>Заказ №{$o['no']} висит {$mins} мин</b>\n\n"
                . "{$o['name']} · {$o['phone']}\n"
                . 'Сумма: ' . money($o['total']) . "\n"
                . ($o['fulfil'] === 'pickup' ? 'Самовывоз' : $o['addr']) . "\n\n"
                . 'Подтвердите заказ — клиент ждёт.'
        );
        $th = $THREAD_LOST !== '' ? $THREAD_LOST : $THREAD_ID;
        if ($th !== '') { $send['message_thread_id'] = $th; }
        tg_call('sendMessage', $send);
        $log[] = "напоминание: №{$o['no']}";
    }
}

/* ---------- отчёты: день (каждое утро), неделя (по понедельникам), месяц (1-го числа) ----------
   Время — Нижнего Тагила (Asia/Yekaterinburg, задано в lib.php), час отправки — $SUMMARY_H.
   Получатели: владелец лично и группа отчётов t.me/c/4343764414, тема 550
   (можно переопределить в config.local.php: $REPORT_CHAT, $REPORT_THREAD). */

function report_text($from, $to, $title) {
    $cnt = 0; $sum = 0; $late = 0; $cancel = 0; $pre = 0; $pick = 0;
    $accept = array(); $full = array(); $items = array(); $days = array();
    foreach (orders_all(5000) as $o) {
        if ($o['created'] < $from || $o['created'] >= $to) { continue; }
        /* старые заявки юрлиц приходили «заказом» на 0 ₽ — это не продажи */
        if ((int)$o['total'] <= 0) { continue; }
        if ($o['status'] === 'cancelled') { $cancel++; continue; }
        $cnt++; $sum += (int)$o['total'];
        if (!empty($o['warn1'])) { $late++; }
        if (!empty($o['pre'])) { $pre++; }
        if (isset($o['fulfil']) && $o['fulfil'] === 'pickup') { $pick++; }
        if (isset($o['history']['accepted'])) { $accept[] = $o['history']['accepted'] - $o['history']['new']; }
        if (isset($o['history']['done']))     { $full[]   = $o['history']['done'] - $o['history']['new']; }
        foreach ((array)$o['items'] as $it) {
            $n = $it['name'];
            if (!isset($items[$n])) { $items[$n] = array(0, 0); }
            $items[$n][0] += (int)$it['qty']; $items[$n][1] += (int)$it['sum'];
        }
        $d = date('Y-m-d', $o['created']);
        if (!isset($days[$d])) { $days[$d] = array(0, 0); }
        $days[$d][0]++; $days[$d][1] += (int)$o['total'];
    }
    if (!$cnt) { return "📊 <b>{$title}</b>\n\nЗаказов не было." . ($cancel ? "\n✖️ Отменено: {$cancel}" : ''); }

    $avg  = round($sum / $cnt);
    $mAcc = $accept ? round(array_sum($accept) / count($accept) / 60) : 0;
    $mAll = $full ? round(array_sum($full) / count($full) / 60) : 0;
    $t = "📊 <b>{$title}</b>\n\n"
       . "Заказов: <b>{$cnt}</b>\n"
       . 'Продано на: <b>' . money($sum) . "</b>\n"
       . 'Средний чек: ' . money($avg) . "\n"
       . "Доставка / самовывоз: " . ($cnt - $pick) . " / {$pick}\n"
       . ($pre ? "Предзаказов: {$pre}\n" : '')
       . "\nПриняли в среднем за: " . ($mAcc ? $mAcc . ' мин' : '—') . "\n"
       . 'Полный цикл до выдачи: ' . ($mAll ? $mAll . ' мин' : '—') . "\n";
    if ($late)   { $t .= "⚠️ Долго не принимали: <b>{$late}</b>\n"; }
    if ($cancel) { $t .= "✖️ Отменено: {$cancel}\n"; }

    $multi = ($to - $from) > 86400 * 1.5;
    if ($multi) {
        /* по дням — для недели и месяца */
        ksort($days);
        $wd = array('вс', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб');
        $t .= "\n<b>По дням</b>\n";
        foreach ($days as $d => $v) {
            $ts = strtotime($d);
            $t .= date('d.m', $ts) . ' ' . $wd[(int)date('w', $ts)] . ' — ' . $v[0] . ' зак., ' . money($v[1]) . "\n";
        }
    }
    uasort($items, function ($a, $b) { return $b[1] - $a[1]; });
    $top = array_slice($items, 0, $multi ? 5 : 3, true);
    if ($top) {
        $t .= "\n<b>Больше всего продали</b>\n";
        $i = 1;
        foreach ($top as $n => $v) { $t .= ($i++) . '. ' . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . ' — ' . $v[0] . ' шт., ' . money($v[1]) . "\n"; }
    }
    return rtrim($t);
}

function report_send($text) {
    global $OWNER_ID, $REPORT_CHAT, $REPORT_THREAD;
    tg_call('sendMessage', array('chat_id' => $OWNER_ID, 'parse_mode' => 'HTML', 'text' => $text));
    $chat = !empty($REPORT_CHAT) ? $REPORT_CHAT : '-1004343764414';
    $th   = isset($REPORT_THREAD) ? (string)$REPORT_THREAD : '550';
    $send = array('chat_id' => $chat, 'parse_mode' => 'HTML', 'text' => $text);
    if ($th !== '') { $send['message_thread_id'] = $th; }
    $r = tg_call('sendMessage', $send);
    if (is_array($r) && empty($r['ok']) && $th !== '') {      // тема не нашлась — в группу без темы
        unset($send['message_thread_id']);
        tg_call('sendMessage', $send);
    }
}

$MONTHS = array(1 => 'январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь');
$today  = strtotime('today');

/* разовая досылка после настройки: прошлая неделя по дням и итог, итог за прошлый месяц */
$bf = $DIR . '/reports_backfill.txt';
if (!file_exists($bf)) {
    @file_put_contents($bf, date('Y-m-d H:i'));
    $wStart = strtotime('monday last week', $today); $wEnd = strtotime('monday this week', $today);
    report_send(report_text($wStart, $wEnd, 'Неделя ' . date('d.m', $wStart) . '–' . date('d.m.Y', $wEnd - 1)));
    $mStart = strtotime('first day of last month', $today); $mEnd = strtotime('first day of this month', $today);
    report_send(report_text($mStart, $mEnd, 'Итоги за ' . $MONTHS[(int)date('n', $mStart)] . ' ' . date('Y', $mStart)));
    $log[] = 'досылка отчётов';
}

if ((int) date('G') >= $SUMMARY_H) {
    /* день — догоняющая отправка: если в 9 часов не сработало, уйдёт при первом запуске после 9 */
    $mark = $DIR . '/summary.txt';
    if ((file_exists($mark) ? trim(file_get_contents($mark)) : '') !== date('Y-m-d')) {
        $from = strtotime('yesterday');
        report_send(report_text($from, $today, 'Сводка за ' . date('d.m.Y', $from)));
        @file_put_contents($mark, date('Y-m-d'));            // отметка после отправки (при сбое сеть — очередь)
        $log[] = 'сводка за день';
    }
    /* неделя — по понедельникам, за прошлые пн–вс */
    $markW = $DIR . '/summary_week.txt';
    $wKey  = date('o-W');
    if (date('N') == 1 && (file_exists($markW) ? trim(file_get_contents($markW)) : '') !== $wKey) {
        $wStart = strtotime('-7 days', $today);
        report_send(report_text($wStart, $today, 'Итоги недели ' . date('d.m', $wStart) . '–' . date('d.m.Y', $today - 1)));
        @file_put_contents($markW, $wKey);
        $log[] = 'сводка за неделю';
    }
    /* месяц — 1-го числа, за прошлый месяц */
    $markM = $DIR . '/summary_month.txt';
    $mKey  = date('Y-m');
    if (date('j') == 1 && (file_exists($markM) ? trim(file_get_contents($markM)) : '') !== $mKey) {
        $mStart = strtotime('first day of last month', $today);
        report_send(report_text($mStart, $today, 'Итоги за ' . $MONTHS[(int)date('n', $mStart)] . ' ' . date('Y', $mStart)));
        @file_put_contents($markM, $mKey);
        $log[] = 'сводка за месяц';
    }
}

echo $log ? implode('; ', $log) : 'ok';
