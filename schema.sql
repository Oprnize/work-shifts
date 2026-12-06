-- جدول دوامي: لكل شخص جدول واحد، بياناته الأولية تُدخل مرة واحدة ولا تُعدّل.
CREATE TABLE IF NOT EXISTS profiles (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code_hash     CHAR(64)     NOT NULL,          -- SHA-256 لرمز الشخص الخاص، الرمز نفسه لا يُحفظ
  name          VARCHAR(40)  NOT NULL DEFAULT '',
  anchor_date   DATE         NOT NULL,          -- تاريخ استلام معروف
  anchor_time   TIME         NOT NULL,          -- وقت الاستلام
  duty_hours    DECIMAL(5,1) NOT NULL,          -- مدة الاستلام بالساعات
  rest_hours    DECIMAL(5,1) NOT NULL,          -- مدة الراحة بالساعات
  ip_hash       CHAR(64)     NOT NULL,          -- للحد من تكرار التسجيل من نفس الشبكة
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_code (code_hash),
  KEY ix_ip_time (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
