-- جدول دوامي: حساب برقم الجوال ورمز سري، جدول واحد لكل حساب، واشتراك بتاريخ انتهاء.
CREATE TABLE IF NOT EXISTS users (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  phone       CHAR(10)     NOT NULL,          -- بصيغة 05XXXXXXXX
  pin_hash    VARCHAR(255) NOT NULL,          -- password_hash() وليس الرمز نفسه
  expires_at  DATETIME     NOT NULL,          -- نهاية الاشتراك (توقيت الرياض)
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS profiles (
  user_id      INT UNSIGNED NOT NULL,          -- جدول واحد فقط لكل حساب، INSERT فقط
  name         VARCHAR(40)  NOT NULL DEFAULT '',
  anchor_date  DATE         NOT NULL,
  anchor_time  TIME         NOT NULL,
  duty_hours   DECIMAL(5,1) NOT NULL,
  rest_hours   DECIMAL(5,1) NOT NULL,
  created_at   DATETIME     NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_profile_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- أكواد مجانية تُستخدم مرة واحدة
CREATE TABLE IF NOT EXISTS codes (
  code        VARCHAR(16)  NOT NULL,
  days        SMALLINT UNSIGNED NOT NULL,
  note        VARCHAR(60)  NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL,
  used_by     INT UNSIGNED NULL,
  used_at     DATETIME     NULL,
  PRIMARY KEY (code),
  CONSTRAINT fk_code_user FOREIGN KEY (used_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- سجل التمديدات (من اللوحة أو بكود)
CREATE TABLE IF NOT EXISTS extensions (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  days        SMALLINT UNSIGNED NOT NULL,
  source      VARCHAR(20)  NOT NULL,          -- admin أو code:XXXX
  new_expiry  DATETIME     NOT NULL,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY ix_user (user_id),
  CONSTRAINT fk_ext_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- اشتراكات إشعارات المتصفح
CREATE TABLE IF NOT EXISTS push_subs (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  endpoint    VARCHAR(700) NOT NULL,
  ep_hash     CHAR(64)     NOT NULL,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ep (ep_hash),
  KEY ix_user (user_id),
  CONSTRAINT fk_push_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- تنبيهات أُرسلت، حتى لا يتكرر التنبيه لنفس الاستلام
CREATE TABLE IF NOT EXISTS push_sent (
  user_id     INT UNSIGNED NOT NULL,
  shift_start DATETIME     NOT NULL,
  sent_at     DATETIME     NOT NULL,
  PRIMARY KEY (user_id, shift_start),
  CONSTRAINT fk_sent_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- للحد من المحاولات المتكررة
CREATE TABLE IF NOT EXISTS attempts (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  key_hash    CHAR(64)    NOT NULL,
  kind        VARCHAR(10) NOT NULL,
  created_at  DATETIME    NOT NULL,
  PRIMARY KEY (id),
  KEY ix_key (key_hash, kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- حسابات عطّلها المالك (لا تدخل ولا ترى شيئاً حتى يعيد تنشيطها)
CREATE TABLE IF NOT EXISTS disabled_users (
  user_id     INT UNSIGNED NOT NULL,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_dis_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- أرقام يسمح المالك بتسجيلها (أي رقم غير موجود هنا يُعامل كأنه مستخدم من قبل)
CREATE TABLE IF NOT EXISTS allowed_phones (
  phone       CHAR(10)     NOT NULL,
  days        SMALLINT UNSIGNED NOT NULL,      -- مدة الاشتراك الأولى عند التسجيل
  note        VARCHAR(60)  NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
