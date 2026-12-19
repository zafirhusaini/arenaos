-- Apply after 002 during maintenance. Only procedures change. Preserve grants.
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';
DELIMITER $$
DROP PROCEDURE IF EXISTS sp_create_booking$$
CREATE PROCEDURE `sp_create_booking` (IN `p_user_id` INT, IN `p_facility_id` INT, IN `p_format_id` INT, IN `p_type` VARCHAR(20), IN `p_start` DATETIME, IN `p_end` DATETIME, IN `p_players` INT, IN p_quote DECIMAL(10,2), IN p_share DECIMAL(10,2), IN p_request VARCHAR(40),
    IN p_sport INT, IN p_target INT, IN p_min INT) booking: BEGIN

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
      AND status = 'active'
    FOR UPDATE;

    IF EXISTS(SELECT 1 FROM payments WHERE transaction_reference=p_request AND user_id=p_user_id) THEN
        COMMIT;
        SELECT booking_id FROM payments WHERE transaction_reference=p_request AND user_id=p_user_id;
        LEAVE booking;
    END IF;
    IF p_request IS NULL OR SECOND(p_start)<>0 OR SECOND(p_end)<>0 THEN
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

        SET v_target = p_players;
        SET v_min = NULL;
        SET v_format = NULL;
        SET v_fee = v_total;
        SET v_status = 'confirmed';
        SET v_recovery = 'not_applicable';

    ELSEIF p_type = 'community' THEN

        IF p_start < DATE_ADD(NOW(),INTERVAL 3 HOUR)
           OR p_start > DATE_ADD(NOW(),INTERVAL 3 DAY) THEN

            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Outside community booking window';

        END IF;

        SELECT target_players,min_players
        INTO v_target,v_min
        FROM game_formats
        WHERE format_id = p_format_id
          AND sport_id = v_sport
          AND status = 'active' FOR SHARE;

        IF v_target IS NULL
           OR v_target > v_capacity
           OR p_players > v_target THEN

            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Invalid game format';

        END IF;

        SET v_format = p_format_id;

        SET v_fee = ROUND(
            v_total * p_players / v_target,2
        );

        SET v_recovery = 'not_started';

        IF p_players = v_target THEN
            SET v_status = 'confirmed';
        ELSE
            SET v_status = 'forming';
        END IF;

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
            'Community session created. Waiting for players.'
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

DROP PROCEDURE IF EXISTS sp_join_session$$
CREATE PROCEDURE `sp_join_session` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_players` INT, IN p_quote DECIMAL(10,2), IN p_request VARCHAR(40)) joining: BEGIN

    DECLARE v_target INT;
    DECLARE v_joined INT;
    DECLARE v_total DECIMAL(10,2);
    DECLARE v_paid DECIMAL(10,2);
    DECLARE v_fee DECIMAL(10,2);
    DECLARE v_start DATETIME;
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

    -- Lock session to prevent excess participants

    SELECT
        player_count,
        total_amount,
        start_datetime,
        status,
        recovery_status
    INTO
        v_target,
        v_total,
        v_start,
        v_status,
        v_recovery
    FROM bookings
    WHERE booking_id = p_booking_id
      AND booking_type = 'community'
    FOR UPDATE;

    IF EXISTS(SELECT 1 FROM payments WHERE transaction_reference=p_request AND user_id=p_user_id AND booking_id=p_booking_id) THEN
        COMMIT;
        SELECT p_booking_id AS booking_id;
        LEAVE joining;
    END IF;
    IF v_target IS NULL
       OR v_status NOT IN ('forming','at_risk')
       OR v_recovery NOT IN ('not_started','player_search')
       OR NOT EXISTS (
           SELECT 1 FROM bookings b JOIN facilities f USING(facility_id)
           JOIN sports s USING(sport_id)
           JOIN game_formats g ON g.format_id=b.format_id AND g.sport_id=f.sport_id
           WHERE b.booking_id=p_booking_id AND f.max_capacity>=v_target
             AND f.status='active' AND s.status='active' AND g.status='active' FOR SHARE
       )
       OR NOW() >= DATE_SUB(v_start,INTERVAL 90 MINUTE)
    THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Session is not open for joining';
    END IF;

    IF p_players IS NULL OR p_players < 1 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid player count';
    END IF;

    IF EXISTS (
        SELECT 1 FROM participants
        WHERE booking_id = p_booking_id
          AND user_id = p_user_id AND status IN ('active','pending_payment')
    ) THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Customer already has a participation record';
    END IF;

    SELECT COALESCE(SUM(player_count),0),
           COALESCE(SUM(participant_fee),0)
    INTO v_joined,v_paid
    FROM participants
    WHERE booking_id = p_booking_id
      AND status = 'active';

    IF v_joined + p_players > v_target THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Not enough player spots';
    END IF;

    -- Cumulative rounding reduces price differences

    SET v_fee = ROUND(
        v_total * (v_joined+p_players) / v_target,2
    ) - v_paid;

    IF NOT (v_fee <=> p_quote) OR p_request IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Joining fee changed. Review the new quote.';
    END IF;
    INSERT INTO participants (
        booking_id,
        user_id,
        player_count,
        participant_fee,
        status
    )
    VALUES (
        p_booking_id,
        p_user_id,
        p_players,
        v_fee,
        'active'
    ) ON DUPLICATE KEY UPDATE player_count=p_players,participant_fee=v_fee,status='active',
      recovery_fee=0,recovery_decision='not_requested',payment_expiry_at=NULL;

    CALL sp_process_payment(
        p_booking_id,p_user_id,v_fee,'initial',p_request
    );

    IF v_joined + p_players = v_target THEN
        IF (SELECT COALESCE(SUM(IF(transaction_type='refund',-amount,amount)),0)
            FROM payments WHERE booking_id=p_booking_id AND payment_status='successful') <> v_total THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Session ledger requires reconciliation';
        END IF;

        UPDATE bookings
        SET status = 'confirmed',
            recovery_status = IF(
                v_recovery = 'player_search',
                'recovered',
                'not_started'
            )
        WHERE booking_id = p_booking_id;

        INSERT IGNORE INTO notifications (
            user_id,booking_id,message,deduplication_key
        )
        SELECT
            user_id,
            booking_id,
            'All player spots are filled. Session confirmed.',
            CONCAT('FULL-',p_request,'-',user_id)
        FROM participants
        WHERE booking_id = p_booking_id
          AND status = 'active';

    ELSE

        INSERT IGNORE INTO notifications (
            user_id,booking_id,message,deduplication_key
        )
        VALUES (
            p_user_id,
            p_booking_id,
            'You have successfully joined the community session.',
            CONCAT('JOIN-',p_request)
        );

    END IF;

    COMMIT;

    SELECT
        p_booking_id AS booking_id,
        v_fee AS amount_paid,
        v_target-v_joined-p_players AS remaining_spots;

END$$

DROP PROCEDURE IF EXISTS sp_cancel_booking$$
CREATE PROCEDURE `sp_cancel_booking` (IN `p_booking_id` INT, IN `p_user_id` INT, IN p_spots INT, IN p_request VARCHAR(40),
    IN p_last_payment INT, IN p_expected_refund DECIMAL(10,2)) cancelling: BEGIN

    DECLARE v_owner INT;
    DECLARE v_type VARCHAR(20);
    DECLARE v_status VARCHAR(30);
    DECLARE v_start DATETIME;
    DECLARE v_payment INT;
    DECLARE v_refund DECIMAL(10,2);

    DECLARE v_remaining DECIMAL(10,2);
    DECLARE v_spots INT;
    DECLARE v_paid DECIMAL(10,2);
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    START TRANSACTION;

    SELECT user_id,booking_type,status,start_datetime
    INTO v_owner,v_type,v_status,v_start
    FROM bookings
    WHERE booking_id = p_booking_id
    FOR UPDATE;

    IF EXISTS(SELECT 1 FROM notifications WHERE user_id=p_user_id AND booking_id=p_booking_id
               AND deduplication_key=CONCAT('CANCEL-',p_request)) THEN
        COMMIT;
        LEAVE cancelling;
    END IF;
    IF p_request IS NULL OR NOT EXISTS(SELECT 1 FROM users WHERE user_id=p_user_id AND role='customer' AND status='active') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid customer request';
    END IF;
    IF v_owner IS NULL
       OR v_status NOT IN ('forming','confirmed','at_risk')
       OR NOW() >= DATE_SUB(v_start,INTERVAL 2 HOUR) THEN

        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Cancellation is not permitted';

    END IF;

    SELECT COALESCE(SUM(IF(transaction_type='refund',-amount,amount)),0) INTO v_remaining
      FROM payments WHERE booking_id=p_booking_id AND user_id=p_user_id AND payment_status='successful';
    -- Reject a stale review even if the customer has since rejoined at the same price.
    IF p_last_payment IS NULL OR NOT (p_last_payment <=> (
        SELECT MAX(payment_id) FROM payments
        WHERE booking_id=p_booking_id AND user_id=p_user_id AND payment_status='successful'
    )) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Your payments changed. Review cancellation again.';
    END IF;
    IF v_type = 'private' THEN

        IF v_owner <> p_user_id THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Not your booking';
        END IF;

        UPDATE bookings
        SET status = 'cancelled'
        WHERE booking_id = p_booking_id;

    ELSE

        IF NOT EXISTS (
            SELECT 1 FROM participants
            WHERE booking_id = p_booking_id
              AND user_id = p_user_id
              AND status = 'active'
        ) THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Active participation not found';
        END IF;

        SELECT player_count,participant_fee INTO v_spots,v_paid FROM participants
          WHERE booking_id=p_booking_id AND user_id=p_user_id AND status='active' FOR UPDATE;
        IF v_remaining<>v_paid OR p_spots IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check your participation and payment balance.';
        END IF;
        IF p_spots < 1 OR p_spots > v_spots THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid cancellation spot count';
        END IF;
        IF p_spots < v_spots THEN
            SET v_remaining=v_paid-ROUND(v_paid*(v_spots-p_spots)/v_spots,2);
            UPDATE participants SET player_count=v_spots-p_spots,participant_fee=v_paid-v_remaining
              WHERE booking_id=p_booking_id AND user_id=p_user_id;
        ELSE
            UPDATE participants SET status='cancelled' WHERE booking_id=p_booking_id AND user_id=p_user_id;
        END IF;

        IF EXISTS (
            SELECT 1 FROM participants
            WHERE booking_id = p_booking_id
              AND status = 'active'
        ) THEN

            UPDATE bookings
            SET status = 'forming',
                recovery_status = 'not_started'
            WHERE booking_id = p_booking_id;

        ELSE

            UPDATE bookings
            SET status = 'cancelled'
            WHERE booking_id = p_booking_id;

        END IF;

    END IF;

    IF v_remaining<=0 OR NOT (v_remaining <=> p_expected_refund) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund changed. Review cancellation again.';
    END IF;

    -- Refund outstanding refundable payments

    refund_loop: WHILE v_remaining > 0 DO

        SET v_payment = NULL;

        SELECT MIN(p.payment_id)
        INTO v_payment
        FROM payments p
        WHERE p.booking_id = p_booking_id
          AND p.user_id = p_user_id
          AND p.payment_status = 'successful'
          AND p.transaction_type IN ('initial','recovery')
          AND p.amount > (
              SELECT COALESCE(SUM(r.amount),0)
              FROM payments r
              WHERE r.original_payment_id = p.payment_id
                AND r.transaction_type = 'refund'
                AND r.payment_status = 'successful'
          );

        IF v_payment IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund ledger requires reconciliation';
        END IF;

        SELECT p.amount - (
            SELECT COALESCE(SUM(r.amount),0)
            FROM payments r
            WHERE r.original_payment_id = p.payment_id
              AND r.transaction_type = 'refund'
              AND r.payment_status = 'successful'
        )
        INTO v_refund
        FROM payments p
        WHERE p.payment_id = v_payment;

        SET v_refund=LEAST(v_refund,v_remaining);
        CALL sp_process_refund(v_payment,v_refund);
        SET v_remaining=v_remaining-v_refund;

    END WHILE;

    INSERT IGNORE INTO notifications (
        user_id,booking_id,message,deduplication_key
    )
    VALUES (
        p_user_id,
        p_booking_id,
        'Your cancellation was processed. Check payments for your refund.',
        CONCAT('CANCEL-',p_request)
    );

    COMMIT;

END$$
DELIMITER ;
