<?php
// لا تحتاج هذا الملف عادةً: setup.php ينشئ config.php تلقائياً (مع مفاتيح الإشعارات وكلمة سر اللوحة).
// الأسعار ونص الدفع ورقم الواتساب في settings.php.
return [
  'db_host' => 'localhost',
  'db_name' => '',
  'db_user' => '',
  'db_pass' => '',
  'admin_pass_hash' => '',   // password_hash('كلمة السر', PASSWORD_DEFAULT)
  'cron_key' => '',
  'site_url' => 'https://iahmed.hosban.net',
  'vapid_public' => '',
  'vapid_private_pem' => '',
];
