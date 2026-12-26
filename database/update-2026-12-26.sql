-- Only for a "tripnest" database created before 26 December 2026.
-- Import once in phpMyAdmin; existing data is kept.
-- New databases do not need this: schema.sql already includes it.
ALTER TABLE accommodations
  ADD COLUMN reviewer_note VARCHAR(500) NULL AFTER status;

ALTER TABLE saved_places
  ADD COLUMN accommodation_id INT UNSIGNED NULL AFTER attraction_id,
  ADD UNIQUE (user_id, accommodation_id),
  ADD FOREIGN KEY (accommodation_id) REFERENCES accommodations(id) ON DELETE CASCADE;

ALTER TABLE itinerary_entries
  ADD COLUMN category ENUM('ACCOMMODATION','FOOD','TRANSPORT','ACTIVITIES','OTHER')
    NOT NULL DEFAULT 'OTHER' AFTER title;
