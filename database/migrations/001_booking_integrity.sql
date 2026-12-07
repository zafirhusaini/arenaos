-- ArenaOS migration 001. Apply once during maintenance after backup.
-- No historical records are rewritten. The recovery event stays disabled.
ALTER EVENT evt_auto_recover DISABLE;
ALTER TABLE bookings ADD COLUMN recovery_arrangement VARCHAR(100) NULL;
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';
DELIMITER $$
DROP PROCEDURE IF EXISTS sp_process_payment$$
CREATE PROCEDURE `sp_process_payment` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_amount` DECIMAL(10,2), IN `p_type` VARCHAR(20), IN p_request VARCHAR(40))   BEGIN

    IF p_amount IS NULL OR p_amount <= 0
       OR p_type IS NULL
       OR p_type NOT IN ('initial','recovery') THEN

        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid payment';

    END IF;

    INSERT INTO payments (
        booking_id,
        user_id,
        amount,
        transaction_type,
        payment_status,
        payment_date,
        transaction_reference
    )
    VALUES (
        p_booking_id,
        p_user_id,
        p_amount,
        p_type,
        'successful',
        NOW(),
        COALESCE(p_request,CONCAT('PAY-',UUID()))
    );

END$$

DROP PROCEDURE IF EXISTS sp_create_booking$$
CREATE PROCEDURE `sp_create_booking` (IN `p_user_id` INT, IN `p_facility_id` INT, IN `p_format_id` INT, IN `p_type` VARCHAR(20), IN `p_start` DATETIME, IN `p_end` DATETIME, IN `p_players` INT, IN p_quote DECIMAL(10,2), IN p_share DECIMAL(10,2), IN p_request VARCHAR(40)) booking: BEGIN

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
          AND status = 'active'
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

    IF v_capacity IS NULL THEN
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
          AND status = 'active';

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

    IF NOT (v_total <=> p_quote) OR NOT (v_fee <=> p_share) THEN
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
          AND status = 'active'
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
       OR v_recovery = 'financial_offer'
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
CREATE PROCEDURE `sp_cancel_booking` (IN `p_booking_id` INT, IN `p_user_id` INT, IN p_spots INT, IN p_request VARCHAR(40)) cancelling: BEGIN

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
        IF p_spots IS NULL THEN SET p_spots=v_spots; END IF;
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

DROP PROCEDURE IF EXISTS sp_auto_recover$$
CREATE PROCEDURE `sp_auto_recover` ()   BEGIN

    DECLARE v_booking INT;
    DECLARE v_joined INT;
    DECLARE v_min INT;
    DECLARE v_balance DECIMAL(10,2);
    DECLARE v_alternative VARCHAR(100);
    DECLARE v_total DECIMAL(10,2);
    DECLARE v_start DATETIME;
    DECLARE v_recovery VARCHAR(30);
    DECLARE v_status VARCHAR(30);
    DECLARE v_payment INT;
    DECLARE v_refund DECIMAL(10,2);
    DECLARE v_last INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    recovery_loop: LOOP

        SELECT MIN(booking_id)
        INTO v_booking
        FROM bookings
        WHERE booking_id > v_last
          AND booking_type = 'community'
          AND status IN ('forming','at_risk')
          AND NOW() >= DATE_SUB(
              start_datetime,INTERVAL 2 HOUR
          );

        IF v_booking IS NULL THEN
            LEAVE recovery_loop;
        END IF;

        SET v_last = v_booking;

        SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    START TRANSACTION;

        SELECT
            min_players,
            total_amount,
            start_datetime,
            recovery_status,
            status
        INTO
            v_min,
            v_total,
            v_start,
            v_recovery,
            v_status
        FROM bookings
        WHERE booking_id = v_booking
        FOR UPDATE;

        IF v_status NOT IN ('forming','at_risk') THEN
            COMMIT;
            ITERATE recovery_loop;
        END IF;

        SELECT COALESCE(SUM(player_count),0)
        INTO v_joined
        FROM participants
        WHERE booking_id = v_booking
          AND status = 'active';

        SET v_alternative=NULL;
        SELECT CASE WHEN s.sport_name='Badminton' AND g.format_name='Doubles'
             AND v_joined=2 AND v_joined>=v_min AND b.player_count=4
             THEN 'Badminton singles (recreational)' END INTO v_alternative
        FROM bookings b JOIN game_formats g ON g.format_id=b.format_id
        JOIN sports s ON s.sport_id=g.sport_id WHERE b.booking_id=v_booking;
        SELECT v_total-COALESCE(SUM(IF(transaction_type='refund',-amount,amount)),0)
          INTO v_balance FROM payments WHERE booking_id=v_booking AND payment_status='successful';
        -- Final deadline: cancel unsuccessful session

        IF NOW() >= DATE_SUB(v_start,INTERVAL 1 HOUR) THEN

            UPDATE bookings
            SET status = 'cancelled',
                recovery_status = 'failed'
            WHERE booking_id = v_booking;

            INSERT IGNORE INTO notifications (
                user_id,booking_id,message,deduplication_key
            )
            SELECT
                user_id,
                booking_id,
                'Recovery failed. Session cancelled and refunded.',
                CONCAT('FAIL-',booking_id,'-',user_id)
            FROM participants
            WHERE booking_id = v_booking
              AND status = 'active';

            UPDATE participants
            SET status = 'cancelled'
            WHERE booking_id = v_booking
              AND status IN ('active','pending_payment');

            refund_loop: LOOP

                SET v_payment = NULL;

                SELECT MIN(p.payment_id)
                INTO v_payment
                FROM payments p
                WHERE p.booking_id = v_booking
                  AND p.payment_status = 'successful'
                  AND p.transaction_type IN ('initial','recovery')
                  AND p.amount > (
                      SELECT COALESCE(SUM(r.amount),0)
                      FROM payments r
                      WHERE r.original_payment_id = p.payment_id
                        AND r.payment_status = 'successful'
                        AND r.transaction_type = 'refund'
                  );

                IF v_payment IS NULL THEN
                    LEAVE refund_loop;
                END IF;

                SELECT p.amount - (
                    SELECT COALESCE(SUM(r.amount),0)
                    FROM payments r
                    WHERE r.original_payment_id = p.payment_id
                      AND r.payment_status = 'successful'
                      AND r.transaction_type = 'refund'
                )
                INTO v_refund
                FROM payments p
                WHERE p.payment_id = v_payment;

                CALL sp_process_refund(
                    v_payment,v_refund
                );

            END LOOP;

        -- Financial recovery stage

        ELSEIF NOW() >= DATE_SUB(
            v_start,INTERVAL 90 MINUTE
        ) THEN

            IF v_recovery <> 'financial_offer'
               AND v_alternative IS NOT NULL AND v_balance >= 0 THEN

                UPDATE bookings
                SET status = 'at_risk',
                    recovery_status = 'financial_offer', recovery_arrangement=v_alternative
                WHERE booking_id = v_booking;

                UPDATE participants p
                JOIN (
                  SELECT participant_id, SUM(player_count) OVER (ORDER BY participant_id) AS running_spots,player_count
                  FROM participants WHERE booking_id=v_booking AND status='active'
                ) allocation ON allocation.participant_id=p.participant_id
                SET p.recovery_decision='pending', p.recovery_fee=
                    ROUND(v_balance*allocation.running_spots/v_joined,2)
                    - ROUND(v_balance*(allocation.running_spots-allocation.player_count)/v_joined,2);

                INSERT IGNORE INTO notifications (
                    user_id,booking_id,message,deduplication_key
                )
                SELECT
                    user_id,
                    booking_id,
                    CONCAT(
                        CONCAT('Recovery offer for ',v_alternative,': additional RM'),
                        recovery_fee,
                        '. Please accept or decline.'
                    ),
                    CONCAT('OFFER-',booking_id,'-',user_id)
                FROM participants
                WHERE booking_id = v_booking
                  AND status = 'active';

            END IF;

        -- Player search stage

        ELSEIF v_recovery = 'not_started' THEN

            UPDATE bookings
            SET status = 'at_risk',
                recovery_status = 'player_search'
            WHERE booking_id = v_booking;

            INSERT IGNORE INTO notifications (
                user_id,booking_id,message,deduplication_key
            )
            SELECT
                user_id,
                booking_id,
                'Warning: Your community session needs more players.',
                CONCAT('WARN-',booking_id,'-',user_id)
            FROM participants
            WHERE booking_id = v_booking
              AND status = 'active';

        END IF;

        COMMIT;

    END LOOP;

END$$

DROP PROCEDURE IF EXISTS sp_accept_recovery$$
CREATE PROCEDURE `sp_accept_recovery` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_decision` VARCHAR(20))   BEGIN

    DECLARE v_start DATETIME;
    DECLARE v_recovery VARCHAR(30);
    DECLARE v_status VARCHAR(30);
    DECLARE v_fee DECIMAL(10,2);
    DECLARE v_total DECIMAL(10,2);
    DECLARE v_net DECIMAL(10,2);
    DECLARE v_unaccepted INT;
    DECLARE v_arrangement VARCHAR(100);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    START TRANSACTION;

    SELECT start_datetime,recovery_status,status,total_amount,recovery_arrangement
    INTO v_start,v_recovery,v_status,v_total,v_arrangement
    FROM bookings
    WHERE booking_id = p_booking_id
    FOR UPDATE;

    IF v_start IS NULL
       OR v_status <> 'at_risk'
       OR v_recovery <> 'financial_offer'
       OR v_arrangement IS NULL
       OR NOW() < DATE_SUB(v_start,INTERVAL 90 MINUTE)
       OR NOT EXISTS(SELECT 1 FROM users WHERE user_id=p_user_id AND status='active' AND role='customer')
       OR NOW() >= DATE_SUB(v_start,INTERVAL 1 HOUR)
    THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Recovery offer unavailable';
    END IF;

    SELECT recovery_fee
    INTO v_fee
    FROM participants
    WHERE booking_id = p_booking_id
      AND user_id = p_user_id
      AND status = 'active'
      AND recovery_decision = 'pending'
    FOR UPDATE;

    IF v_fee IS NULL THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'No pending recovery offer';
    END IF;

    IF p_decision = 'accepted' THEN

        UPDATE participants
        SET recovery_decision = 'accepted'
        WHERE booking_id = p_booking_id
          AND user_id = p_user_id;

        IF v_fee > 0 THEN

            CALL sp_process_payment(
                p_booking_id,
                p_user_id,
                v_fee,
                'recovery',NULL
            );

        END IF;

    ELSEIF p_decision = 'declined' THEN

        UPDATE participants
        SET recovery_decision = 'declined'
        WHERE booking_id = p_booking_id
          AND user_id = p_user_id;

    ELSE

        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid recovery decision';

    END IF;

    SELECT COUNT(*)
    INTO v_unaccepted
    FROM participants
    WHERE booking_id = p_booking_id
      AND status = 'active'
      AND recovery_decision <> 'accepted';

    SELECT COALESCE(SUM(
        CASE
            WHEN transaction_type = 'refund'
            THEN -amount
            ELSE amount
        END
    ),0)
    INTO v_net
    FROM payments
    WHERE booking_id = p_booking_id
      AND payment_status = 'successful';

    IF v_unaccepted=0 AND v_net=v_total AND
       (SELECT COALESCE(SUM(player_count),0) FROM participants WHERE booking_id=p_booking_id AND status='active')=2 THEN

        UPDATE bookings
        SET status = 'confirmed',
            recovery_status = 'recovered'
        WHERE booking_id = p_booking_id;

        INSERT IGNORE INTO notifications (
            user_id,booking_id,message,deduplication_key
        )
        SELECT
            user_id,
            booking_id,
            'AutoRecover successful. Your session is confirmed.',
            CONCAT('RECOVERED-',booking_id,'-',user_id)
        FROM participants
        WHERE booking_id = p_booking_id
          AND status = 'active';

    END IF;

    COMMIT;

END$$
DROP PROCEDURE IF EXISTS sp_calculate_price$$
CREATE PROCEDURE `sp_calculate_price` (IN `p_facility_id` INT, IN `p_start` DATETIME, IN `p_end` DATETIME, OUT `p_total` DECIMAL(10,2))   BEGIN
    DECLARE v_peak DECIMAL(10,2);
    DECLARE v_offpeak DECIMAL(10,2);
    DECLARE v_peak_start TIME;
    DECLARE v_peak_end TIME;
    DECLARE v_open TIME;
    DECLARE v_close TIME;
    DECLARE v_minutes INT;
    DECLARE v_peak_minutes INT;

    SET p_total = NULL;

    SELECT peak_rate, off_peak_rate,
           peak_start, peak_end,
           opening_time, closing_time
    INTO v_peak, v_offpeak,
         v_peak_start, v_peak_end,
         v_open, v_close
    FROM facilities
    WHERE facility_id = p_facility_id
      AND status = 'active';

    IF v_peak IS NULL THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Facility is unavailable';
    END IF;

    IF p_start IS NULL OR p_end IS NULL
       OR p_end <= p_start THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid booking duration';
    END IF;

    IF DATE(p_start) <> DATE(p_end)
       OR TIME(p_start) < v_open
       OR TIME(p_end) > v_close THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Outside operating hours';
    END IF;

    SET v_minutes =
        TIMESTAMPDIFF(MINUTE, p_start, p_end);

    IF v_minutes < 1 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid rental duration';
    END IF;

    SET v_peak_minutes = GREATEST(
        0,
        TIMESTAMPDIFF(
            MINUTE,
            GREATEST(
                p_start,
                TIMESTAMP(DATE(p_start), v_peak_start)
            ),
            LEAST(
                p_end,
                TIMESTAMP(DATE(p_start), v_peak_end)
            )
        )
    );

    SET p_total = ROUND(
        (v_peak_minutes * v_peak + (v_minutes - v_peak_minutes) * v_offpeak) / 60,
        2
    );

    IF p_total <= 0 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Rental price must be positive';
    END IF;

END$$

DROP PROCEDURE IF EXISTS sp_allocate_facility$$
CREATE PROCEDURE `sp_allocate_facility` (IN `p_sport_id` INT, IN `p_start` DATETIME, IN `p_end` DATETIME, IN `p_players` INT, IN `p_budget` DECIMAL(10,2))   BEGIN

    SELECT
        q.facility_id,
        q.facility_name,
        q.rental_price
    FROM (
        SELECT
            f.facility_id,
            f.facility_name,

            ROUND((
                TIMESTAMPDIFF(
                    MINUTE,p_start,p_end
                ) * f.off_peak_rate
                +
                GREATEST(
                    0,
                    TIMESTAMPDIFF(
                        MINUTE,
                        GREATEST(
                            p_start,
                            TIMESTAMP(
                                DATE(p_start),
                                f.peak_start
                            )
                        ),
                        LEAST(
                            p_end,
                            TIMESTAMP(
                                DATE(p_start),
                                f.peak_end
                            )
                        )
                    )
                ) * (f.peak_rate - f.off_peak_rate)
                ) / 60,
                2
            ) AS rental_price

        FROM facilities f
        JOIN sports s
            ON f.sport_id = s.sport_id

        WHERE f.sport_id = p_sport_id
          AND f.status = 'active'
          AND s.status = 'active'
          AND f.max_capacity >= p_players
          AND p_players > 0
          AND p_end > p_start
          AND p_start > NOW()
          AND DATE(p_start) = DATE(p_end)
          AND TIME(p_start) >= f.opening_time
          AND TIME(p_end) <= f.closing_time

          AND NOT EXISTS (
              SELECT 1
              FROM bookings b
              WHERE b.facility_id = f.facility_id
                AND (
                    b.status IN (
                        'forming','at_risk','confirmed'
                    )
                    OR (
                        b.status = 'pending_payment'
                        AND b.payment_expiry_at > NOW()
                    )
                )
                AND b.start_datetime < p_end
                AND b.end_datetime > p_start
          )
    ) q

    WHERE q.rental_price > 0
      AND q.rental_price <= p_budget

    ORDER BY q.rental_price, q.facility_id
    LIMIT 1;

END$$
DELIMITER ;
