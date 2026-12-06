<?php
// جدول دوامي: لكل شخص جدول واحد خاص به. البيانات الأولية تُحفظ مرة واحدة فقط ولا يوجد أي مسار لتعديلها.
// الوصول للجدول برمز خاص يُعطى للشخص عند التسجيل ويُحفظ في جواله.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const MAX_PER_IP_PER_DAY = 5;

function out(int $status, array $data): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) out(503, ['error' => 'not_installed']);
$cfg = require $cfgFile;
try {
  $db = new PDO('mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { out(503, ['error' => 'db']); }

function pub(array $r): array {
  return ['name' => $r['name'], 'date' => $r['anchor_date'], 'time' => substr($r['anchor_time'], 0, 5),
          'duty' => (float)$r['duty_hours'], 'rest' => (float)$r['rest_hours'], 'locked' => true];
}
function codeHash(string $c): string { return hash('sha256', strtoupper(trim($c))); }

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
  $code = (string)($_SERVER['HTTP_X_CODE'] ?? $_GET['code'] ?? '');
  if (!preg_match('/^[A-Za-z0-9]{10}$/', trim($code))) out(404, ['status' => 'not_found']);
  $st = $db->prepare('SELECT * FROM profiles WHERE code_hash = ?');
  $st->execute([codeHash($code)]);
  $r = $st->fetch();
  if (!$r) out(404, ['status' => 'not_found']);
  out(200, ['status' => 'ok', 'profile' => pub($r)]);
}

if ($method === 'POST') {
  $in = json_decode(file_get_contents('php://input') ?: '', true);
  if (!is_array($in)) out(400, ['error' => 'bad_json']);
  $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 40);
  $date = (string)($in['date'] ?? ''); $time = (string)($in['time'] ?? '');
  $duty = (float)($in['duty'] ?? 0);   $rest = (float)($in['rest'] ?? -1);
  $d = DateTime::createFromFormat('!Y-m-d', $date);
  if (!$d || $d->format('Y-m-d') !== $date) out(422, ['error' => 'date']);
  if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) out(422, ['error' => 'time']);
  if (!($duty >= 1 && $duty <= 96)) out(422, ['error' => 'duty']);
  if (!($rest >= 0 && $rest <= 720)) out(422, ['error' => 'rest']);

  $ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $cfg['db_name']);
  $st = $db->prepare('SELECT COUNT(*) FROM profiles WHERE ip_hash = ? AND created_at > NOW() - INTERVAL 1 DAY');
  $st->execute([$ip]);
  if ((int)$st->fetchColumn() >= MAX_PER_IP_PER_DAY) out(429, ['error' => 'too_many']);

  // رمز خاص من 10 أحرف بدون أحرف ملتبسة. INSERT فقط، لا يوجد UPDATE في أي مكان.
  $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
  for ($try = 0; $try < 5; $try++) {
    $code = ''; for ($i = 0; $i < 10; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)];
    try {
      $db->prepare('INSERT INTO profiles (code_hash, name, anchor_date, anchor_time, duty_hours, rest_hours, ip_hash) VALUES (?, ?, ?, ?, ?, ?, ?)')
         ->execute([codeHash($code), $name, $date, $time . ':00', $duty, $rest, $ip]);
      out(201, ['status' => 'ok', 'code' => $code,
                'profile' => ['name' => $name, 'date' => $date, 'time' => $time, 'duty' => $duty, 'rest' => $rest, 'locked' => true]]);
    } catch (PDOException $e) { if ($e->getCode() !== '23000') out(500, ['error' => 'db']); }
  }
  out(500, ['error' => 'code']);
}

header('Allow: GET, POST');
out(405, ['error' => 'method']);
