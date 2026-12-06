<?php
// جدول دوامي: معالج التركيب. يُستخدم مرة واحدة: يكتب config.php وينشئ الجداول ثم يحذف نفسه.
declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$cfgFile = __DIR__ . '/config.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$msg = ''; $done = false;

if (is_file($cfgFile)) { http_response_code(403); $msg = 'المنصة مركّبة مسبقاً.'; $done = true; }
elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $c = ['db_host' => trim($_POST['db_host'] ?? 'localhost') ?: 'localhost', 'db_name' => trim($_POST['db_name'] ?? ''),
        'db_user' => trim($_POST['db_user'] ?? ''), 'db_pass' => (string)($_POST['db_pass'] ?? '')];
  try {
    $db = new PDO('mysql:host=' . $c['db_host'] . ';dbname=' . $c['db_name'] . ';charset=utf8mb4', $c['db_user'], $c['db_pass'],
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
    if (file_put_contents($cfgFile, "<?php\nreturn " . var_export($c, true) . ";\n", LOCK_EX) === false) throw new RuntimeException('write');
    @chmod($cfgFile, 0600);
    @unlink(__FILE__);
    $msg = 'تم التركيب. القاعدة جاهزة وحُذف ملف التركيب.'; $done = true;
  } catch (Throwable $e) { $msg = 'تعذّر الاتصال أو التركيب. تأكد من اسم القاعدة والمستخدم وكلمة المرور.'; }
}
?><!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>تركيب جدول دوامي</title>
<style>body{font-family:system-ui,sans-serif;background:#efe8d8;color:#1b241c;margin:0;padding:24px}main{max-width:440px;margin:auto;background:#fbf8f0;border:1px solid #d9d0bb;border-radius:18px;padding:20px}
label{display:block;margin:12px 0 4px;font-weight:600}input{width:100%;box-sizing:border-box;min-height:44px;border-radius:10px;border:1px solid #d9d0bb;padding:0 10px;font:inherit}
button,a.b{display:block;text-align:center;width:100%;margin-top:18px;min-height:48px;border:0;border-radius:12px;background:#c2410c;color:#fff;font:inherit;font-weight:700;text-decoration:none;line-height:48px}p.m{font-weight:600}</style></head>
<body><main><h1>تركيب جدول دوامي</h1>
<?php if ($msg): ?><p class="m"><?= $h($msg) ?></p><?php endif; ?>
<?php if ($done): ?><a class="b" href="./">افتح المنصة</a>
<?php else: ?>
<p>أدخل بيانات قاعدة MySQL التي أنشأتها في hPanel. تُحفظ في ملف config.php على السيرفر فقط.</p>
<form method="post" autocomplete="off">
<label for="h">الخادم</label><input id="h" name="db_host" value="localhost" dir="ltr">
<label for="n">اسم القاعدة</label><input id="n" name="db_name" required dir="ltr" value="<?= $h($_POST['db_name'] ?? '') ?>">
<label for="u">اسم المستخدم</label><input id="u" name="db_user" required dir="ltr" value="<?= $h($_POST['db_user'] ?? '') ?>">
<label for="p">كلمة المرور</label><input id="p" name="db_pass" type="password" required dir="ltr">
<button type="submit">ركّب</button></form>
<?php endif; ?></main></body></html>
