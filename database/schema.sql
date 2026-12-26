-- TripNest tables. Create an empty database called "tripnest" first,
-- then import this file, then import seed.sql for the demo data
-- (or seed-production.sql on a real website).
SET NAMES utf8mb4;

CREATE TABLE users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100) NOT NULL,
  email         VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('TRAVELLER','PROVIDER','ADMIN') NOT NULL DEFAULT 'TRAVELLER',
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed sign-ins only. Used to slow down password guessing.
CREATE TABLE login_attempts (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email        VARCHAR(190) NOT NULL,
  ip           VARCHAR(45) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug        VARCHAR(60) NOT NULL UNIQUE,
  name        VARCHAR(80) NOT NULL,
  kind        ENUM('DESTINATION','ATTRACTION','BOTH') NOT NULL DEFAULT 'BOTH',
  description VARCHAR(255) NULL,
  image       VARCHAR(255) NULL,
  sort        INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE destinations (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug           VARCHAR(140) NOT NULL UNIQUE,
  name           VARCHAR(120) NOT NULL,
  country        VARCHAR(80) NOT NULL DEFAULT 'Ghana',
  region         VARCHAR(80) NOT NULL,
  tagline        VARCHAR(200) NULL,
  summary        VARCHAR(500) NOT NULL,
  description    TEXT NOT NULL,
  hero_image     VARCHAR(255) NULL,
  hero_credit    VARCHAR(255) NULL,
  lat            DECIMAL(9,6) NULL,
  lng            DECIMAL(9,6) NULL,
  geo_precision  ENUM('exact','approximate') NOT NULL DEFAULT 'approximate',
  best_time      TEXT NULL,
  getting_there  TEXT NULL,
  getting_around TEXT NULL,
  gallery        JSON NOT NULL,
  tips           JSON NOT NULL,
  checklist      JSON NOT NULL,
  featured       TINYINT(1) NOT NULL DEFAULT 0,
  published      TINYINT(1) NOT NULL DEFAULT 1,
  content_status ENUM('SEED','VERIFIED') NOT NULL DEFAULT 'SEED',
  sort           INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE destination_categories (
  destination_id INT UNSIGNED NOT NULL,
  category_id    INT UNSIGNED NOT NULL,
  PRIMARY KEY (destination_id, category_id),
  FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE CASCADE,
  FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seasonal recommendations: one row per good month (1 = January)
CREATE TABLE destination_months (
  destination_id INT UNSIGNED NOT NULL,
  month          TINYINT UNSIGNED NOT NULL CHECK (month BETWEEN 1 AND 12),
  PRIMARY KEY (destination_id, month),
  FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attractions (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug           VARCHAR(140) NOT NULL UNIQUE,
  name           VARCHAR(120) NOT NULL,
  destination_id INT UNSIGNED NULL,
  region         VARCHAR(80) NOT NULL,
  nearest_town   VARCHAR(120) NULL,
  summary        VARCHAR(500) NOT NULL,
  description    TEXT NOT NULL,
  image          VARCHAR(255) NULL,
  lat            DECIMAL(9,6) NULL,
  lng            DECIMAL(9,6) NULL,
  geo_precision  ENUM('exact','approximate') NOT NULL DEFAULT 'approximate',
  hidden_gem     TINYINT(1) NOT NULL DEFAULT 0,
  featured       TINYINT(1) NOT NULL DEFAULT 0,
  published      TINYINT(1) NOT NULL DEFAULT 1,
  content_status ENUM('SEED','VERIFIED') NOT NULL DEFAULT 'SEED',
  FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attraction_categories (
  attraction_id INT UNSIGNED NOT NULL,
  category_id   INT UNSIGNED NOT NULL,
  PRIMARY KEY (attraction_id, category_id),
  FOREIGN KEY (attraction_id) REFERENCES attractions(id) ON DELETE CASCADE,
  FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE amenities (
  id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(60) NOT NULL UNIQUE,
  name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE accommodations (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug            VARCHAR(140) NOT NULL UNIQUE,
  name            VARCHAR(120) NOT NULL,
  destination_id  INT UNSIGNED NOT NULL,
  provider_id     INT UNSIGNED NOT NULL,
  type            ENUM('HOTEL','HOSTEL','APARTMENT') NOT NULL,
  price_per_night DECIMAL(10,2) NOT NULL,
  description     TEXT NOT NULL,
  address         VARCHAR(255) NULL,
  area            VARCHAR(120) NULL,
  lat             DECIMAL(9,6) NULL,
  lng             DECIMAL(9,6) NULL,
  phone           VARCHAR(30) NULL,
  whatsapp        VARCHAR(30) NULL,
  email           VARCHAR(190) NULL,
  image           VARCHAR(255) NULL,
  image_kind      VARCHAR(30) NOT NULL DEFAULT 'AREA_ILLUSTRATION',
  status          ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  reviewer_note   VARCHAR(500) NULL, -- why an admin rejected the listing
  published       TINYINT(1) NOT NULL DEFAULT 1,
  content_status  ENUM('SEED','VERIFIED') NOT NULL DEFAULT 'SEED',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (status, published, price_per_night),
  FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE RESTRICT,
  FOREIGN KEY (provider_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE accommodation_amenities (
  accommodation_id INT UNSIGNED NOT NULL,
  amenity_id       INT UNSIGNED NOT NULL,
  PRIMARY KEY (accommodation_id, amenity_id),
  FOREIGN KEY (accommodation_id) REFERENCES accommodations(id) ON DELETE CASCADE,
  FOREIGN KEY (amenity_id) REFERENCES amenities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each row saves one destination, one attraction or one stay
CREATE TABLE saved_places (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id        INT UNSIGNED NOT NULL,
  destination_id INT UNSIGNED NULL,
  attraction_id  INT UNSIGNED NULL,
  accommodation_id INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (user_id, destination_id),
  UNIQUE (user_id, attraction_id),
  UNIQUE (user_id, accommodation_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE CASCADE,
  FOREIGN KEY (attraction_id) REFERENCES attractions(id) ON DELETE CASCADE,
  FOREIGN KEY (accommodation_id) REFERENCES accommodations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE trips (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id        INT UNSIGNED NOT NULL,
  name           VARCHAR(120) NOT NULL,
  destination_id INT UNSIGNED NULL,
  start_date     DATE NULL,
  end_date       DATE NULL,
  travellers     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  notes          TEXT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE itinerary_entries (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  trip_id        INT UNSIGNED NOT NULL,
  entry_date     DATE NOT NULL,
  start_time     TIME NULL,
  title          VARCHAR(150) NOT NULL,
  category       ENUM('ACCOMMODATION','FOOD','TRANSPORT','ACTIVITIES','OTHER') NOT NULL DEFAULT 'OTHER',
  attraction_id  INT UNSIGNED NULL,
  notes          TEXT NULL,
  estimated_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
  sort           INT NOT NULL DEFAULT 0,
  FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE CASCADE,
  FOREIGN KEY (attraction_id) REFERENCES attractions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE budget_entries (
  id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  trip_id  INT UNSIGNED NOT NULL,
  category ENUM('ACCOMMODATION','FOOD','TRANSPORT','ACTIVITIES','OTHER') NOT NULL DEFAULT 'OTHER',
  label    VARCHAR(150) NOT NULL,
  amount   DECIMAL(10,2) NOT NULL DEFAULT 0,
  notes    TEXT NULL,
  FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daily cost per person in cedis, used by the budget estimator
CREATE TABLE budget_rates (
  style      ENUM('BUDGET','STANDARD','COMFORT') PRIMARY KEY,
  food       DECIMAL(10,2) NOT NULL,
  transport  DECIMAL(10,2) NOT NULL,
  activities DECIMAL(10,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- First-time traveller tips and preparation checklist
CREATE TABLE guide_items (
  id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind  ENUM('TIP','CHECKLIST') NOT NULL,
  title VARCHAR(150) NOT NULL,
  body  TEXT NULL,
  sort  INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
