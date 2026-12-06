<?php
// جدول دوامي: حسابات بالإيميل، ولكل حساب جدول واحد خاص به.
// البيانات الأولية للجدول تُحفظ مرة واحدة فقط (INSERT)، ولا يوجد أي مسار لتعديلها أو لإنشاء جدول ثانٍ.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const LOGIN_LIMIT = 10;    // محاولات دخول فاشلة لكل شبكة خلال 15 دقيقة
const REGISTER_LIMIT = 5;  // حسابات جديدة لكل شبكة خلال يوم

function out(int $status, array $data): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) out(503, ['error' => 'not_installed']);
$cfg = require $cfgFile;
try {
  $db = new PDO('mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { out(503, ['error' => 'db']); }

session_name('dutysid');
session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 180, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 180));
session_start();

$method = $_SERVER['REQUEST_METHOD'];
$a = (string)($_GET['a'] ?? '');
$uid = (int)($_SESSION['uid'] ?? 0);
$ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $cfg['db_name']);

// كل طلبات POST لازم تكون JSON: يمنع إرسال نماذج من مواقع أخرى
$in = [];
if ($method === 'POST') {
  if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) out(415, ['error' => 'json_only']);
  $in = json_decode(file_get_contents('php://input') ?: '', true);
  if (!is_array($in)) out(400, ['error' => 'bad_json']);
}

function profileOf(PDO $db, int $uid): ?array {
  $st = $db->prepare('SELECT * FROM profiles WHERE user_id = ?'); $st->execute([$uid]); $r = $st->fetch();
  return $r ? ['name' => $r['name'], 'date' => $r['anchor_date'], 'time' => substr($r['anchor_time'], 0, 5),
               'duty' => (float)$r['duty_hours'], 'rest' => (float)$r['rest_hours'], 'locked' => true] : null;
}
function emailOf(PDO $db, int $uid): ?string {
  $st = $db->prepare('SELECT email FROM users WHERE id = ?'); $st->execute([$uid]); $e = $st->fetchColumn();
  return $e === false ? null : (string)$e;
}
function tooMany(PDO $db, string $ip, string $kind, int $limit, string $window): bool {
  $st = $db->prepare("SELECT COUNT(*) FROM attempts WHERE ip_hash = ? AND kind = ? AND created_at > NOW() - INTERVAL $window");
  $st->execute([$ip, $kind]); return (int)$st->fetchColumn() >= $limit;
}
function note(PDO $db, string $ip, string $kind): void {
  $db->prepare('INSERT INTO attempts (ip_hash, kind) VALUES (?, ?)')->execute([$ip, $kind]);
  if (random_int(1, 50) === 1) $db->exec('DELETE FROM attempts WHERE created_at < NOW() - INTERVAL 2 DAY');
}
function login(int $id): void { session_regenerate_id(true); $_SESSION['uid'] = $id; }

// ---- الحالة الحالية ----
if ($method === 'GET' && $a === 'me') {
  $email = $uid ? emailOf($db, $uid) : null;
  if (!$email) out(200, ['user' => null]);
  out(200, ['user' => ['email' => $email], 'profile' => profileOf($db, $uid)]);
}

// ---- تسجيل حساب جديد ----
if ($method === 'POST' && $a === 'register') {
  $email = strtolower(trim((string)($in['email'] ?? ''))); $pass = (string)($in['password'] ?? '');
  if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) out(422, ['error' => 'email']);
  if (mb_strlen($pass) < 8 || strlen($pass) > 200) out(422, ['error' => 'password']);
  if (tooMany($db, $ip, 'register', REGISTER_LIMIT, '1 DAY')) out(429, ['error' => 'too_many']);
  try {
    $db->prepare('INSERT INTO users (email, pass_hash) VALUES (?, ?)')->execute([$email, password_hash($pass, PASSWORD_DEFAULT)]);
    $newId = (int)$db->lastInsertId();
  } catch (PDOException $e) {
    if ($e->getCode() === '23000') out(409, ['error' => 'exists']);
    out(500, ['error' => 'db']);
  }
  note($db, $ip, 'register');
  login($newId);
  out(201, ['user' => ['email' => $email], 'profile' => null]);
}

// ---- تسجيل الدخول ----
if ($method === 'POST' && $a === 'login') {
  if (tooMany($db, $ip, 'login', LOGIN_LIMIT, '15 MINUTE')) out(429, ['error' => 'too_many']);
  $email = strtolower(trim((string)($in['email'] ?? ''))); $pass = (string)($in['password'] ?? '');
  $st = $db->prepare('SELECT id, pass_hash FROM users WHERE email = ?'); $st->execute([$email]); $u = $st->fetch();
  if (!$u || !password_verify($pass, $u['pass_hash'])) { note($db, $ip, 'login'); out(401, ['error' => 'wrong']); }
  login((int)$u['id']);
  out(200, ['user' => ['email' => $email], 'profile' => profileOf($db, (int)$u['id'])]);
}

// ---- تسجيل الخروج ----
if ($method === 'POST' && $a === 'logout') {
  $_SESSION = []; session_destroy(); out(200, ['user' => null]);
}

// ---- حفظ بيانات الجدول: مرة واحدة فقط ----
if ($method === 'POST' && $a === 'profile') {
  if (!$uid || !emailOf($db, $uid)) out(401, ['error' => 'login']);
  $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 40);
  $date = (string)($in['date'] ?? ''); $time = (string)($in['time'] ?? '');
  $duty = (float)($in['duty'] ?? 0);   $rest = (float)($in['rest'] ?? -1);
  $d = DateTime::createFromFormat('!Y-m-d', $date);
  if (!$d || $d->format('Y-m-d') !== $date) out(422, ['error' => 'date']);
  if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) out(422, ['error' => 'time']);
  if (!($duty >= 1 && $duty <= 96)) out(422, ['error' => 'duty']);
  if (!($rest >= 0 && $rest <= 720)) out(422, ['error' => 'rest']);
  try {
    // user_id هو المفتاح الأساسي، فالمحاولة الثانية تفشل. لا يوجد UPDATE في أي مكان.
    $db->prepare('INSERT INTO profiles (user_id, name, anchor_date, anchor_time, duty_hours, rest_hours) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([$uid, $name, $date, $time . ':00', $duty, $rest]);
  } catch (PDOException $e) {
    if ($e->getCode() === '23000') out(409, ['error' => 'locked', 'profile' => profileOf($db, $uid)]);
    out(500, ['error' => 'db']);
  }
  out(201, ['profile' => profileOf($db, $uid)]);
}

out(404, ['error' => 'unknown']);
