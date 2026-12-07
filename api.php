<?php
// جدول دوامي: واجهة المشتركين.
// حساب برقم الجوال ورمز سري، جدول واحد لكل حساب يُحفظ مرة واحدة ولا يُعدّل، واشتراك بتاريخ انتهاء.
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(int $status, array $data): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

try { db(); } catch (Throwable $e) { out(503, ['error' => 'db']); }
startSession();

$method = $_SERVER['REQUEST_METHOD'];
$a = (string)($_GET['a'] ?? '');
$uid = (int)($_SESSION['uid'] ?? 0);

// كل طلبات POST لازم تكون JSON: يمنع إرسال نماذج من مواقع أخرى
$in = [];
if ($method === 'POST') {
  if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) out(415, ['error' => 'json_only']);
  $in = json_decode(file_get_contents('php://input') ?: '', true);
  if (!is_array($in)) out(400, ['error' => 'bad_json']);
}

function userRow(int $uid): ?array {
  if (!$uid) return null;
  $st = db()->prepare('SELECT id, phone, expires_at FROM users WHERE id = ?'); $st->execute([$uid]);
  return $st->fetch() ?: null;
}
function profileRow(int $uid): ?array {
  $st = db()->prepare('SELECT * FROM profiles WHERE user_id = ?'); $st->execute([$uid]); return $st->fetch() ?: null;
}
function pubProfile(array $r): array {
  return ['name' => $r['name'], 'date' => $r['anchor_date'], 'time' => substr($r['anchor_time'], 0, 5),
          'duty' => (float)$r['duty_hours'], 'rest' => (float)$r['rest_hours'], 'locked' => true];
}
// حالة الحساب كاملة. الجدول لا يُرسل إذا انتهى الاشتراك.
function state(?array $u): array {
  $s = settings();
  $base = ['plans' => $s['plans'], 'pay_text' => $s['pay_text'], 'whatsapp' => $s['whatsapp'],
           'push_key' => cfg()['vapid_public'] ?? null];
  if (!$u) return $base + ['user' => null];
  if (isDisabled((int)$u['id'])) return $base + ['user' => null, 'disabled' => true];
  $active = strtotime($u['expires_at']) > time();
  $p = profileRow((int)$u['id']);
  return $base + ['user' => ['phone' => $u['phone'], 'expires_at' => $u['expires_at'], 'active' => $active],
                  'has_profile' => (bool)$p, 'profile' => ($active && $p) ? pubProfile($p) : null];
}
function login(int $id): void { session_regenerate_id(true); $_SESSION['uid'] = $id; }
function needUser(int $uid): array { $u = userRow($uid); if (!$u) out(401, ['error' => 'login']); if (isDisabled($uid)) out(403, ['error' => 'disabled']); return $u; }

switch ("$method $a") {

case 'GET me':
  out(200, state(userRow($uid)));

case 'POST register':
  // التسجيل للأرقام التي أضافها المالك فقط. أي رقم آخر يُرد عليه بأنه مستخدم من قبل.
  $phone = normPhone((string)($in['phone'] ?? '')); $pin = (string)($in['pin'] ?? '');
  if (!$phone) out(422, ['error' => 'phone']);
  if (mb_strlen($pin) < 6 || strlen($pin) > 100) out(422, ['error' => 'pin']);
  if (tooMany(clientIp(), 'register', 10, '1 DAY')) out(429, ['error' => 'too_many']);
  noteAttempt(clientIp(), 'register');
  $db = db(); $db->beginTransaction();
  try {
    $st = $db->prepare('SELECT days FROM allowed_phones WHERE phone = ? FOR UPDATE'); $st->execute([$phone]);
    $days = $st->fetchColumn();
    if ($days === false) { $db->rollBack(); out(409, ['error' => 'exists']); }
    $db->prepare('INSERT INTO users (phone, pin_hash, expires_at, created_at) VALUES (?, ?, ?, ?)')
       ->execute([$phone, password_hash($pin, PASSWORD_DEFAULT), date('Y-m-d H:i:s', time() + (int)$days * 86400), now()]);
    $newId = (int)$db->lastInsertId();
    $db->prepare('DELETE FROM allowed_phones WHERE phone = ?')->execute([$phone]);
    $db->commit();
  } catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();
    if ($e->getCode() === '23000') out(409, ['error' => 'exists']);
    out(500, ['error' => 'db']);
  }
  login($newId);
  out(201, state(userRow($newId)));

case 'POST login':
  $phone = normPhone((string)($in['phone'] ?? '')); $pin = (string)($in['pin'] ?? '');
  // حد المحاولات الخاطئة: 20 لكل شبكة خلال 15 دقيقة، و8 لكل رقم خلال ساعة
  $wait = max(waitSecs(clientIp(), 'login', 20, 900), $phone ? waitSecs($phone, 'lphone', 8, 3600) : 0);
  if ($wait > 0) out(429, ['error' => 'too_many', 'wait' => $wait]);
  $u = null;
  if ($phone) { $st = db()->prepare('SELECT id, pin_hash FROM users WHERE phone = ?'); $st->execute([$phone]); $u = $st->fetch(); }
  if (!$u || !password_verify($pin, $u['pin_hash'])) {
    noteAttempt(clientIp(), 'login'); if ($phone) noteAttempt($phone, 'lphone');
    out(401, ['error' => 'wrong']);
  }
  if (isDisabled((int)$u['id'])) out(403, ['error' => 'disabled']);
  clearAttempts($phone, 'lphone');
  login((int)$u['id']);
  out(200, state(userRow((int)$u['id'])));

case 'POST logout':
  $_SESSION = []; session_destroy(); out(200, ['user' => null]);

case 'POST profile':  // حفظ الجدول مرة واحدة فقط
  $u = needUser($uid);
  if (strtotime($u['expires_at']) <= time()) out(402, ['error' => 'expired']);
  $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 40);
  $date = (string)($in['date'] ?? ''); $time = (string)($in['time'] ?? '');
  $duty = (float)($in['duty'] ?? 0);   $rest = (float)($in['rest'] ?? -1);
  $d = DateTime::createFromFormat('!Y-m-d', $date);
  if (!$d || $d->format('Y-m-d') !== $date) out(422, ['error' => 'date']);
  if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) out(422, ['error' => 'time']);
  if (!($duty >= 1 && $duty <= 96)) out(422, ['error' => 'duty']);
  if (!($rest >= 0 && $rest <= 720)) out(422, ['error' => 'rest']);
  try {
    // user_id مفتاح أساسي: المحاولة الثانية تفشل. لا يوجد UPDATE للجدول في أي مكان.
    db()->prepare('INSERT INTO profiles (user_id, name, anchor_date, anchor_time, duty_hours, rest_hours, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uid, $name, $date, $time . ':00', $duty, $rest, now()]);
  } catch (PDOException $e) {
    if ($e->getCode() !== '23000') out(500, ['error' => 'db']);
    out(409, state($u) + ['error' => 'locked']);
  }
  out(201, state($u));

case 'POST redeem':   // كود مجاني يُستخدم مرة واحدة
  $u = needUser($uid);
  if (tooMany(clientIp(), 'redeem', 10, '1 HOUR')) out(429, ['error' => 'too_many']);
  $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['code'] ?? '')));
  $db = db(); $db->beginTransaction();
  try {
    $st = $db->prepare('SELECT days FROM codes WHERE code = ? AND used_by IS NULL FOR UPDATE'); $st->execute([$code]);
    $days = $st->fetchColumn();
    if ($days === false) { $db->rollBack(); noteAttempt(clientIp(), 'redeem'); out(404, ['error' => 'bad_code']); }
    $db->prepare('UPDATE codes SET used_by = ?, used_at = ? WHERE code = ? AND used_by IS NULL')->execute([$uid, now(), $code]);
    extendUser($uid, (int)$days, 'code:' . $code);
    $db->commit();
  } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); out(500, ['error' => 'db']); }
  out(200, state(userRow($uid)) + ['added_days' => (int)$days]);

case 'POST push':     // حفظ اشتراك إشعارات هذا الجهاز
  needUser($uid);
  $ep = (string)($in['endpoint'] ?? '');
  if (!preg_match('#^https://[^\s]{10,690}$#', $ep)) out(422, ['error' => 'endpoint']);
  db()->prepare('INSERT INTO push_subs (user_id, endpoint, ep_hash, created_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)')
      ->execute([$uid, $ep, hash('sha256', $ep), now()]);
  out(200, ['ok' => true]);

case 'GET notice':    // نص الإشعار، يطلبه service worker عند وصول التنبيه
  $u = userRow($uid); $p = $u ? profileRow($uid) : null;
  if (!$u || !$p || strtotime($u['expires_at']) <= time() || isDisabled($uid)) out(200, ['title' => settings()['site_name'], 'body' => 'افتح جدولك لمعرفة دوامك القادم.']);
  [$s] = nextShift($p, time());
  if ($s >= strtotime($u['expires_at'])) out(200, ['title' => settings()['site_name'], 'body' => 'اشتراكك ينتهي قبل استلامك القادم. جدده من «حسابي».']);
  $h = (int)round(($s - time()) / 3600);
  $days = ['الأحد','الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];
  $tm = date('g:i', $s) . (date('A', $s) === 'AM' ? ' ص' : ' م');
  out(200, ['title' => 'استلامك القادم بعد ' . max(1, $h) . ' ساعة', 'body' => 'يوم ' . $days[(int)date('w', $s)] . ' ' . date('j/n', $s) . ' الساعة ' . $tm]);
}

out(404, ['error' => 'unknown']);
