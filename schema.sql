-- جدول دوامي: حساب بالإيميل لكل شخص، ولكل حساب جدول واحد بياناته الأولية تُدخل مرة واحدة ولا تُعدّل.
CREATE TABLE IF NOT EXISTS users (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email       VARCHAR(190) NOT NULL,
  pass_hash   VARCHAR(255) NOT NULL,          -- password_hash() وليس كلمة المرور نفسها
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS profiles (
  user_id      INT UNSIGNED NOT NULL,          -- جدول واحد فقط لكل حساب
  name         VARCHAR(40)  NOT NULL DEFAULT '',
  anchor_date  DATE         NOT NULL,          -- تاريخ استلام معروف
  anchor_time  TIME         NOT NULL,          -- وقت الاستلام
  duty_hours   DECIMAL(5,1) NOT NULL,          -- مدة الاستلام بالساعات
  rest_hours   DECIMAL(5,1) NOT NULL,          -- مدة الراحة بالساعات
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_profile_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- للحد من محاولات الدخول والتسجيل المتكررة
CREATE TABLE IF NOT EXISTS attempts (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip_hash     CHAR(64)    NOT NULL,
  kind        VARCHAR(10) NOT NULL,            -- login أو register
  created_at  TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_ip (ip_hash, kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
