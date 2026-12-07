<?php
// جدول دوامي: لوحة تحكم المالك. المشتركين، التمديد، والأكواد المجانية.
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'unsafe-inline'; frame-ancestors 'none'");
startSession();
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$msg = ''; $err = '';
$isAdmin = !empty($_SESSION['admin']);
$dur0 = [30 => 'شهر', 90 => '3 شهور', 365 => 'سنة'];
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('bad request'); }
$act = $post ? (string)($_POST['act'] ?? '') : '';

if ($act === 'login') {
  if (tooMany(clientIp(), 'admin', 5, '15 MINUTE')) $err = 'محاولات كثيرة، انتظر 15 دقيقة.';
  elseif (password_verify((string)($_POST['pass'] ?? ''), cfg()['admin_pass_hash'])) { session_regenerate_id(true); $_SESSION['admin'] = true; $isAdmin = true; }
  else { noteAttempt(clientIp(), 'admin'); $err = 'كلمة السر غير صحيحة.'; }
}
if ($act === 'logout') { unset($_SESSION['admin']); $isAdmin = false; }

if ($isAdmin && $act === 'extend') {
  $days = (int)($_POST['days'] ?? 0); $uid = (int)($_POST['uid'] ?? 0);
  if (!$uid && ($ph = normPhone((string)($_POST['phone'] ?? '')))) {
    $st = db()->prepare('SELECT id FROM users WHERE phone = ?'); $st->execute([$ph]); $uid = (int)$st->fetchColumn();
  }
  if (!in_array($days, [30, 90, 365], true)) $err = 'مدة غير صحيحة.';
  elseif (!$uid) $err = 'لا يوجد مشترك بهذا الرقم.';
  else { $db = db(); $db->beginTransaction(); $new = extendUser($uid, $days, 'admin'); $db->commit(); $msg = 'تم التمديد حتى ' . $new; }
}
if ($isAdmin && $act === 'code') {
  $days = (int)($_POST['days'] ?? 0); $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 60);
  if (!in_array($days, [30, 90, 365], true)) $err = 'مدة غير صحيحة.';
  else {
    for ($i = 0; $i < 5; $i++) {
      $code = randCode(8);
      try { db()->prepare('INSERT INTO codes (code, days, note, created_at) VALUES (?, ?, ?, ?)')->execute([$code, $days, $note, now()]); $msg = 'الكود الجديد: ' . $code; break; }
      catch (PDOException $e) { if ($e->getCode() !== '23000') throw $e; }
    }
  }
}
if ($isAdmin && $act === 'allow') {
  $days = (int)($_POST['days'] ?? 0); $ph = normPhone((string)($_POST['phone'] ?? '')); $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 60);
  if (!$ph) $err = 'رقم جوال غير صحيح.';
  elseif (!in_array($days, [30, 90, 365], true)) $err = 'مدة غير صحيحة.';
  else {
    $st = db()->prepare('SELECT COUNT(*) FROM users WHERE phone = ?'); $st->execute([$ph]);
    if ((int)$st->fetchColumn()) $err = 'هذا الرقم مسجّل مسبقاً. استخدم التمديد بدلاً من ذلك.';
    else {
      db()->prepare('INSERT INTO allowed_phones (phone, days, note, created_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE days = VALUES(days), note = VALUES(note)')->execute([$ph, $days, $note, now()]);
      $msg = 'تمت إضافة ' . $ph . '. يقدر الآن يسجّل من المنصة، واشتراكه ' . $dur0[$days] . ' من يوم تسجيله.';
    }
  }
}
if ($isAdmin && $act === 'pin') {
  $ph = normPhone((string)($_POST['phone'] ?? '')); $pin = trim((string)($_POST['pin'] ?? ''));
  if ($pin === '') { $pin = ''; for ($i = 0; $i < 6; $i++) $pin .= (string)random_int(0, 9); }
  if (!$ph) $err = 'رقم جوال غير صحيح.';
  elseif (mb_strlen($pin) < 6 || strlen($pin) > 100) $err = 'الرمز 6 أحرف أو أرقام على الأقل.';
  else {
    $st = db()->prepare('UPDATE users SET pin_hash = ? WHERE phone = ?'); $st->execute([password_hash($pin, PASSWORD_DEFAULT), $ph]);
    if ($st->rowCount() === 0) $err = 'لا يوجد مشترك بهذا الرقم.';
    else { clearAttempts($ph, 'lphone'); $msg = 'الرمز الجديد للرقم ' . $ph . ' هو: ' . $pin . '  (أرسله له، ولن يظهر مرة أخرى)'; }
  }
}
if ($isAdmin && ($act === 'disable' || $act === 'enable')) {
  $uid = (int)($_POST['uid'] ?? 0);
  if ($act === 'disable') { db()->prepare('INSERT IGNORE INTO disabled_users (user_id, created_at) VALUES (?, ?)')->execute([$uid, now()]); $msg = 'تم تعطيل الحساب.'; }
  else { db()->prepare('DELETE FROM disabled_users WHERE user_id = ?')->execute([$uid]); $msg = 'تم تنشيط الحساب.'; }
}
if ($isAdmin && $act === 'unlock') {
  $ph = normPhone((string)($_POST['phone'] ?? ''));
  if ($ph) { clearAttempts($ph, 'lphone'); $msg = 'تم فك قفل المحاولات للرقم ' . $ph . '.'; }
  else { db()->exec("DELETE FROM attempts WHERE kind IN ('login', 'lphone')"); $msg = 'تم مسح كل محاولات الدخول.'; }
}
if ($isAdmin && $act === 'unallow') {
  db()->prepare('DELETE FROM allowed_phones WHERE phone = ?')->execute([(string)($_POST['phone'] ?? '')]); $msg = 'حُذف الرقم من قائمة الانتظار.';
}
if ($isAdmin && $act === 'delcode') {
  db()->prepare('DELETE FROM codes WHERE code = ? AND used_by IS NULL')->execute([(string)($_POST['code'] ?? '')]); $msg = 'حُذف الكود.';
}
if ($post && !$err) { $_SESSION['flash'] = $msg; header('Location: admin.php' . (isset($_POST['q']) && $_POST['q'] !== '' ? '?q=' . urlencode((string)$_POST['q']) : '')); exit; }
if (!$post) { $msg = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']); }

$dur = [30 => 'شهر', 90 => '3 شهور', 365 => 'سنة'];
$csrf = $h($_SESSION['csrf']);
$q = trim((string)($_GET['q'] ?? ''));
?><!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>لوحة التحكم</title>
<style>
body{font-family:system-ui,sans-serif;background:#efe8d8;color:#1b241c;margin:0;padding:16px}
main{max-width:900px;margin:auto}section{background:#fbf8f0;border:1px solid #d9d0bb;border-radius:16px;padding:16px;margin-bottom:14px}
h1{font-size:22px}h2{font-size:17px;margin:0 0 10px}input,select{min-height:40px;border-radius:10px;border:1px solid #d9d0bb;padding:0 10px;font:inherit;background:#fff}
button{min-height:40px;border-radius:10px;border:1px solid #d9d0bb;background:#fff;font:inherit;padding:0 12px;cursor:pointer}
button.p{background:#c2410c;border-color:#c2410c;color:#fff;font-weight:700}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
table{width:100%;border-collapse:collapse;font-size:14px}th,td{padding:8px 6px;border-bottom:1px solid #e6dfcc;text-align:start;vertical-align:middle}
.ok{color:#3f5a36;font-weight:700}.no{color:#c2410c;font-weight:700}.msg{background:#e1e8d3;padding:10px;border-radius:10px;font-weight:700}
.err{background:#fde3d3;padding:10px;border-radius:10px;font-weight:700}.code{font-family:monospace;font-size:16px;letter-spacing:1px}
.stats{display:flex;gap:10px;flex-wrap:wrap}.stats div{background:#fff;border:1px solid #d9d0bb;border-radius:12px;padding:10px 14px}.stats b{display:block;font-size:22px}
.scroll{overflow-x:auto}button,td{white-space:nowrap}
</style></head><body><main>
<h1>لوحة التحكم</h1>
<?php if ($msg): ?><p class="msg"><?= $h($msg) ?></p><?php endif; ?>
<?php if ($err): ?><p class="err"><?= $h($err) ?></p><?php endif; ?>
<?php if (!$isAdmin): ?>
<section><form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="login">
<input type="password" name="pass" placeholder="كلمة السر" required autofocus><button class="p">دخول</button></form></section>
<?php else:
  $db = db();
  $tot = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
  $act_n = (int)$db->query('SELECT COUNT(*) FROM users WHERE expires_at > NOW()')->fetchColumn();
  $soon = (int)$db->query('SELECT COUNT(*) FROM users WHERE expires_at > NOW() AND expires_at < NOW() + INTERVAL 7 DAY')->fetchColumn();
  $sql = 'SELECT u.id, u.phone, u.created_at, u.expires_at, (p.user_id IS NOT NULL) has_p, (SELECT COUNT(*) FROM push_subs s WHERE s.user_id = u.id) subs, (SELECT COUNT(*) FROM disabled_users d WHERE d.user_id = u.id) dis FROM users u LEFT JOIN profiles p ON p.user_id = u.id';
  if ($q !== '') { $st = $db->prepare($sql . ' WHERE u.phone LIKE ? ORDER BY u.expires_at LIMIT 200'); $st->execute(['%' . preg_replace('/\D/', '', $q) . '%']); }
  else $st = $db->query($sql . ' ORDER BY u.expires_at LIMIT 200');
  $users = $st->fetchAll();
  $allowed = $db->query('SELECT * FROM allowed_phones ORDER BY created_at DESC')->fetchAll();
  $codes = $db->query('SELECT c.*, u.phone FROM codes c LEFT JOIN users u ON u.id = c.used_by ORDER BY c.used_at IS NOT NULL, c.created_at DESC LIMIT 100')->fetchAll();
?>
<section class="stats"><div><b><?= $tot ?></b>كل المشتركين</div><div><b><?= $act_n ?></b>اشتراك فعّال</div><div><b><?= $tot - $act_n ?></b>منتهي</div><div><b><?= $soon ?></b>ينتهي خلال أسبوع</div></section>

<section><h2>إضافة رقم جديد للتسجيل</h2>
<p style="margin:0 0 10px;font-size:14px">لا أحد يقدر يسجّل إلا برقم تضيفه هنا. أي رقم آخر تظهر له رسالة أن الرقم مستخدم من قبل.</p>
<form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="allow">
<input name="phone" placeholder="05XXXXXXXX" required dir="ltr" inputmode="tel">
<select name="days"><option value="30" selected>شهر</option><option value="90">3 شهور</option><option value="365">سنة</option></select>
<input name="note" placeholder="ملاحظة (اختياري)" maxlength="60"><button class="p">أضف الرقم</button></form>
<?php if ($allowed): ?><div class="scroll" style="margin-top:10px"><table><tr><th>رقم ينتظر التسجيل</th><th>المدة</th><th>ملاحظة</th><th>أُضيف</th><th></th></tr>
<?php foreach ($allowed as $al): ?><tr><td dir="ltr"><?= $h($al['phone']) ?></td><td><?= $h($dur0[(int)$al['days']] ?? $al['days'] . ' يوم') ?></td><td><?= $h($al['note']) ?></td><td><?= $h(substr($al['created_at'], 0, 10)) ?></td>
<td><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="unallow"><input type="hidden" name="phone" value="<?= $h($al['phone']) ?>"><button>حذف</button></form></td></tr>
<?php endforeach; ?></table></div><?php endif; ?></section>

<section><h2>تعيين رمز سري جديد (نسيت الرمز)</h2>
<form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="pin">
<input name="phone" placeholder="05XXXXXXXX" required dir="ltr" inputmode="tel">
<input name="pin" placeholder="اتركه فارغاً لرمز عشوائي" dir="ltr" autocomplete="off" maxlength="100">
<button class="p">عيّن الرمز</button></form></section>

<section><h2>فك قفل المحاولات الكثيرة</h2>
<p style="margin:0 0 10px;font-size:14px">بعد 8 محاولات خاطئة يُقفل الرقم ساعة. اكتب الرقم لفكه، أو اتركه فارغاً لمسح كل المحاولات. تعيين رمز جديد يفك القفل تلقائياً.</p>
<form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="unlock">
<input name="phone" placeholder="05XXXXXXXX (اختياري)" dir="ltr" inputmode="tel"><button class="p">فك القفل</button></form></section>

<section><h2>تمديد مشترك مسجّل</h2>
<form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="extend">
<input name="phone" placeholder="05XXXXXXXX" required dir="ltr" inputmode="tel">
<select name="days"><option value="30">شهر</option><option value="90" selected>3 شهور</option><option value="365">سنة</option></select>
<button class="p">مدّد</button></form></section>

<section><h2>كود مجاني (يُستخدم مرة واحدة)</h2>
<form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="code">
<select name="days"><option value="30">شهر</option><option value="90">3 شهور</option><option value="365">سنة</option></select>
<input name="note" placeholder="ملاحظة (لمن الكود)" maxlength="60"><button class="p">إنشاء كود</button></form>
<?php if ($codes): ?><div class="scroll"><table><tr><th>الكود</th><th>المدة</th><th>ملاحظة</th><th>الحالة</th><th></th></tr>
<?php foreach ($codes as $c): ?><tr><td class="code" dir="ltr"><?= $h($c['code']) ?></td><td><?= $h($dur[(int)$c['days']] ?? $c['days'] . ' يوم') ?></td><td><?= $h($c['note']) ?></td>
<td><?= $c['used_at'] ? '<span class="no">مستخدم</span> ' . $h($c['phone'] ?? '') . ' ' . $h(substr((string)$c['used_at'], 0, 10)) : '<span class="ok">متاح</span>' ?></td>
<td><?php if (!$c['used_at']): ?><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="delcode"><input type="hidden" name="code" value="<?= $h($c['code']) ?>"><button>حذف</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></table></div><?php endif; ?></section>

<section><h2>المشتركون</h2>
<form method="get" class="row" style="margin-bottom:10px"><input name="q" value="<?= $h($q) ?>" placeholder="بحث برقم الجوال" dir="ltr"><button>بحث</button></form>
<div class="scroll"><table><tr><th>الجوال</th><th>التسجيل</th><th>ينتهي</th><th>جدول</th><th>تنبيه</th><th>تمديد</th><th>الحساب</th></tr>
<?php foreach ($users as $u): $on = strtotime($u['expires_at']) > time(); ?>
<tr><td dir="ltr"><?= $h($u['phone']) ?></td><td><?= $h(substr($u['created_at'], 0, 10)) ?></td>
<td class="<?= $on ? 'ok' : 'no' ?>"><?= $h(substr($u['expires_at'], 0, 10)) ?><?= $on ? '' : ' (منتهي)' ?></td>
<td><?= $u['has_p'] ? '✓' : '—' ?></td><td><?= $u['subs'] ? '✓' : '—' ?></td>
<td><form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="extend"><input type="hidden" name="uid" value="<?= (int)$u['id'] ?>"><input type="hidden" name="q" value="<?= $h($q) ?>">
<button name="days" value="90">+3 شهور</button><button name="days" value="365">+سنة</button></form></td>
<td><form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="uid" value="<?= (int)$u['id'] ?>"><input type="hidden" name="q" value="<?= $h($q) ?>">
<?php if ($u['dis']): ?><span class="no">معطّل</span> <button name="act" value="enable">تنشيط</button><?php else: ?><span class="ok">نشط</span> <button name="act" value="disable">تعطيل</button><?php endif; ?></form></td></tr>
<?php endforeach; ?></table></div></section>

<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="logout"><button>خروج</button></form>
<?php endif; ?>
</main></body></html>
