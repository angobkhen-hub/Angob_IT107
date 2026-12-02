-- MediQueue step 3: slot booking. Run ONCE in phpMyAdmin (angob > SQL tab).
-- Reasons are now stored encrypted, which makes them longer than plain text.
ALTER TABLE visits MODIFY reason VARCHAR(600) NOT NULL;

-- Link older visits (made before stations existed) to their station.
UPDATE visits v JOIN stations s ON s.name = v.barangay SET v.station_id = s.id WHERE v.station_id IS NULL;

-- Speeds up "my active bookings" and the no-show check.
ALTER TABLE visits ADD INDEX idx_user_status (user_id, status, visit_date);

-- Check these afterwards. Days use 1=Mon ... 7=Sun; NULL in services.days = every day the station is open.
SELECT * FROM services;
SELECT id, name, open_days, open_time, close_time, slot_minutes, slot_capacity FROM stations;