-- 蔵書管理アプリ スキーマ（MariaDB 10.x / utf8mb4）
SET NAMES utf8mb4;

-- アカウント（scripts/user.php で追加する。初期の本棚もそこで作る）
CREATE TABLE IF NOT EXISTS users (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username       VARCHAR(50) NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ログイン中の端末。Cookieの値そのものは保存せず、ハッシュだけを持つ
CREATE TABLE IF NOT EXISTS login_sessions (
  token_hash  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  user_id     INT UNSIGNED NOT NULL,
  expires_at  DATETIME NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (token_hash),
  KEY idx_sessions_expires (expires_at),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ログインの失敗（総当たり対策）
CREATE TABLE IF NOT EXISTS login_failures (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username   VARCHAR(50) NOT NULL,
  ip         VARCHAR(45) NOT NULL,
  failed_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_failures_at (failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 本棚（アカウントごと。物理的な場所。Kindle は is_digital=1 の仮想本棚）
CREATE TABLE IF NOT EXISTS shelves (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  name        VARCHAR(100) NOT NULL,
  sort_order  INT NOT NULL DEFAULT 0,
  is_digital  TINYINT(1) NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shelves_name (user_id, name),
  CONSTRAINT fk_shelves_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ジャンル（中身の分類。画面から追加・変更できる）
CREATE TABLE IF NOT EXISTS genres (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(100) NOT NULL,
  sort_order  INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_genres_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 書誌 ＋ 持ち主の読書状況（蔵書はアカウントごと。同じ本を2人が持てば2行になる）
CREATE TABLE IF NOT EXISTS books (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           INT UNSIGNED NOT NULL,   -- 持ち主
  isbn13            CHAR(13) NULL,
  asin              VARCHAR(10) NULL,        -- 紙の本は ISBN-10 と同じ。Amazonリンク用
  title             VARCHAR(500) NOT NULL,
  series_name       VARCHAR(255) NULL,       -- 作品のシリーズ名（例: 池袋ウエストゲートパーク）
  series_no         VARCHAR(20) NULL,        -- シリーズの巻（例: 22、外伝）
  author            VARCHAR(500) NULL,
  publisher         VARCHAR(255) NULL,
  published_year    SMALLINT NULL,
  published_on      DATE NULL,               -- 日付まで分かる場合（API取得時など）
  pages             INT NULL,
  format            ENUM('bunko','shinsho','tankobon','large','comic','magazine') NULL,  -- 形態
  genre_id          INT UNSIGNED NULL,       -- ジャンル
  series            VARCHAR(255) NULL,       -- レーベル（例: 祥伝社文庫、モーニングKC）
  ndc               VARCHAR(20) NULL,        -- 日本十進分類（NDL由来）
  size_cm           TINYINT UNSIGNED NULL,   -- 本の高さ（NDL由来）
  booklog_category  VARCHAR(50) NULL COMMENT 'ブクログ時代の分類（参考用）',
  cover_url         VARCHAR(500) NULL,
  reading_status    ENUM('tsundoku','reading','read') NOT NULL DEFAULT 'tsundoku',
  rating            TINYINT NULL,            -- 1〜5、未評価は NULL
  review            TEXT NULL,
  memo              TEXT NULL,
  needs_paper_isbn  TINYINT(1) NOT NULL DEFAULT 0,  -- Kindle版で登録されていて紙版に置き換えが必要
  source            VARCHAR(20) NULL,        -- booklog / manual / ndl / rakuten など
  ndl_checked_at    DATETIME NULL,           -- NDLで書誌を確認した日時
  registered_at    DATETIME NULL,           -- 元サービスでの登録日時
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_books_isbn13 (user_id, isbn13),
  KEY idx_books_asin (asin),
  KEY idx_books_status (reading_status),
  KEY idx_books_format (format),
  KEY idx_books_genre (genre_id),
  CONSTRAINT fk_books_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_books_genre FOREIGN KEY (genre_id) REFERENCES genres(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 所有している現物（1冊ごと。同じ本を2冊持つ・売却済みも表現できる）
CREATE TABLE IF NOT EXISTS copies (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  book_id      INT UNSIGNED NOT NULL,
  shelf_id     INT UNSIGNED NULL,           -- 売却済みなどは NULL 可
  status       ENUM('owned','sold','lost','lent') NOT NULL DEFAULT 'owned',
  acquired_on  DATE NULL,
  note         VARCHAR(500) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_copies_book (book_id),
  KEY idx_copies_shelf (shelf_id),
  CONSTRAINT fk_copies_book  FOREIGN KEY (book_id)  REFERENCES books(id)   ON DELETE CASCADE,
  CONSTRAINT fk_copies_shelf FOREIGN KEY (shelf_id) REFERENCES shelves(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 読書記録（再読は行を追加する）
CREATE TABLE IF NOT EXISTS reading_logs (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  book_id      INT UNSIGNED NOT NULL,
  started_on   DATE NULL,
  finished_on  DATE NULL,
  note         TEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_logs_book (book_id),
  KEY idx_logs_finished (finished_on),
  CONSTRAINT fk_logs_book FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- タグ
CREATE TABLE IF NOT EXISTS tags (
  id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name  VARCHAR(100) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tags_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS book_tags (
  book_id  INT UNSIGNED NOT NULL,
  tag_id   INT UNSIGNED NOT NULL,
  PRIMARY KEY (book_id, tag_id),
  KEY idx_book_tags_tag (tag_id),
  CONSTRAINT fk_bt_book FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE,
  CONSTRAINT fk_bt_tag  FOREIGN KEY (tag_id)  REFERENCES tags(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 初期のジャンル
INSERT IGNORE INTO genres (name, sort_order) VALUES
  ('小説',                       10),
  ('エッセイ・ノンフィクション', 20),
  ('ビジネス・自己啓発',         30),
  ('経済・社会',                 40),
  ('技術・専門',                 50),
  ('学習・資格',                 60),
  ('趣味・実用',                 70),
  ('漫画',                       80),
  ('その他',                     99);
