-- جدول دوامي: جدول واحد عام، بياناته الأولية تُدخل مرة واحدة فقط
-- جدول owner يقبل صفاً واحداً فقط (id ثابت = 1)، ولا يوجد في الواجهة أي مسار للتعديل.
CREATE TABLE IF NOT EXISTS owner (
  id            TINYINT UNSIGNED NOT NULL DEFAULT 1,
  name          VARCHAR(40)  NOT NULL DEFAULT '',
  anchor_date   DATE         NOT NULL,          -- تاريخ استلام معروف
  anchor_time   TIME         NOT NULL,          -- وقت الاستلام
  duty_hours    DECIMAL(5,1) NOT NULL,          -- مدة الاستلام بالساعات
  rest_hours    DECIMAL(5,1) NOT NULL,          -- مدة الراحة بالساعات
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT owner_single_row CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
