<?php
// جدول دوامي: يُشغّل كل 15 دقيقة من Cron في hPanel. يرسل تنبيه "استلامك القادم" قبل الاستلام بعدد الساعات في settings.php.
declare(strict_types=1);
require __DIR__ . '/lib.php';
if (PHP_SAPI !== 'cli' && !hash_equals(cfg()['cron_key'] ?? "\0", (string)($_GET['key'] ?? ''))) { http_response_code(403); exit; }

$db = db(); $now = time(); $lead = (int)settings()['notify_hours'] * 3600;
$rows = $db->query('SELECT p.*, u.id uid, u.expires_at FROM profiles p JOIN users u ON u.id = p.user_id
                    WHERE u.expires_at > NOW() AND NOT EXISTS (SELECT 1 FROM disabled_users d WHERE d.user_id = u.id) AND EXISTS (SELECT 1 FROM push_subs s WHERE s.user_id = u.id)')->fetchAll();
$sent = 0; $gone = 0;
foreach ($rows as $p) {
  [$s] = nextShift($p, $now);
  if ($s - $now > $lead) continue;                    // لم يحن وقت التنبيه
  if ($s >= strtotime($p['expires_at'])) continue;    // الاستلام بعد نهاية الاشتراك: لا تنبيه
  $ins = $db->prepare('INSERT IGNORE INTO push_sent (user_id, shift_start, sent_at) VALUES (?, ?, ?)');
  $ins->execute([$p['uid'], date('Y-m-d H:i:s', $s), now()]);
  if ($ins->rowCount() === 0) continue;               // أُرسل مسبقاً لهذا الاستلام
  $subs = $db->prepare('SELECT id, endpoint FROM push_subs WHERE user_id = ?'); $subs->execute([$p['uid']]);
  foreach ($subs->fetchAll() as $sub) {
    $code = sendPush($sub['endpoint']);
    if ($code === 404 || $code === 410) { $db->prepare('DELETE FROM push_subs WHERE id = ?')->execute([$sub['id']]); $gone++; }
    elseif ($code >= 200 && $code < 300) $sent++;
  }
}
$db->exec('DELETE FROM push_sent WHERE shift_start < NOW() - INTERVAL 7 DAY');
echo date('c') . " sent=$sent removed=$gone\n";
