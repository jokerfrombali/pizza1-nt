<?php
/* Популярность пицц для сортировки меню: название → проданные порции за 90 дней.
   Только обезличенный агрегат; пересчёт не чаще раза в сутки (кэш в orders/). */
require dirname(__FILE__) . '/lib.php';

function popular_build() {
    $from = time() - 90 * 86400;
    $cnt = array();
    foreach (orders_all(5000) as $o) {
        if ($o['created'] < $from) { break; }                 // список отсортирован по убыванию даты
        if ((int)$o['total'] <= 0 || $o['status'] === 'cancelled') { continue; }
        foreach ((array)$o['items'] as $it) {
            if (empty($it['pizza']) || !isset($it['name'])) { continue; }
            $n = (string)$it['name'];
            $cnt[$n] = (isset($cnt[$n]) ? $cnt[$n] : 0) + (int)$it['qty'];
        }
    }
    arsort($cnt);
    return array('updated' => date('c'), 'days' => 90, 'pizza' => $cnt);
}

$cache = $DIR . '/popular.json';
if (isset($_GET['force']) || !file_exists($cache) || (time() - filemtime($cache)) > 86400) {
    @file_put_contents($cache, json_encode(popular_build(), JSON_UNESCAPED_UNICODE));
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
readfile($cache);
