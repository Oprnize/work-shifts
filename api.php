<?php
// جدول دوامي: واجهة الحفظ والقراءة. الجدول عام للقراءة، وبياناته الأولية تُحفظ مرة واحدة فقط ولا تُعدّل.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(int $code, array $data): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) out(503, ['error' => 'not_installed']);
$cfg = require $cfgFile;
try {
  $db = new PDO('mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { out(503, ['error' => 'db']); }

function row(PDO $db): ?array { $r = $db->query('SELECT * FROM owner WHERE id = 1')->fetch(); return $r ?: null; }
function pub(array $r): array {
  return ['name' => $r['name'], 'date' => $r['anchor_date'], 'time' => substr($r['anchor_time'], 0, 5),
          'duty' => (float)$r['duty_hours'], 'rest' => (float)$r['rest_hours'], 'locked' => true];
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
  $r = row($db);
  if (!$r) out(200, ['status' => 'empty']);                       // لم تُدخل البيانات بعد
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

  try {
    // INSERT فقط: id ثابت = 1، فأي محاولة ثانية تفشل بمفتاح مكرر. لا يوجد UPDATE في أي مكان.
    $st = $db->prepare('INSERT INTO owner (id, name, anchor_date, anchor_time, duty_hours, rest_hours) VALUES (1, ?, ?, ?, ?, ?)');
    $st->execute([$name, $date, $time . ':00', $duty, $rest]);
  } catch (PDOException $e) {
    if ($e->getCode() === '23000') out(409, ['status' => 'locked']); // البيانات أُدخلت مسبقاً: مقفلة
    out(500, ['error' => 'db']);
  }
  out(201, ['status' => 'ok', 'profile' => pub(row($db))]);
}

header('Allow: GET, POST');
out(405, ['error' => 'method']);
