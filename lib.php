<?php
// جدول دوامي: دوال مشتركة بين api.php و admin.php و cron.php
declare(strict_types=1);
date_default_timezone_set('Asia/Riyadh');

function cfg(): array {
  static $c = null;
  if ($c === null) {
    $f = __DIR__ . '/config.php';
    if (!is_file($f)) { http_response_code(503); exit('not installed'); }
    $c = require $f;
  }
  return $c;
}
function settings(): array { static $s = null; return $s ??= require __DIR__ . '/settings.php'; }

function db(): PDO {
  static $db = null;
  if ($db) return $db;
  $c = cfg();
  $db = new PDO('mysql:host=' . $c['db_host'] . ';dbname=' . $c['db_name'] . ';charset=utf8mb4', $c['db_user'], $c['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $db->exec("SET time_zone = '+03:00'");
  // ترقية تلقائية للقواعد المركّبة قبل إضافة الجدول
  $db->exec("CREATE TABLE IF NOT EXISTS allowed_phones (phone CHAR(10) NOT NULL, days SMALLINT UNSIGNED NOT NULL, note VARCHAR(60) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, PRIMARY KEY (phone)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  $db->exec("CREATE TABLE IF NOT EXISTS disabled_users (user_id INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (user_id), CONSTRAINT fk_dis_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  return $db;
}
function isDisabled(int $uid): bool {
  $st = db()->prepare('SELECT 1 FROM disabled_users WHERE user_id = ?'); $st->execute([$uid]); return (bool)$st->fetchColumn();
}
function now(): string { return date('Y-m-d H:i:s'); }

function startSession(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  session_name('dutysid');
  session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 180, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
  ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 180));
  session_start();
}

// رقم الجوال السعودي إلى صيغة 05XXXXXXXX، أو null
function normPhone(string $p): ?string {
  $p = strtr(trim($p), ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
  $p = preg_replace('/[\s\-()+]/', '', $p);
  if (preg_match('/^(?:00966|966)(5\d{8})$/', $p, $m)) return '0' . $m[1];
  if (preg_match('/^0?(5\d{8})$/', $p, $m)) return '0' . $m[1];
  return null;
}

function tooMany(string $key, string $kind, int $limit, string $window): bool {
  $st = db()->prepare("SELECT COUNT(*) FROM attempts WHERE key_hash = ? AND kind = ? AND created_at > NOW() - INTERVAL $window");
  $st->execute([hash('sha256', $key), $kind]); return (int)$st->fetchColumn() >= $limit;
}
// كم ثانية باقية حتى ينفك القفل (0 إذا غير مقفل). $secs مدة النافذة بالثواني.
function waitSecs(string $key, string $kind, int $limit, int $secs): int {
  $st = db()->prepare("SELECT created_at FROM attempts WHERE key_hash = ? AND kind = ? AND created_at > NOW() - INTERVAL $secs SECOND ORDER BY created_at DESC LIMIT 1 OFFSET " . ($limit - 1));
  $st->execute([hash('sha256', $key), $kind]); $t = $st->fetchColumn();
  return $t === false ? 0 : max(1, strtotime((string)$t) + $secs - time());
}
function clearAttempts(string $key, string $kind): void {
  db()->prepare('DELETE FROM attempts WHERE key_hash = ? AND kind = ?')->execute([hash('sha256', $key), $kind]);
}
function noteAttempt(string $key, string $kind): void {
  db()->prepare('INSERT INTO attempts (key_hash, kind, created_at) VALUES (?, ?, ?)')->execute([hash('sha256', $key), $kind, now()]);
  if (random_int(1, 50) === 1) db()->exec('DELETE FROM attempts WHERE created_at < NOW() - INTERVAL 2 DAY');
}
function clientIp(): string { return ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . cfg()['db_name']; }

// تمديد الاشتراك: من تاريخ الانتهاء إن كان لاحقاً، وإلا من الآن
function extendUser(int $uid, int $days, string $source): string {
  $db = db();
  $st = $db->prepare('SELECT expires_at FROM users WHERE id = ? FOR UPDATE'); $st->execute([$uid]);
  $cur = $st->fetchColumn(); if ($cur === false) throw new RuntimeException('no user');
  $base = max(time(), strtotime((string)$cur));
  $new = date('Y-m-d H:i:s', $base + $days * 86400);
  $db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([$new, $uid]);
  $db->prepare('INSERT INTO extensions (user_id, days, source, new_expiry, created_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $days, $source, $new, now()]);
  return $new;
}

function randCode(int $n): string {
  $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; $s = '';
  for ($i = 0; $i < $n; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
  return $s;
}

// الاستلام القادم (بداية ونهاية بالثواني) لملف شخص، بعد اللحظة $t
function nextShift(array $p, int $t): array {
  $anchor = strtotime($p['anchor_date'] . ' ' . $p['anchor_time']);
  $cycle = (int)round(((float)$p['duty_hours'] + (float)$p['rest_hours']) * 3600);
  $k = (int)ceil(($t - $anchor) / $cycle);
  $s = $anchor + $k * $cycle;
  return [$s, $s + (int)round((float)$p['duty_hours'] * 3600)];
}

// ---------- Web Push (VAPID، بدون حمولة؛ الإشعار يجلب نصه من api.php) ----------
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

function vapidKeys(): array {
  $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
  openssl_pkey_export($k, $pem);
  $d = openssl_pkey_get_details($k)['ec'];
  return ['vapid_private_pem' => $pem, 'vapid_public' => b64u("\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT))];
}

function derToRaw(string $der): string {
  // ECDSA DER: 30 len 02 lr r 02 ls s
  $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
  $lr = ord($der[$o + 1]); $r = substr($der, $o + 2, $lr); $o += 2 + $lr;
  $ls = ord($der[$o + 1]); $s = substr($der, $o + 2, $ls);
  $fix = fn($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
  return $fix($r) . $fix($s);
}

// يرجع رمز HTTP من خدمة الإشعارات
function sendPush(string $endpoint): int {
  $c = cfg();
  $u = parse_url($endpoint); $aud = $u['scheme'] . '://' . $u['host'];
  $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
  $b = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $c['site_url'] ?? 'https://example.com'], JSON_UNESCAPED_SLASHES));
  openssl_sign("$h.$b", $sig, $c['vapid_private_pem'], OPENSSL_ALGO_SHA256);
  $jwt = "$h.$b." . b64u(derToRaw($sig));
  $ch = curl_init($endpoint);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => ['TTL: 43200', 'Urgency: high', 'Content-Length: 0', 'Authorization: vapid t=' . $jwt . ', k=' . $c['vapid_public']]]);
  curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return $code;
}
