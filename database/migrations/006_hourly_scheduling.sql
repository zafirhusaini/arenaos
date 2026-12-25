-- Apply after migration 005 in maintenance mode. Back up database first.
SET SESSION time_zone = '+08:00';
DELIMITER $$
DROP PROCEDURE IF EXISTS sp_create_booking$$
CREATE PROCEDURE `sp_create_booking` (IN `p_user_id` INT, IN `p_facility_id` INT, IN `p_format_id` INT, IN `p_type` VARCHAR(20), IN `p_start` DATETIME, IN `p_end` DATETIME, IN `p_players` INT, IN `p_quote` DECIMAL(10,2), IN `p_share` DECIMAL(10,2), IN `p_request` VARCHAR(40), IN `p_sport` INT, IN `p_target` INT, IN `p_min` INT)   booking: BEGIN

    DECLARE v_total DECIMAL(10,2);
    DECLARE v_fee DECIMAL(10,2);
    DECLARE v_available INT;
    DECLARE v_capacity INT;
    DECLARE v_sport INT;
    DECLARE v_target INT;
    DECLARE v_min INT;
    DECLARE v_booking INT;
    DECLARE v_format INT;
    DECLARE v_status VARCHAR(30);
    DECLARE v_recovery VARCHAR(30);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    START TRANSACTION;

    IF NOT EXISTS (
        SELECT 1 FROM users
        WHERE user_id = p_user_id
          AND role = 'customer'
          AND status = 'active' FOR SHARE
    ) THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid customer';
    END IF;

    -- Lock facility to prevent concurrent bookings

    SELECT max_capacity, sport_id
    INTO v_capacity, v_sport
    FROM facilities
    WHERE facility_id = p_facility_id
      AND status = 'active' AND booking_mode IN ('both',p_type)
    FOR UPDATE;

    IF EXISTS(SELECT 1 FROM payments WHERE transaction_reference=p_request AND user_id=p_user_id) THEN
        COMMIT;
        SELECT booking_id FROM payments WHERE transaction_reference=p_request AND user_id=p_user_id;
        LEAVE booking;
    END IF;
    IF p_request IS NULL OR p_request = '' OR SECOND(p_start)<>0 OR SECOND(p_end)<>0 OR MINUTE(p_start)<>0 OR MINUTE(p_end)<>0 OR TIMESTAMPDIFF(SECOND,p_start,p_end) NOT IN (3600,7200,10800) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid booking request';
    END IF;

    IF v_capacity IS NULL OR NOT (v_sport <=> p_sport)
       OR NOT EXISTS (SELECT 1 FROM sports WHERE sport_id=v_sport AND status='active' FOR SHARE) THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Facility unavailable';
    END IF;

    IF p_players IS NULL OR p_players < 1
       OR p_players > v_capacity THEN

        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid player count';

    END IF;

    CALL sp_check_availability(
        p_facility_id,p_start,p_end,v_available
    );

    IF v_available = 0 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Facility is already booked or unavailable';
    END IF;

    CALL sp_calculate_price(
        p_facility_id,p_start,p_end,v_total
    );

    IF p_type = 'private' THEN

        IF p_start < DATE_ADD(NOW(),INTERVAL 15 MINUTE)
           OR p_start > DATE_ADD(NOW(),INTERVAL 14 DAY) THEN

            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Outside private booking window';

        END IF;

        -- One exclusive reservation. No estimated attendance is collected.
        IF p_players <> 1 OR p_format_id IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Review the private court again.';
        END IF;
        SET v_target = 1;
        SET v_min = NULL;
        SET v_format = NULL;
        SET v_fee = v_total;
        SET v_status = 'confirmed';
        SET v_recovery = 'not_applicable';

    ELSEIF p_type = 'community' THEN

        IF p_start < DATE_ADD(NOW(),INTERVAL 3 HOUR)
           OR p_start > DATE_ADD(NOW(),INTERVAL 7 DAY) THEN

            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Outside community booking window';

        END IF;

        SELECT target_players,min_players
        INTO v_target,v_min
        FROM game_formats
        WHERE format_id = p_format_id
          AND sport_id = v_sport
          AND status = 'active' FOR SHARE;

        IF v_target IS NULL OR p_target IS NULL OR v_min < 1
           OR p_target < v_min OR (p_target = v_min AND v_capacity <> v_min) OR p_target > LEAST(v_capacity,v_target)
           OR p_players > p_target OR v_total*100 < p_target THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a valid game limit and available court.';
        END IF;

        SET v_target = p_target;
        SET v_format = p_format_id;
        SET v_fee = CEIL(v_total * 100 / v_min) * p_players / 100;
        SET v_recovery = 'not_applicable';
        SET v_status = 'forming';

    ELSE

        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid booking type';

    END IF;

    IF NOT (v_target <=> p_target) OR NOT (v_min <=> p_min)
       OR NOT (v_total <=> p_quote) OR NOT (v_fee <=> p_share) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Quote changed. Request a new quote.';
    END IF;
    INSERT INTO bookings (
        user_id,
        facility_id,
        format_id,
        booking_type,
        start_datetime,
        end_datetime,
        player_count,
        min_players,
        total_amount,
        recovery_status,
        player_limit,upfront_price_per_player,settlement_status,
        status
    )
    VALUES (
        p_user_id,
        p_facility_id,
        v_format,
        p_type,
        p_start,
        p_end,
        v_target,
        v_min,
        v_total,
        v_recovery,
        IF(p_type='community',v_target,NULL),
        IF(p_type='community',v_fee/p_players,NULL),
        IF(p_type='community','pending','not_applicable'),
        v_status
    );

    SET v_booking = LAST_INSERT_ID();

    IF p_type = 'community' THEN

        INSERT INTO participants (
            booking_id,
            user_id,
            player_count,
            participant_fee,
            status
        )
        VALUES (
            v_booking,
            p_user_id,
            p_players,
            v_fee,
            'active'
        );

    END IF;

    CALL sp_process_payment(
        v_booking,p_user_id,v_fee,'initial',p_request
    );

    INSERT IGNORE INTO notifications (
        user_id,booking_id,message,deduplication_key
    )
    VALUES (
        p_user_id,
        v_booking,
        IF(
            v_status = 'confirmed',
            'Your booking is confirmed.',
            'Game created. We will confirm the game or refund you 90 minutes before play.'
        ),
        CONCAT('CREATE-',v_booking,'-',p_user_id)
    );

    COMMIT;

    SELECT
        v_booking AS booking_id,
        v_total AS rental_amount,
        v_fee AS amount_paid,
        v_status AS booking_status;

END$$
DELIMITER ;
