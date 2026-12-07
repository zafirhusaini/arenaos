-- ArenaOS migration 002. Apply after 001 with the scheduler stopped.
-- Standardize event session time for Malaysian wall-clock DATETIME values.
SET SESSION time_zone = '+08:00';
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

ALTER EVENT evt_auto_recover
  ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE DISABLE;
ALTER EVENT evt_expire_bookings
  ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE;
ALTER EVENT evt_complete_bookings
  ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_complete_bookings$$
CREATE PROCEDURE sp_complete_bookings()
BEGIN
    DECLARE v_last INT DEFAULT 0;
    DECLARE v_id INT;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    completion_loop: LOOP
        SELECT MIN(booking_id) INTO v_id FROM bookings
        WHERE booking_id>v_last AND status='confirmed' AND end_datetime<=NOW();

        IF v_id IS NULL THEN LEAVE completion_loop; END IF;
        SET v_last=v_id;
        START TRANSACTION;
        UPDATE bookings SET status='completed'
        WHERE booking_id=v_id AND status='confirmed' AND end_datetime<=NOW();

        IF ROW_COUNT()=1 THEN
            INSERT IGNORE INTO notifications(user_id,booking_id,message,deduplication_key)
            SELECT recipient_id,v_id,'Your reservation has ended.',CONCAT('COMPLETE-',v_id,'-',recipient_id)
            FROM (
                SELECT user_id AS recipient_id FROM bookings
                WHERE booking_id=v_id AND booking_type='private'
                UNION
                SELECT user_id FROM participants WHERE booking_id=v_id AND status='active'
            ) recipients;
        END IF;
        COMMIT;
    END LOOP;
END$$
DELIMITER ;
