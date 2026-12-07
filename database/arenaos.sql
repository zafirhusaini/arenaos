-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: Dec 07, 2026 at 04:53 PM
-- Server version: 8.4.3
-- PHP Version: 8.3.33

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `arenaos`
--

DELIMITER $$
--
-- Procedures
--
CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_accept_recovery` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_decision` VARCHAR(20))   BEGIN

    DECLARE v_start DATETIME;
    DECLARE v_recovery VARCHAR(30);
    DECLARE v_status VARCHAR(30);
    DECLARE v_fee DECIMAL(10,2);
    DECLARE v_total DECIMAL(10,2);
    DECLARE v_net DECIMAL(10,2);
    DECLARE v_unaccepted INT;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT start_datetime,recovery_status,status,total_amount
    INTO v_start,v_recovery,v_status,v_total
    FROM bookings
    WHERE booking_id = p_booking_id
    FOR UPDATE;

    IF v_start IS NULL
       OR v_status <> 'at_risk'
       OR v_recovery <> 'financial_offer'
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
                'recovery'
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

    IF v_unaccepted = 0 AND v_net = v_total THEN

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

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_allocate_facility` (IN `p_sport_id` INT, IN `p_start` DATETIME, IN `p_end` DATETIME, IN `p_players` INT, IN `p_budget` DECIMAL(10,2))   BEGIN

    SELECT
        q.facility_id,
        q.facility_name,
        q.rental_price
    FROM (
        SELECT
            f.facility_id,
            f.facility_name,

            ROUND(
                TIMESTAMPDIFF(
                    MINUTE,p_start,p_end
                ) / 60 * f.off_peak_rate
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
                ) / 60
                * (f.peak_rate - f.off_peak_rate),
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

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_auto_recover` ()   BEGIN

    DECLARE v_booking INT;
    DECLARE v_joined INT;
    DECLARE v_min INT;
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
               AND v_joined >= v_min THEN

                UPDATE bookings
                SET status = 'at_risk',
                    recovery_status = 'financial_offer'
                WHERE booking_id = v_booking;

                UPDATE participants
                SET recovery_decision = 'pending',
                    recovery_fee = GREATEST(
                        ROUND(
                            v_total * player_count /
                            v_joined,2
                        ) - participant_fee,
                        0
                    )
                WHERE booking_id = v_booking
                  AND status = 'active';

                INSERT IGNORE INTO notifications (
                    user_id,booking_id,message,deduplication_key
                )
                SELECT
                    user_id,
                    booking_id,
                    CONCAT(
                        'Recovery offer: Additional RM',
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

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_calculate_price` (IN `p_facility_id` INT, IN `p_start` DATETIME, IN `p_end` DATETIME, OUT `p_total` DECIMAL(10,2))   BEGIN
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
        (v_peak_minutes / 60) * v_peak
        +
        ((v_minutes - v_peak_minutes) / 60)
        * v_offpeak,
        2
    );

    IF p_total <= 0 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Rental price must be positive';
    END IF;

END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_cancel_booking` (IN `p_booking_id` INT, IN `p_user_id` INT)   BEGIN

    DECLARE v_owner INT;
    DECLARE v_type VARCHAR(20);
    DECLARE v_status VARCHAR(30);
    DECLARE v_start DATETIME;
    DECLARE v_payment INT;
    DECLARE v_refund DECIMAL(10,2);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT user_id,booking_type,status,start_datetime
    INTO v_owner,v_type,v_status,v_start
    FROM bookings
    WHERE booking_id = p_booking_id
    FOR UPDATE;

    IF v_owner IS NULL
       OR v_status NOT IN ('forming','confirmed','at_risk')
       OR NOW() >= DATE_SUB(v_start,INTERVAL 2 HOUR) THEN

        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Cancellation is not permitted';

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

        UPDATE participants
        SET status = 'cancelled'
        WHERE booking_id = p_booking_id
          AND user_id = p_user_id;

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

    refund_loop: LOOP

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
            LEAVE refund_loop;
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

        CALL sp_process_refund(v_payment,v_refund);

    END LOOP;

    INSERT IGNORE INTO notifications (
        user_id,booking_id,message,deduplication_key
    )
    VALUES (
        p_user_id,
        p_booking_id,
        'Your reservation has been cancelled and refunded.',
        CONCAT('CANCEL-',p_booking_id,'-',p_user_id)
    );

    COMMIT;

END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_check_availability` (IN `p_facility_id` INT, IN `p_start` DATETIME, IN `p_end` DATETIME, OUT `p_available` INT)   BEGIN

    SELECT CASE
        WHEN EXISTS (
            SELECT 1
            FROM facilities f
            JOIN sports s ON f.sport_id = s.sport_id
            WHERE f.facility_id = p_facility_id
              AND f.status = 'active'
              AND s.status = 'active'
              AND p_end > p_start
              AND DATE(p_start) = DATE(p_end)
              AND TIME(p_start) >= f.opening_time
              AND TIME(p_end) <= f.closing_time
        )
        AND NOT EXISTS (
            SELECT 1
            FROM bookings b
            WHERE b.facility_id = p_facility_id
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
        THEN 1
        ELSE 0
    END INTO p_available;

END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_complete_bookings` ()   BEGIN

    UPDATE bookings
    SET status = 'completed'
    WHERE status = 'confirmed'
      AND end_datetime <= NOW();

END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_create_booking` (IN `p_user_id` INT, IN `p_facility_id` INT, IN `p_format_id` INT, IN `p_type` VARCHAR(20), IN `p_start` DATETIME, IN `p_end` DATETIME, IN `p_players` INT)   BEGIN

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
        v_booking,p_user_id,v_fee,'initial'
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

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_expire_bookings` ()   BEGIN

    UPDATE bookings
    SET status = 'expired'
    WHERE status = 'pending_payment'
      AND payment_expiry_at <= NOW();

    UPDATE participants
    SET status = 'expired'
    WHERE status = 'pending_payment'
      AND payment_expiry_at <= NOW();

END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_join_session` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_players` INT)   BEGIN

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
          AND user_id = p_user_id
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
    );

    CALL sp_process_payment(
        p_booking_id,p_user_id,v_fee,'initial'
    );

    IF v_joined + p_players = v_target THEN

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
            CONCAT('FULL-',booking_id,'-',user_id)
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
            CONCAT('JOIN-',p_booking_id,'-',p_user_id)
        );

    END IF;

    COMMIT;

    SELECT
        p_booking_id AS booking_id,
        v_fee AS amount_paid,
        v_target-v_joined-p_players AS remaining_spots;

END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_process_payment` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_amount` DECIMAL(10,2), IN `p_type` VARCHAR(20))   BEGIN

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
        CONCAT('PAY-',UUID())
    );

END$$

CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_process_refund` (IN `p_payment_id` INT, IN `p_amount` DECIMAL(10,2))   BEGIN

    DECLARE v_booking INT;
    DECLARE v_user INT;
    DECLARE v_amount DECIMAL(10,2);
    DECLARE v_refunded DECIMAL(10,2);

    SELECT booking_id, user_id, amount
    INTO v_booking, v_user, v_amount
    FROM payments
    WHERE payment_id = p_payment_id
      AND transaction_type IN ('initial','recovery')
      AND payment_status = 'successful'
    FOR UPDATE;

    IF v_amount IS NULL THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Original payment not found';
    END IF;

    SELECT COALESCE(SUM(amount),0)
    INTO v_refunded
    FROM payments
    WHERE original_payment_id = p_payment_id
      AND transaction_type = 'refund'
      AND payment_status = 'successful';

    IF p_amount IS NULL OR p_amount <= 0
       OR p_amount > v_amount - v_refunded THEN

        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Invalid refund amount';

    END IF;

    INSERT INTO payments (
        booking_id,
        user_id,
        amount,
        transaction_type,
        payment_status,
        original_payment_id,
        transaction_reference
    )
    VALUES (
        v_booking,
        v_user,
        p_amount,
        'refund',
        'successful',
        p_payment_id,
        CONCAT('REF-',UUID())
    );

END$$

DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `bookings`
--

CREATE TABLE `bookings` (
  `booking_id` int NOT NULL,
  `user_id` int NOT NULL,
  `facility_id` int NOT NULL,
  `format_id` int DEFAULT NULL,
  `booking_type` enum('private','community') NOT NULL,
  `start_datetime` datetime NOT NULL,
  `end_datetime` datetime NOT NULL,
  `player_count` int NOT NULL,
  `min_players` int DEFAULT NULL,
  `total_amount` decimal(10,2) NOT NULL,
  `recovery_status` enum('not_applicable','not_started','player_search','financial_offer','recovered','failed') NOT NULL DEFAULT 'not_applicable',
  `status` enum('pending_payment','forming','at_risk','confirmed','completed','cancelled','expired') NOT NULL DEFAULT 'pending_payment',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `payment_expiry_at` datetime DEFAULT NULL
) ;

--
-- Dumping data for table `bookings`
--

INSERT INTO `bookings` (`booking_id`, `user_id`, `facility_id`, `format_id`, `booking_type`, `start_datetime`, `end_datetime`, `player_count`, `min_players`, `total_amount`, `recovery_status`, `status`, `created_at`, `payment_expiry_at`) VALUES
(1, 29, 2, NULL, 'private', '2024-01-02 10:00:00', '2024-01-02 12:00:00', 2, NULL, 40.00, 'not_applicable', 'cancelled', '2024-01-01 10:00:00', NULL),
(2, 28, 9, 7, 'community', '2024-01-12 20:00:00', '2024-01-12 22:00:00', 10, 6, 200.00, 'not_started', 'completed', '2024-01-11 20:00:00', NULL),
(3, 18, 3, 2, 'community', '2024-01-22 10:00:00', '2024-01-22 12:00:00', 4, 2, 50.00, 'recovered', 'completed', '2024-01-21 10:00:00', NULL),
(4, 15, 8, 5, 'community', '2024-02-03 14:00:00', '2024-02-03 16:00:00', 4, 2, 50.00, 'failed', 'cancelled', '2024-02-02 14:00:00', NULL),
(5, 23, 12, NULL, 'private', '2024-02-14 20:00:00', '2024-02-14 22:00:00', 4, NULL, 100.00, 'not_applicable', 'completed', '2024-02-13 20:00:00', NULL),
(6, 13, 4, NULL, 'private', '2024-02-25 12:00:00', '2024-02-25 14:00:00', 2, NULL, 50.00, 'not_applicable', 'cancelled', '2024-02-24 12:00:00', NULL),
(7, 10, 4, 2, 'community', '2024-03-05 18:00:00', '2024-03-05 20:00:00', 4, 2, 70.00, 'not_started', 'completed', '2024-03-04 18:00:00', NULL),
(8, 28, 5, 3, 'community', '2024-03-17 10:00:00', '2024-03-17 12:00:00', 10, 6, 140.00, 'recovered', 'completed', '2024-03-16 10:00:00', NULL),
(9, 30, 11, 9, 'community', '2024-03-27 12:00:00', '2024-03-27 14:00:00', 4, 2, 50.00, 'failed', 'cancelled', '2024-03-26 12:00:00', NULL),
(10, 20, 4, NULL, 'private', '2024-04-08 20:00:00', '2024-04-08 22:00:00', 4, NULL, 70.00, 'not_applicable', 'completed', '2024-04-07 20:00:00', NULL),
(11, 24, 3, NULL, 'private', '2024-04-19 20:00:00', '2024-04-19 22:00:00', 3, NULL, 70.00, 'not_applicable', 'cancelled', '2024-04-18 20:00:00', NULL),
(12, 27, 2, 2, 'community', '2024-04-29 18:00:00', '2024-04-29 20:00:00', 4, 2, 60.00, 'not_started', 'completed', '2024-04-28 18:00:00', NULL),
(13, 9, 2, 2, 'community', '2024-05-09 14:00:00', '2024-05-09 16:00:00', 4, 2, 40.00, 'recovered', 'completed', '2024-05-08 14:00:00', NULL),
(14, 30, 9, 7, 'community', '2024-05-20 20:00:00', '2024-05-20 22:00:00', 10, 6, 200.00, 'failed', 'cancelled', '2024-05-19 20:00:00', NULL),
(15, 11, 8, NULL, 'private', '2024-06-01 18:00:00', '2024-06-01 20:00:00', 3, NULL, 80.00, 'not_applicable', 'completed', '2024-05-31 18:00:00', NULL),
(16, 4, 3, NULL, 'private', '2024-06-11 18:00:00', '2024-06-11 20:00:00', 2, NULL, 70.00, 'not_applicable', 'cancelled', '2024-06-10 18:00:00', NULL),
(17, 18, 11, 9, 'community', '2024-06-21 18:00:00', '2024-06-21 20:00:00', 4, 2, 80.00, 'not_started', 'completed', '2024-06-20 18:00:00', NULL),
(18, 16, 1, 2, 'community', '2024-07-03 20:00:00', '2024-07-03 22:00:00', 4, 2, 60.00, 'recovered', 'completed', '2024-07-02 20:00:00', NULL),
(19, 13, 2, 2, 'community', '2024-07-14 18:00:00', '2024-07-14 20:00:00', 4, 2, 60.00, 'failed', 'cancelled', '2024-07-13 18:00:00', NULL),
(20, 8, 4, NULL, 'private', '2024-07-24 18:00:00', '2024-07-24 20:00:00', 2, NULL, 70.00, 'not_applicable', 'completed', '2024-07-23 18:00:00', NULL),
(21, 12, 2, NULL, 'private', '2024-08-05 10:00:00', '2024-08-05 12:00:00', 3, NULL, 40.00, 'not_applicable', 'cancelled', '2024-08-04 10:00:00', NULL),
(22, 32, 2, 2, 'community', '2024-08-14 18:00:00', '2024-08-14 20:00:00', 4, 2, 60.00, 'not_started', 'completed', '2024-08-13 18:00:00', NULL),
(23, 18, 1, 2, 'community', '2024-08-25 20:00:00', '2024-08-25 22:00:00', 4, 2, 60.00, 'recovered', 'completed', '2024-08-24 20:00:00', NULL),
(24, 9, 2, 2, 'community', '2024-09-05 20:00:00', '2024-09-05 22:00:00', 4, 2, 60.00, 'failed', 'cancelled', '2024-09-04 20:00:00', NULL),
(25, 27, 3, NULL, 'private', '2024-09-16 10:00:00', '2024-09-16 12:00:00', 2, NULL, 50.00, 'not_applicable', 'completed', '2024-09-15 10:00:00', NULL),
(26, 32, 5, NULL, 'private', '2024-09-28 14:00:00', '2024-09-28 16:00:00', 8, NULL, 140.00, 'not_applicable', 'cancelled', '2024-09-27 14:00:00', NULL),
(27, 23, 6, 3, 'community', '2024-10-08 20:00:00', '2024-10-08 22:00:00', 10, 6, 240.00, 'not_started', 'completed', '2024-10-07 20:00:00', NULL),
(28, 4, 7, 5, 'community', '2024-10-19 18:00:00', '2024-10-19 20:00:00', 4, 2, 80.00, 'recovered', 'completed', '2024-10-18 18:00:00', NULL),
(29, 27, 4, 2, 'community', '2024-10-29 20:00:00', '2024-10-29 22:00:00', 4, 2, 70.00, 'failed', 'cancelled', '2024-10-28 20:00:00', NULL),
(30, 13, 1, NULL, 'private', '2024-11-09 10:00:00', '2024-11-09 12:00:00', 4, NULL, 40.00, 'not_applicable', 'completed', '2024-11-08 10:00:00', NULL),
(31, 27, 8, NULL, 'private', '2024-11-20 20:00:00', '2024-11-20 22:00:00', 4, NULL, 80.00, 'not_applicable', 'cancelled', '2024-11-19 20:00:00', NULL),
(32, 28, 3, 2, 'community', '2024-12-01 12:00:00', '2024-12-01 14:00:00', 4, 2, 50.00, 'not_started', 'completed', '2024-11-30 12:00:00', NULL),
(33, 10, 8, 5, 'community', '2024-12-12 20:00:00', '2024-12-12 22:00:00', 4, 2, 80.00, 'recovered', 'completed', '2024-12-11 20:00:00', NULL),
(34, 30, 9, 7, 'community', '2024-12-23 18:00:00', '2024-12-23 20:00:00', 10, 6, 200.00, 'failed', 'cancelled', '2024-12-22 18:00:00', NULL),
(35, 19, 7, NULL, 'private', '2025-01-02 18:00:00', '2025-01-02 20:00:00', 4, NULL, 80.00, 'not_applicable', 'completed', '2025-01-01 18:00:00', NULL),
(36, 17, 4, NULL, 'private', '2025-01-14 18:00:00', '2025-01-14 20:00:00', 2, NULL, 70.00, 'not_applicable', 'cancelled', '2025-01-13 18:00:00', NULL),
(37, 10, 9, 7, 'community', '2025-01-25 18:00:00', '2025-01-25 20:00:00', 10, 6, 200.00, 'not_started', 'completed', '2025-01-24 18:00:00', NULL),
(38, 6, 7, 5, 'community', '2025-02-04 18:00:00', '2025-02-04 20:00:00', 4, 2, 80.00, 'recovered', 'completed', '2025-02-03 18:00:00', NULL),
(39, 13, 7, 5, 'community', '2025-02-15 20:00:00', '2025-02-15 22:00:00', 4, 2, 80.00, 'failed', 'cancelled', '2025-02-14 20:00:00', NULL),
(40, 26, 9, NULL, 'private', '2025-02-25 18:00:00', '2025-02-25 20:00:00', 4, NULL, 200.00, 'not_applicable', 'completed', '2025-02-24 18:00:00', NULL),
(41, 14, 4, NULL, 'private', '2025-03-08 10:00:00', '2025-03-08 12:00:00', 2, NULL, 50.00, 'not_applicable', 'cancelled', '2025-03-07 10:00:00', NULL),
(42, 30, 5, 3, 'community', '2025-03-20 10:00:00', '2025-03-20 12:00:00', 10, 6, 140.00, 'not_started', 'completed', '2025-03-19 10:00:00', NULL),
(43, 30, 4, 2, 'community', '2025-03-29 14:00:00', '2025-03-29 16:00:00', 4, 2, 50.00, 'recovered', 'completed', '2025-03-28 14:00:00', NULL),
(44, 29, 10, 7, 'community', '2025-04-10 18:00:00', '2025-04-10 20:00:00', 10, 6, 160.00, 'failed', 'cancelled', '2025-04-09 18:00:00', NULL),
(45, 21, 5, NULL, 'private', '2025-04-20 20:00:00', '2025-04-20 22:00:00', 4, NULL, 200.00, 'not_applicable', 'completed', '2025-04-19 20:00:00', NULL),
(46, 10, 8, NULL, 'private', '2025-05-02 18:00:00', '2025-05-02 20:00:00', 2, NULL, 80.00, 'not_applicable', 'cancelled', '2025-05-01 18:00:00', NULL),
(47, 11, 4, 2, 'community', '2025-05-13 18:00:00', '2025-05-13 20:00:00', 4, 2, 70.00, 'not_started', 'completed', '2025-05-12 18:00:00', NULL),
(48, 6, 6, 3, 'community', '2025-05-22 20:00:00', '2025-05-22 22:00:00', 10, 6, 240.00, 'recovered', 'completed', '2025-05-21 20:00:00', NULL),
(49, 27, 10, 7, 'community', '2025-06-03 12:00:00', '2025-06-03 14:00:00', 10, 6, 120.00, 'failed', 'cancelled', '2025-06-02 12:00:00', NULL),
(50, 12, 11, NULL, 'private', '2025-06-14 14:00:00', '2025-06-14 16:00:00', 2, NULL, 50.00, 'not_applicable', 'completed', '2025-06-13 14:00:00', NULL),
(51, 17, 5, NULL, 'private', '2025-06-24 10:00:00', '2025-06-24 12:00:00', 2, NULL, 140.00, 'not_applicable', 'cancelled', '2025-06-23 10:00:00', NULL),
(52, 10, 5, 3, 'community', '2025-07-06 18:00:00', '2025-07-06 20:00:00', 10, 6, 200.00, 'not_started', 'completed', '2025-07-05 18:00:00', NULL),
(53, 15, 11, 9, 'community', '2025-07-17 12:00:00', '2025-07-17 14:00:00', 4, 2, 50.00, 'recovered', 'completed', '2025-07-16 12:00:00', NULL),
(54, 32, 2, 2, 'community', '2025-07-26 10:00:00', '2025-07-26 12:00:00', 4, 2, 40.00, 'failed', 'cancelled', '2025-07-25 10:00:00', NULL),
(55, 3, 2, NULL, 'private', '2025-08-06 18:00:00', '2025-08-06 20:00:00', 3, NULL, 60.00, 'not_applicable', 'completed', '2025-08-05 18:00:00', NULL),
(56, 32, 7, NULL, 'private', '2025-08-18 12:00:00', '2025-08-18 14:00:00', 4, NULL, 50.00, 'not_applicable', 'cancelled', '2025-08-17 12:00:00', NULL),
(57, 16, 6, 3, 'community', '2025-08-28 20:00:00', '2025-08-28 22:00:00', 10, 6, 240.00, 'not_started', 'completed', '2025-08-27 20:00:00', NULL),
(58, 32, 3, 2, 'community', '2025-09-09 14:00:00', '2025-09-09 16:00:00', 4, 2, 50.00, 'recovered', 'completed', '2025-09-08 14:00:00', NULL),
(59, 31, 6, 3, 'community', '2025-09-18 12:00:00', '2025-09-18 14:00:00', 10, 6, 160.00, 'failed', 'cancelled', '2025-09-17 12:00:00', NULL),
(60, 11, 11, NULL, 'private', '2025-09-29 20:00:00', '2025-09-29 22:00:00', 4, NULL, 80.00, 'not_applicable', 'completed', '2025-09-28 20:00:00', NULL),
(61, 24, 2, NULL, 'private', '2025-10-10 12:00:00', '2025-10-10 14:00:00', 4, NULL, 40.00, 'not_applicable', 'cancelled', '2025-10-09 12:00:00', NULL),
(62, 24, 6, 3, 'community', '2025-10-22 18:00:00', '2025-10-22 20:00:00', 10, 6, 240.00, 'not_started', 'completed', '2025-10-21 18:00:00', NULL),
(63, 10, 2, 2, 'community', '2025-11-02 20:00:00', '2025-11-02 22:00:00', 4, 2, 60.00, 'recovered', 'completed', '2025-11-01 20:00:00', NULL),
(64, 22, 9, 7, 'community', '2025-11-12 18:00:00', '2025-11-12 20:00:00', 10, 6, 200.00, 'failed', 'cancelled', '2025-11-11 18:00:00', NULL),
(65, 7, 6, NULL, 'private', '2025-11-22 18:00:00', '2025-11-22 20:00:00', 10, NULL, 240.00, 'not_applicable', 'completed', '2025-11-21 18:00:00', NULL),
(66, 22, 11, NULL, 'private', '2025-12-03 18:00:00', '2025-12-03 20:00:00', 3, NULL, 80.00, 'not_applicable', 'cancelled', '2025-12-02 18:00:00', NULL),
(67, 29, 12, 9, 'community', '2025-12-15 12:00:00', '2025-12-15 14:00:00', 4, 2, 60.00, 'not_started', 'completed', '2025-12-14 12:00:00', NULL),
(68, 16, 10, 7, 'community', '2025-12-26 12:00:00', '2025-12-26 14:00:00', 10, 6, 120.00, 'recovered', 'completed', '2025-12-25 12:00:00', NULL),
(69, 3, 8, 5, 'community', '2026-01-04 20:00:00', '2026-01-04 22:00:00', 4, 2, 80.00, 'failed', 'cancelled', '2026-01-03 20:00:00', NULL),
(70, 9, 6, NULL, 'private', '2026-01-16 14:00:00', '2026-01-16 16:00:00', 8, NULL, 160.00, 'not_applicable', 'completed', '2026-01-15 14:00:00', NULL),
(71, 8, 6, NULL, 'private', '2026-01-27 12:00:00', '2026-01-27 14:00:00', 5, NULL, 160.00, 'not_applicable', 'cancelled', '2026-01-26 12:00:00', NULL),
(72, 4, 4, 2, 'community', '2026-02-06 14:00:00', '2026-02-06 16:00:00', 4, 2, 50.00, 'not_started', 'completed', '2026-02-05 14:00:00', NULL),
(73, 20, 6, 3, 'community', '2026-02-18 10:00:00', '2026-02-18 12:00:00', 10, 6, 160.00, 'recovered', 'completed', '2026-02-17 10:00:00', NULL),
(74, 15, 7, 5, 'community', '2026-02-27 20:00:00', '2026-02-27 22:00:00', 4, 2, 80.00, 'failed', 'cancelled', '2026-02-26 20:00:00', NULL),
(75, 13, 1, NULL, 'private', '2026-03-10 12:00:00', '2026-03-10 14:00:00', 2, NULL, 40.00, 'not_applicable', 'completed', '2026-03-09 12:00:00', NULL),
(76, 9, 12, NULL, 'private', '2026-03-22 20:00:00', '2026-03-22 22:00:00', 2, NULL, 100.00, 'not_applicable', 'cancelled', '2026-03-21 20:00:00', NULL),
(77, 30, 3, 2, 'community', '2026-04-01 18:00:00', '2026-04-01 20:00:00', 4, 2, 70.00, 'not_started', 'completed', '2026-03-31 18:00:00', NULL),
(78, 6, 5, 3, 'community', '2026-04-13 14:00:00', '2026-04-13 16:00:00', 10, 6, 140.00, 'recovered', 'completed', '2026-04-12 14:00:00', NULL),
(79, 5, 6, 3, 'community', '2026-04-24 18:00:00', '2026-04-24 20:00:00', 10, 6, 240.00, 'failed', 'cancelled', '2026-04-23 18:00:00', NULL),
(80, 10, 11, NULL, 'private', '2026-05-03 18:00:00', '2026-05-03 20:00:00', 3, NULL, 80.00, 'not_applicable', 'completed', '2026-05-02 18:00:00', NULL),
(81, 7, 5, NULL, 'private', '2026-05-14 10:00:00', '2026-05-14 12:00:00', 7, NULL, 140.00, 'not_applicable', 'cancelled', '2026-05-13 10:00:00', NULL),
(82, 26, 6, 3, 'community', '2026-05-25 18:00:00', '2026-05-25 20:00:00', 10, 6, 240.00, 'not_started', 'completed', '2026-05-24 18:00:00', NULL),
(83, 6, 10, 7, 'community', '2026-06-05 18:00:00', '2026-06-05 20:00:00', 10, 6, 160.00, 'recovered', 'completed', '2026-06-04 18:00:00', NULL),
(84, 20, 9, 7, 'community', '2026-06-17 14:00:00', '2026-06-17 16:00:00', 10, 6, 140.00, 'failed', 'cancelled', '2026-06-16 14:00:00', NULL),
(85, 27, 11, NULL, 'private', '2026-06-26 18:00:00', '2026-06-26 20:00:00', 3, NULL, 80.00, 'not_applicable', 'completed', '2026-06-25 18:00:00', NULL),
(86, 6, 12, NULL, 'private', '2026-07-07 14:00:00', '2026-07-07 16:00:00', 3, NULL, 60.00, 'not_applicable', 'cancelled', '2026-07-06 14:00:00', NULL),
(87, 32, 11, 9, 'community', '2026-07-18 10:00:00', '2026-07-18 12:00:00', 4, 2, 50.00, 'not_started', 'completed', '2026-07-17 10:00:00', NULL),
(88, 15, 10, 7, 'community', '2026-07-30 18:00:00', '2026-07-30 20:00:00', 10, 6, 160.00, 'recovered', 'completed', '2026-07-29 18:00:00', NULL),
(89, 20, 6, 3, 'community', '2026-08-10 10:00:00', '2026-08-10 12:00:00', 10, 6, 160.00, 'failed', 'cancelled', '2026-08-09 10:00:00', NULL),
(90, 16, 3, NULL, 'private', '2026-08-19 18:00:00', '2026-08-19 20:00:00', 2, NULL, 70.00, 'not_applicable', 'completed', '2026-08-18 18:00:00', NULL),
(91, 12, 11, NULL, 'private', '2026-08-31 20:00:00', '2026-08-31 22:00:00', 2, NULL, 80.00, 'not_applicable', 'cancelled', '2026-08-30 20:00:00', NULL),
(92, 11, 10, 7, 'community', '2026-09-11 12:00:00', '2026-09-11 14:00:00', 10, 6, 120.00, 'not_started', 'completed', '2026-09-10 12:00:00', NULL),
(93, 21, 2, 2, 'community', '2026-09-22 14:00:00', '2026-09-22 16:00:00', 4, 2, 40.00, 'recovered', 'completed', '2026-09-21 14:00:00', NULL),
(94, 21, 3, 2, 'community', '2026-10-02 14:00:00', '2026-10-02 16:00:00', 4, 2, 50.00, 'failed', 'cancelled', '2026-10-01 14:00:00', NULL),
(95, 19, 4, NULL, 'private', '2026-10-12 10:00:00', '2026-10-12 12:00:00', 4, NULL, 50.00, 'not_applicable', 'completed', '2026-10-11 10:00:00', NULL),
(96, 28, 5, NULL, 'private', '2026-10-24 20:00:00', '2026-10-24 22:00:00', 6, NULL, 200.00, 'not_applicable', 'cancelled', '2026-10-23 20:00:00', NULL),
(97, 23, 4, 2, 'community', '2026-11-03 20:00:00', '2026-11-03 22:00:00', 4, 2, 70.00, 'not_started', 'completed', '2026-11-02 20:00:00', NULL),
(98, 7, 6, 3, 'community', '2026-11-14 14:00:00', '2026-11-14 16:00:00', 10, 6, 160.00, 'recovered', 'completed', '2026-11-13 14:00:00', NULL),
(99, 14, 11, 9, 'community', '2026-11-25 18:00:00', '2026-11-25 20:00:00', 4, 2, 80.00, 'failed', 'cancelled', '2026-11-24 18:00:00', NULL),
(100, 10, 4, NULL, 'private', '2026-12-07 10:00:00', '2026-12-07 12:00:00', 3, NULL, 50.00, 'not_applicable', 'completed', '2026-12-06 10:00:00', NULL),
(101, 3, 1, NULL, 'private', '2026-12-09 18:00:00', '2026-12-09 20:00:00', 4, NULL, 60.00, 'not_applicable', 'confirmed', '2026-12-08 00:44:20', NULL),
(102, 3, 1, NULL, 'private', '2026-12-09 16:00:00', '2026-12-09 18:00:00', 4, NULL, 40.00, 'not_applicable', 'confirmed', '2026-12-08 00:45:33', NULL),
(103, 3, 2, 2, 'community', '2026-12-09 20:00:00', '2026-12-09 22:00:00', 4, 2, 60.00, 'not_started', 'forming', '2026-12-08 00:46:10', NULL),
(104, 3, 3, 2, 'community', '2026-12-08 02:09:37', '2026-12-08 04:09:37', 4, 2, 70.00, 'recovered', 'confirmed', '2026-12-08 00:48:13', NULL),
(105, 6, 4, 2, 'community', '2026-12-08 01:40:53', '2026-12-08 03:40:53', 4, 2, 70.00, 'failed', 'cancelled', '2026-12-08 00:50:38', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `facilities`
--

CREATE TABLE `facilities` (
  `facility_id` int NOT NULL,
  `sport_id` int NOT NULL,
  `facility_name` varchar(100) NOT NULL,
  `max_capacity` int NOT NULL,
  `peak_rate` decimal(10,2) NOT NULL,
  `off_peak_rate` decimal(10,2) NOT NULL,
  `peak_start` time NOT NULL,
  `peak_end` time NOT NULL,
  `opening_time` time NOT NULL,
  `closing_time` time NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active'
) ;

--
-- Dumping data for table `facilities`
--

INSERT INTO `facilities` (`facility_id`, `sport_id`, `facility_name`, `max_capacity`, `peak_rate`, `off_peak_rate`, `peak_start`, `peak_end`, `opening_time`, `closing_time`, `status`) VALUES
(1, 1, 'Badminton Court 01', 4, 30.00, 20.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(2, 1, 'Badminton Court 02', 4, 30.00, 20.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(3, 1, 'Badminton Court 03', 4, 35.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(4, 1, 'Badminton Court 04', 4, 35.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(5, 2, 'Futsal Court 01', 10, 100.00, 70.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(6, 2, 'Futsal Court 02', 10, 120.00, 80.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(7, 3, 'Pickleball Court 01', 4, 40.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(8, 3, 'Pickleball Court 02', 4, 40.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(9, 4, 'Basketball Court 01', 10, 100.00, 70.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(10, 4, 'Basketball Court 02', 10, 80.00, 60.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(11, 5, 'Tennis Court 01', 4, 40.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(12, 5, 'Tennis Court 02', 4, 50.00, 30.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active');

-- --------------------------------------------------------

--
-- Table structure for table `game_formats`
--

CREATE TABLE `game_formats` (
  `format_id` int NOT NULL,
  `sport_id` int NOT NULL,
  `format_name` varchar(80) NOT NULL,
  `target_players` int NOT NULL,
  `min_players` int NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active'
) ;

--
-- Dumping data for table `game_formats`
--

INSERT INTO `game_formats` (`format_id`, `sport_id`, `format_name`, `target_players`, `min_players`, `status`) VALUES
(1, 1, 'Singles', 2, 2, 'active'),
(2, 1, 'Doubles', 4, 2, 'active'),
(3, 2, '5 vs 5', 10, 6, 'active'),
(4, 3, 'Singles', 2, 2, 'active'),
(5, 3, 'Doubles', 4, 2, 'active'),
(6, 4, '3 vs 3', 6, 4, 'active'),
(7, 4, '5 vs 5', 10, 6, 'active'),
(8, 5, 'Singles', 2, 2, 'active'),
(9, 5, 'Doubles', 4, 2, 'active');

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `notification_id` int NOT NULL,
  `user_id` int NOT NULL,
  `booking_id` int NOT NULL,
  `message` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT '0',
  `sent_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `deduplication_key` varchar(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`notification_id`, `user_id`, `booking_id`, `message`, `is_read`, `sent_at`, `deduplication_key`) VALUES
(1, 29, 1, 'Your private booking is confirmed.', 1, '2024-01-01 10:00:00', 'CONF-1-29'),
(2, 29, 1, 'Your booking has been cancelled and refunded.', 1, '2024-01-02 07:00:00', 'CANCEL-1-29'),
(3, 28, 2, 'All player spots are filled. Session confirmed.', 1, '2024-01-11 22:00:00', 'CONF-2-28'),
(4, 18, 2, 'All player spots are filled. Session confirmed.', 1, '2024-01-11 22:00:00', 'CONF-2-18'),
(5, 18, 3, 'Warning: Your session needs more players.', 1, '2024-01-22 08:00:00', 'WARN-3-18'),
(6, 16, 3, 'Warning: Your session needs more players.', 1, '2024-01-22 08:00:00', 'WARN-3-16'),
(7, 18, 3, 'Recovery offer: Additional RM8.33', 1, '2024-01-22 08:30:00', 'OFFER-3-18'),
(8, 16, 3, 'Recovery offer: Additional RM4.17', 1, '2024-01-22 08:30:00', 'OFFER-3-16'),
(9, 18, 3, 'AutoRecover successful. Your session is confirmed.', 1, '2024-01-22 08:45:00', 'RECOVERY-3-18'),
(10, 16, 3, 'AutoRecover successful. Your session is confirmed.', 1, '2024-01-22 08:45:00', 'RECOVERY-3-16'),
(11, 15, 4, 'Warning: Insufficient players for your session.', 1, '2024-02-03 12:00:00', 'WARN-4-15'),
(12, 15, 4, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2024-02-03 13:00:00', 'CANCEL-4-15'),
(13, 23, 5, 'Your private booking is confirmed.', 1, '2024-02-13 20:00:00', 'CONF-5-23'),
(14, 13, 6, 'Your private booking is confirmed.', 1, '2024-02-24 12:00:00', 'CONF-6-13'),
(15, 13, 6, 'Your booking has been cancelled and refunded.', 1, '2024-02-25 09:00:00', 'CANCEL-6-13'),
(16, 10, 7, 'All player spots are filled. Session confirmed.', 1, '2024-03-04 20:00:00', 'CONF-7-10'),
(17, 22, 7, 'All player spots are filled. Session confirmed.', 1, '2024-03-04 20:00:00', 'CONF-7-22'),
(18, 28, 8, 'Warning: Your session needs more players.', 1, '2024-03-17 08:00:00', 'WARN-8-28'),
(19, 27, 8, 'Warning: Your session needs more players.', 1, '2024-03-17 08:00:00', 'WARN-8-27'),
(20, 28, 8, 'Recovery offer: Additional RM7.78', 1, '2024-03-17 08:30:00', 'OFFER-8-28'),
(21, 27, 8, 'Recovery offer: Additional RM6.22', 1, '2024-03-17 08:30:00', 'OFFER-8-27'),
(22, 28, 8, 'AutoRecover successful. Your session is confirmed.', 1, '2024-03-17 08:45:00', 'RECOVERY-8-28'),
(23, 27, 8, 'AutoRecover successful. Your session is confirmed.', 1, '2024-03-17 08:45:00', 'RECOVERY-8-27'),
(24, 30, 9, 'Warning: Insufficient players for your session.', 1, '2024-03-27 10:00:00', 'WARN-9-30'),
(25, 30, 9, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2024-03-27 11:00:00', 'CANCEL-9-30'),
(26, 20, 10, 'Your private booking is confirmed.', 1, '2024-04-07 20:00:00', 'CONF-10-20'),
(27, 24, 11, 'Your private booking is confirmed.', 1, '2024-04-18 20:00:00', 'CONF-11-24'),
(28, 24, 11, 'Your booking has been cancelled and refunded.', 1, '2024-04-19 17:00:00', 'CANCEL-11-24'),
(29, 27, 12, 'All player spots are filled. Session confirmed.', 1, '2024-04-28 20:00:00', 'CONF-12-27'),
(30, 12, 12, 'All player spots are filled. Session confirmed.', 1, '2024-04-28 20:00:00', 'CONF-12-12'),
(31, 9, 13, 'Warning: Your session needs more players.', 1, '2024-05-09 12:00:00', 'WARN-13-9'),
(32, 14, 13, 'Warning: Your session needs more players.', 1, '2024-05-09 12:00:00', 'WARN-13-14'),
(33, 9, 13, 'Recovery offer: Additional RM6.67', 1, '2024-05-09 12:30:00', 'OFFER-13-9'),
(34, 14, 13, 'Recovery offer: Additional RM3.33', 1, '2024-05-09 12:30:00', 'OFFER-13-14'),
(35, 9, 13, 'AutoRecover successful. Your session is confirmed.', 1, '2024-05-09 12:45:00', 'RECOVERY-13-9'),
(36, 14, 13, 'AutoRecover successful. Your session is confirmed.', 1, '2024-05-09 12:45:00', 'RECOVERY-13-14'),
(37, 30, 14, 'Warning: Insufficient players for your session.', 1, '2024-05-20 18:00:00', 'WARN-14-30'),
(38, 30, 14, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2024-05-20 19:00:00', 'CANCEL-14-30'),
(39, 11, 15, 'Your private booking is confirmed.', 1, '2024-05-31 18:00:00', 'CONF-15-11'),
(40, 4, 16, 'Your private booking is confirmed.', 1, '2024-06-10 18:00:00', 'CONF-16-4'),
(41, 4, 16, 'Your booking has been cancelled and refunded.', 1, '2024-06-11 15:00:00', 'CANCEL-16-4'),
(42, 18, 17, 'All player spots are filled. Session confirmed.', 1, '2024-06-20 20:00:00', 'CONF-17-18'),
(43, 27, 17, 'All player spots are filled. Session confirmed.', 1, '2024-06-20 20:00:00', 'CONF-17-27'),
(44, 16, 18, 'Warning: Your session needs more players.', 1, '2024-07-03 18:00:00', 'WARN-18-16'),
(45, 12, 18, 'Warning: Your session needs more players.', 1, '2024-07-03 18:00:00', 'WARN-18-12'),
(46, 16, 18, 'Recovery offer: Additional RM10.00', 1, '2024-07-03 18:30:00', 'OFFER-18-16'),
(47, 12, 18, 'Recovery offer: Additional RM5.00', 1, '2024-07-03 18:30:00', 'OFFER-18-12'),
(48, 16, 18, 'AutoRecover successful. Your session is confirmed.', 1, '2024-07-03 18:45:00', 'RECOVERY-18-16'),
(49, 12, 18, 'AutoRecover successful. Your session is confirmed.', 1, '2024-07-03 18:45:00', 'RECOVERY-18-12'),
(50, 13, 19, 'Warning: Insufficient players for your session.', 1, '2024-07-14 16:00:00', 'WARN-19-13'),
(51, 13, 19, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2024-07-14 17:00:00', 'CANCEL-19-13'),
(52, 8, 20, 'Your private booking is confirmed.', 1, '2024-07-23 18:00:00', 'CONF-20-8'),
(53, 12, 21, 'Your private booking is confirmed.', 1, '2024-08-04 10:00:00', 'CONF-21-12'),
(54, 12, 21, 'Your booking has been cancelled and refunded.', 1, '2024-08-05 07:00:00', 'CANCEL-21-12'),
(55, 32, 22, 'All player spots are filled. Session confirmed.', 1, '2024-08-13 20:00:00', 'CONF-22-32'),
(56, 3, 22, 'All player spots are filled. Session confirmed.', 1, '2024-08-13 20:00:00', 'CONF-22-3'),
(57, 18, 23, 'Warning: Your session needs more players.', 1, '2024-08-25 18:00:00', 'WARN-23-18'),
(58, 27, 23, 'Warning: Your session needs more players.', 1, '2024-08-25 18:00:00', 'WARN-23-27'),
(59, 18, 23, 'Recovery offer: Additional RM10.00', 1, '2024-08-25 18:30:00', 'OFFER-23-18'),
(60, 27, 23, 'Recovery offer: Additional RM5.00', 1, '2024-08-25 18:30:00', 'OFFER-23-27'),
(61, 18, 23, 'AutoRecover successful. Your session is confirmed.', 1, '2024-08-25 18:45:00', 'RECOVERY-23-18'),
(62, 27, 23, 'AutoRecover successful. Your session is confirmed.', 1, '2024-08-25 18:45:00', 'RECOVERY-23-27'),
(63, 9, 24, 'Warning: Insufficient players for your session.', 1, '2024-09-05 18:00:00', 'WARN-24-9'),
(64, 9, 24, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2024-09-05 19:00:00', 'CANCEL-24-9'),
(65, 27, 25, 'Your private booking is confirmed.', 1, '2024-09-15 10:00:00', 'CONF-25-27'),
(66, 32, 26, 'Your private booking is confirmed.', 1, '2024-09-27 14:00:00', 'CONF-26-32'),
(67, 32, 26, 'Your booking has been cancelled and refunded.', 1, '2024-09-28 11:00:00', 'CANCEL-26-32'),
(68, 23, 27, 'All player spots are filled. Session confirmed.', 1, '2024-10-07 22:00:00', 'CONF-27-23'),
(69, 32, 27, 'All player spots are filled. Session confirmed.', 1, '2024-10-07 22:00:00', 'CONF-27-32'),
(70, 4, 28, 'Warning: Your session needs more players.', 1, '2024-10-19 16:00:00', 'WARN-28-4'),
(71, 14, 28, 'Warning: Your session needs more players.', 1, '2024-10-19 16:00:00', 'WARN-28-14'),
(72, 4, 28, 'Recovery offer: Additional RM13.33', 1, '2024-10-19 16:30:00', 'OFFER-28-4'),
(73, 14, 28, 'Recovery offer: Additional RM6.67', 1, '2024-10-19 16:30:00', 'OFFER-28-14'),
(74, 4, 28, 'AutoRecover successful. Your session is confirmed.', 1, '2024-10-19 16:45:00', 'RECOVERY-28-4'),
(75, 14, 28, 'AutoRecover successful. Your session is confirmed.', 1, '2024-10-19 16:45:00', 'RECOVERY-28-14'),
(76, 27, 29, 'Warning: Insufficient players for your session.', 1, '2024-10-29 18:00:00', 'WARN-29-27'),
(77, 27, 29, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2024-10-29 19:00:00', 'CANCEL-29-27'),
(78, 13, 30, 'Your private booking is confirmed.', 1, '2024-11-08 10:00:00', 'CONF-30-13'),
(79, 27, 31, 'Your private booking is confirmed.', 1, '2024-11-19 20:00:00', 'CONF-31-27'),
(80, 27, 31, 'Your booking has been cancelled and refunded.', 1, '2024-11-20 17:00:00', 'CANCEL-31-27'),
(81, 28, 32, 'All player spots are filled. Session confirmed.', 1, '2024-11-30 14:00:00', 'CONF-32-28'),
(82, 14, 32, 'All player spots are filled. Session confirmed.', 1, '2024-11-30 14:00:00', 'CONF-32-14'),
(83, 10, 33, 'Warning: Your session needs more players.', 1, '2024-12-12 18:00:00', 'WARN-33-10'),
(84, 24, 33, 'Warning: Your session needs more players.', 1, '2024-12-12 18:00:00', 'WARN-33-24'),
(85, 10, 33, 'Recovery offer: Additional RM13.33', 1, '2024-12-12 18:30:00', 'OFFER-33-10'),
(86, 24, 33, 'Recovery offer: Additional RM6.67', 1, '2024-12-12 18:30:00', 'OFFER-33-24'),
(87, 10, 33, 'AutoRecover successful. Your session is confirmed.', 1, '2024-12-12 18:45:00', 'RECOVERY-33-10'),
(88, 24, 33, 'AutoRecover successful. Your session is confirmed.', 1, '2024-12-12 18:45:00', 'RECOVERY-33-24'),
(89, 30, 34, 'Warning: Insufficient players for your session.', 1, '2024-12-23 16:00:00', 'WARN-34-30'),
(90, 30, 34, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2024-12-23 17:00:00', 'CANCEL-34-30'),
(91, 19, 35, 'Your private booking is confirmed.', 1, '2025-01-01 18:00:00', 'CONF-35-19'),
(92, 17, 36, 'Your private booking is confirmed.', 1, '2025-01-13 18:00:00', 'CONF-36-17'),
(93, 17, 36, 'Your booking has been cancelled and refunded.', 1, '2025-01-14 15:00:00', 'CANCEL-36-17'),
(94, 10, 37, 'All player spots are filled. Session confirmed.', 1, '2025-01-24 20:00:00', 'CONF-37-10'),
(95, 6, 37, 'All player spots are filled. Session confirmed.', 1, '2025-01-24 20:00:00', 'CONF-37-6'),
(96, 6, 38, 'Warning: Your session needs more players.', 1, '2025-02-04 16:00:00', 'WARN-38-6'),
(97, 23, 38, 'Warning: Your session needs more players.', 1, '2025-02-04 16:00:00', 'WARN-38-23'),
(98, 6, 38, 'Recovery offer: Additional RM13.33', 1, '2025-02-04 16:30:00', 'OFFER-38-6'),
(99, 23, 38, 'Recovery offer: Additional RM6.67', 1, '2025-02-04 16:30:00', 'OFFER-38-23'),
(100, 6, 38, 'AutoRecover successful. Your session is confirmed.', 1, '2025-02-04 16:45:00', 'RECOVERY-38-6'),
(101, 23, 38, 'AutoRecover successful. Your session is confirmed.', 1, '2025-02-04 16:45:00', 'RECOVERY-38-23'),
(102, 13, 39, 'Warning: Insufficient players for your session.', 1, '2025-02-15 18:00:00', 'WARN-39-13'),
(103, 13, 39, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2025-02-15 19:00:00', 'CANCEL-39-13'),
(104, 26, 40, 'Your private booking is confirmed.', 1, '2025-02-24 18:00:00', 'CONF-40-26'),
(105, 14, 41, 'Your private booking is confirmed.', 1, '2025-03-07 10:00:00', 'CONF-41-14'),
(106, 14, 41, 'Your booking has been cancelled and refunded.', 1, '2025-03-08 07:00:00', 'CANCEL-41-14'),
(107, 30, 42, 'All player spots are filled. Session confirmed.', 1, '2025-03-19 12:00:00', 'CONF-42-30'),
(108, 13, 42, 'All player spots are filled. Session confirmed.', 1, '2025-03-19 12:00:00', 'CONF-42-13'),
(109, 30, 43, 'Warning: Your session needs more players.', 1, '2025-03-29 12:00:00', 'WARN-43-30'),
(110, 31, 43, 'Warning: Your session needs more players.', 1, '2025-03-29 12:00:00', 'WARN-43-31'),
(111, 30, 43, 'Recovery offer: Additional RM8.33', 1, '2025-03-29 12:30:00', 'OFFER-43-30'),
(112, 31, 43, 'Recovery offer: Additional RM4.17', 1, '2025-03-29 12:30:00', 'OFFER-43-31'),
(113, 30, 43, 'AutoRecover successful. Your session is confirmed.', 1, '2025-03-29 12:45:00', 'RECOVERY-43-30'),
(114, 31, 43, 'AutoRecover successful. Your session is confirmed.', 1, '2025-03-29 12:45:00', 'RECOVERY-43-31'),
(115, 29, 44, 'Warning: Insufficient players for your session.', 1, '2025-04-10 16:00:00', 'WARN-44-29'),
(116, 29, 44, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2025-04-10 17:00:00', 'CANCEL-44-29'),
(117, 21, 45, 'Your private booking is confirmed.', 1, '2025-04-19 20:00:00', 'CONF-45-21'),
(118, 10, 46, 'Your private booking is confirmed.', 1, '2025-05-01 18:00:00', 'CONF-46-10'),
(119, 10, 46, 'Your booking has been cancelled and refunded.', 1, '2025-05-02 15:00:00', 'CANCEL-46-10'),
(120, 11, 47, 'All player spots are filled. Session confirmed.', 1, '2025-05-12 20:00:00', 'CONF-47-11'),
(121, 30, 47, 'All player spots are filled. Session confirmed.', 1, '2025-05-12 20:00:00', 'CONF-47-30'),
(122, 6, 48, 'Warning: Your session needs more players.', 1, '2025-05-22 18:00:00', 'WARN-48-6'),
(123, 17, 48, 'Warning: Your session needs more players.', 1, '2025-05-22 18:00:00', 'WARN-48-17'),
(124, 6, 48, 'Recovery offer: Additional RM13.33', 1, '2025-05-22 18:30:00', 'OFFER-48-6'),
(125, 17, 48, 'Recovery offer: Additional RM10.67', 1, '2025-05-22 18:30:00', 'OFFER-48-17'),
(126, 6, 48, 'AutoRecover successful. Your session is confirmed.', 1, '2025-05-22 18:45:00', 'RECOVERY-48-6'),
(127, 17, 48, 'AutoRecover successful. Your session is confirmed.', 1, '2025-05-22 18:45:00', 'RECOVERY-48-17'),
(128, 27, 49, 'Warning: Insufficient players for your session.', 1, '2025-06-03 10:00:00', 'WARN-49-27'),
(129, 27, 49, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2025-06-03 11:00:00', 'CANCEL-49-27'),
(130, 12, 50, 'Your private booking is confirmed.', 1, '2025-06-13 14:00:00', 'CONF-50-12'),
(131, 17, 51, 'Your private booking is confirmed.', 1, '2025-06-23 10:00:00', 'CONF-51-17'),
(132, 17, 51, 'Your booking has been cancelled and refunded.', 1, '2025-06-24 07:00:00', 'CANCEL-51-17'),
(133, 10, 52, 'All player spots are filled. Session confirmed.', 1, '2025-07-05 20:00:00', 'CONF-52-10'),
(134, 11, 52, 'All player spots are filled. Session confirmed.', 1, '2025-07-05 20:00:00', 'CONF-52-11'),
(135, 15, 53, 'Warning: Your session needs more players.', 1, '2025-07-17 10:00:00', 'WARN-53-15'),
(136, 9, 53, 'Warning: Your session needs more players.', 1, '2025-07-17 10:00:00', 'WARN-53-9'),
(137, 15, 53, 'Recovery offer: Additional RM8.33', 1, '2025-07-17 10:30:00', 'OFFER-53-15'),
(138, 9, 53, 'Recovery offer: Additional RM4.17', 1, '2025-07-17 10:30:00', 'OFFER-53-9'),
(139, 15, 53, 'AutoRecover successful. Your session is confirmed.', 1, '2025-07-17 10:45:00', 'RECOVERY-53-15'),
(140, 9, 53, 'AutoRecover successful. Your session is confirmed.', 1, '2025-07-17 10:45:00', 'RECOVERY-53-9'),
(141, 32, 54, 'Warning: Insufficient players for your session.', 1, '2025-07-26 08:00:00', 'WARN-54-32'),
(142, 32, 54, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2025-07-26 09:00:00', 'CANCEL-54-32'),
(143, 3, 55, 'Your private booking is confirmed.', 1, '2025-08-05 18:00:00', 'CONF-55-3'),
(144, 32, 56, 'Your private booking is confirmed.', 1, '2025-08-17 12:00:00', 'CONF-56-32'),
(145, 32, 56, 'Your booking has been cancelled and refunded.', 1, '2025-08-18 09:00:00', 'CANCEL-56-32'),
(146, 16, 57, 'All player spots are filled. Session confirmed.', 1, '2025-08-27 22:00:00', 'CONF-57-16'),
(147, 3, 57, 'All player spots are filled. Session confirmed.', 1, '2025-08-27 22:00:00', 'CONF-57-3'),
(148, 32, 58, 'Warning: Your session needs more players.', 1, '2025-09-09 12:00:00', 'WARN-58-32'),
(149, 15, 58, 'Warning: Your session needs more players.', 1, '2025-09-09 12:00:00', 'WARN-58-15'),
(150, 32, 58, 'Recovery offer: Additional RM8.33', 1, '2025-09-09 12:30:00', 'OFFER-58-32'),
(151, 15, 58, 'Recovery offer: Additional RM4.17', 1, '2025-09-09 12:30:00', 'OFFER-58-15'),
(152, 32, 58, 'AutoRecover successful. Your session is confirmed.', 1, '2025-09-09 12:45:00', 'RECOVERY-58-32'),
(153, 15, 58, 'AutoRecover successful. Your session is confirmed.', 1, '2025-09-09 12:45:00', 'RECOVERY-58-15'),
(154, 31, 59, 'Warning: Insufficient players for your session.', 1, '2025-09-18 10:00:00', 'WARN-59-31'),
(155, 31, 59, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2025-09-18 11:00:00', 'CANCEL-59-31'),
(156, 11, 60, 'Your private booking is confirmed.', 1, '2025-09-28 20:00:00', 'CONF-60-11'),
(157, 24, 61, 'Your private booking is confirmed.', 1, '2025-10-09 12:00:00', 'CONF-61-24'),
(158, 24, 61, 'Your booking has been cancelled and refunded.', 1, '2025-10-10 09:00:00', 'CANCEL-61-24'),
(159, 24, 62, 'All player spots are filled. Session confirmed.', 1, '2025-10-21 20:00:00', 'CONF-62-24'),
(160, 10, 62, 'All player spots are filled. Session confirmed.', 1, '2025-10-21 20:00:00', 'CONF-62-10'),
(161, 10, 63, 'Warning: Your session needs more players.', 1, '2025-11-02 18:00:00', 'WARN-63-10'),
(162, 9, 63, 'Warning: Your session needs more players.', 1, '2025-11-02 18:00:00', 'WARN-63-9'),
(163, 10, 63, 'Recovery offer: Additional RM10.00', 1, '2025-11-02 18:30:00', 'OFFER-63-10'),
(164, 9, 63, 'Recovery offer: Additional RM5.00', 1, '2025-11-02 18:30:00', 'OFFER-63-9'),
(165, 10, 63, 'AutoRecover successful. Your session is confirmed.', 1, '2025-11-02 18:45:00', 'RECOVERY-63-10'),
(166, 9, 63, 'AutoRecover successful. Your session is confirmed.', 1, '2025-11-02 18:45:00', 'RECOVERY-63-9'),
(167, 22, 64, 'Warning: Insufficient players for your session.', 1, '2025-11-12 16:00:00', 'WARN-64-22'),
(168, 22, 64, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2025-11-12 17:00:00', 'CANCEL-64-22'),
(169, 7, 65, 'Your private booking is confirmed.', 1, '2025-11-21 18:00:00', 'CONF-65-7'),
(170, 22, 66, 'Your private booking is confirmed.', 1, '2025-12-02 18:00:00', 'CONF-66-22'),
(171, 22, 66, 'Your booking has been cancelled and refunded.', 1, '2025-12-03 15:00:00', 'CANCEL-66-22'),
(172, 29, 67, 'All player spots are filled. Session confirmed.', 1, '2025-12-14 14:00:00', 'CONF-67-29'),
(173, 21, 67, 'All player spots are filled. Session confirmed.', 1, '2025-12-14 14:00:00', 'CONF-67-21'),
(174, 16, 68, 'Warning: Your session needs more players.', 1, '2025-12-26 10:00:00', 'WARN-68-16'),
(175, 29, 68, 'Warning: Your session needs more players.', 1, '2025-12-26 10:00:00', 'WARN-68-29'),
(176, 16, 68, 'Recovery offer: Additional RM6.67', 1, '2025-12-26 10:30:00', 'OFFER-68-16'),
(177, 29, 68, 'Recovery offer: Additional RM5.33', 1, '2025-12-26 10:30:00', 'OFFER-68-29'),
(178, 16, 68, 'AutoRecover successful. Your session is confirmed.', 1, '2025-12-26 10:45:00', 'RECOVERY-68-16'),
(179, 29, 68, 'AutoRecover successful. Your session is confirmed.', 1, '2025-12-26 10:45:00', 'RECOVERY-68-29'),
(180, 3, 69, 'Warning: Insufficient players for your session.', 1, '2026-01-04 18:00:00', 'WARN-69-3'),
(181, 3, 69, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2026-01-04 19:00:00', 'CANCEL-69-3'),
(182, 9, 70, 'Your private booking is confirmed.', 1, '2026-01-15 14:00:00', 'CONF-70-9'),
(183, 8, 71, 'Your private booking is confirmed.', 1, '2026-01-26 12:00:00', 'CONF-71-8'),
(184, 8, 71, 'Your booking has been cancelled and refunded.', 1, '2026-01-27 09:00:00', 'CANCEL-71-8'),
(185, 4, 72, 'All player spots are filled. Session confirmed.', 1, '2026-02-05 16:00:00', 'CONF-72-4'),
(186, 7, 72, 'All player spots are filled. Session confirmed.', 1, '2026-02-05 16:00:00', 'CONF-72-7'),
(187, 20, 73, 'Warning: Your session needs more players.', 1, '2026-02-18 08:00:00', 'WARN-73-20'),
(188, 28, 73, 'Warning: Your session needs more players.', 1, '2026-02-18 08:00:00', 'WARN-73-28'),
(189, 20, 73, 'Recovery offer: Additional RM8.89', 1, '2026-02-18 08:30:00', 'OFFER-73-20'),
(190, 28, 73, 'Recovery offer: Additional RM7.11', 1, '2026-02-18 08:30:00', 'OFFER-73-28'),
(191, 20, 73, 'AutoRecover successful. Your session is confirmed.', 1, '2026-02-18 08:45:00', 'RECOVERY-73-20'),
(192, 28, 73, 'AutoRecover successful. Your session is confirmed.', 1, '2026-02-18 08:45:00', 'RECOVERY-73-28'),
(193, 15, 74, 'Warning: Insufficient players for your session.', 1, '2026-02-27 18:00:00', 'WARN-74-15'),
(194, 15, 74, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2026-02-27 19:00:00', 'CANCEL-74-15'),
(195, 13, 75, 'Your private booking is confirmed.', 1, '2026-03-09 12:00:00', 'CONF-75-13'),
(196, 9, 76, 'Your private booking is confirmed.', 1, '2026-03-21 20:00:00', 'CONF-76-9'),
(197, 9, 76, 'Your booking has been cancelled and refunded.', 1, '2026-03-22 17:00:00', 'CANCEL-76-9'),
(198, 30, 77, 'All player spots are filled. Session confirmed.', 1, '2026-03-31 20:00:00', 'CONF-77-30'),
(199, 18, 77, 'All player spots are filled. Session confirmed.', 1, '2026-03-31 20:00:00', 'CONF-77-18'),
(200, 6, 78, 'Warning: Your session needs more players.', 1, '2026-04-13 12:00:00', 'WARN-78-6'),
(201, 11, 78, 'Warning: Your session needs more players.', 1, '2026-04-13 12:00:00', 'WARN-78-11'),
(202, 6, 78, 'Recovery offer: Additional RM7.78', 1, '2026-04-13 12:30:00', 'OFFER-78-6'),
(203, 11, 78, 'Recovery offer: Additional RM6.22', 1, '2026-04-13 12:30:00', 'OFFER-78-11'),
(204, 6, 78, 'AutoRecover successful. Your session is confirmed.', 1, '2026-04-13 12:45:00', 'RECOVERY-78-6'),
(205, 11, 78, 'AutoRecover successful. Your session is confirmed.', 1, '2026-04-13 12:45:00', 'RECOVERY-78-11'),
(206, 5, 79, 'Warning: Insufficient players for your session.', 1, '2026-04-24 16:00:00', 'WARN-79-5'),
(207, 5, 79, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2026-04-24 17:00:00', 'CANCEL-79-5'),
(208, 10, 80, 'Your private booking is confirmed.', 1, '2026-05-02 18:00:00', 'CONF-80-10'),
(209, 7, 81, 'Your private booking is confirmed.', 1, '2026-05-13 10:00:00', 'CONF-81-7'),
(210, 7, 81, 'Your booking has been cancelled and refunded.', 1, '2026-05-14 07:00:00', 'CANCEL-81-7'),
(211, 26, 82, 'All player spots are filled. Session confirmed.', 1, '2026-05-24 20:00:00', 'CONF-82-26'),
(212, 24, 82, 'All player spots are filled. Session confirmed.', 1, '2026-05-24 20:00:00', 'CONF-82-24'),
(213, 6, 83, 'Warning: Your session needs more players.', 1, '2026-06-05 16:00:00', 'WARN-83-6'),
(214, 25, 83, 'Warning: Your session needs more players.', 1, '2026-06-05 16:00:00', 'WARN-83-25'),
(215, 6, 83, 'Recovery offer: Additional RM8.89', 1, '2026-06-05 16:30:00', 'OFFER-83-6'),
(216, 25, 83, 'Recovery offer: Additional RM7.11', 1, '2026-06-05 16:30:00', 'OFFER-83-25'),
(217, 6, 83, 'AutoRecover successful. Your session is confirmed.', 1, '2026-06-05 16:45:00', 'RECOVERY-83-6'),
(218, 25, 83, 'AutoRecover successful. Your session is confirmed.', 1, '2026-06-05 16:45:00', 'RECOVERY-83-25'),
(219, 20, 84, 'Warning: Insufficient players for your session.', 1, '2026-06-17 12:00:00', 'WARN-84-20'),
(220, 20, 84, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2026-06-17 13:00:00', 'CANCEL-84-20'),
(221, 27, 85, 'Your private booking is confirmed.', 1, '2026-06-25 18:00:00', 'CONF-85-27'),
(222, 6, 86, 'Your private booking is confirmed.', 1, '2026-07-06 14:00:00', 'CONF-86-6'),
(223, 6, 86, 'Your booking has been cancelled and refunded.', 1, '2026-07-07 11:00:00', 'CANCEL-86-6'),
(224, 32, 87, 'All player spots are filled. Session confirmed.', 1, '2026-07-17 12:00:00', 'CONF-87-32'),
(225, 30, 87, 'All player spots are filled. Session confirmed.', 1, '2026-07-17 12:00:00', 'CONF-87-30'),
(226, 15, 88, 'Warning: Your session needs more players.', 1, '2026-07-30 16:00:00', 'WARN-88-15'),
(227, 9, 88, 'Warning: Your session needs more players.', 1, '2026-07-30 16:00:00', 'WARN-88-9'),
(228, 15, 88, 'Recovery offer: Additional RM8.89', 1, '2026-07-30 16:30:00', 'OFFER-88-15'),
(229, 9, 88, 'Recovery offer: Additional RM7.11', 1, '2026-07-30 16:30:00', 'OFFER-88-9'),
(230, 15, 88, 'AutoRecover successful. Your session is confirmed.', 1, '2026-07-30 16:45:00', 'RECOVERY-88-15'),
(231, 9, 88, 'AutoRecover successful. Your session is confirmed.', 1, '2026-07-30 16:45:00', 'RECOVERY-88-9'),
(232, 20, 89, 'Warning: Insufficient players for your session.', 1, '2026-08-10 08:00:00', 'WARN-89-20'),
(233, 20, 89, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2026-08-10 09:00:00', 'CANCEL-89-20'),
(234, 16, 90, 'Your private booking is confirmed.', 1, '2026-08-18 18:00:00', 'CONF-90-16'),
(235, 12, 91, 'Your private booking is confirmed.', 1, '2026-08-30 20:00:00', 'CONF-91-12'),
(236, 12, 91, 'Your booking has been cancelled and refunded.', 1, '2026-08-31 17:00:00', 'CANCEL-91-12'),
(237, 11, 92, 'All player spots are filled. Session confirmed.', 1, '2026-09-10 14:00:00', 'CONF-92-11'),
(238, 21, 92, 'All player spots are filled. Session confirmed.', 1, '2026-09-10 14:00:00', 'CONF-92-21'),
(239, 21, 93, 'Warning: Your session needs more players.', 1, '2026-09-22 12:00:00', 'WARN-93-21'),
(240, 27, 93, 'Warning: Your session needs more players.', 1, '2026-09-22 12:00:00', 'WARN-93-27'),
(241, 21, 93, 'Recovery offer: Additional RM6.67', 1, '2026-09-22 12:30:00', 'OFFER-93-21'),
(242, 27, 93, 'Recovery offer: Additional RM3.33', 1, '2026-09-22 12:30:00', 'OFFER-93-27'),
(243, 21, 93, 'AutoRecover successful. Your session is confirmed.', 1, '2026-09-22 12:45:00', 'RECOVERY-93-21'),
(244, 27, 93, 'AutoRecover successful. Your session is confirmed.', 1, '2026-09-22 12:45:00', 'RECOVERY-93-27'),
(245, 21, 94, 'Warning: Insufficient players for your session.', 1, '2026-10-02 12:00:00', 'WARN-94-21'),
(246, 21, 94, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2026-10-02 13:00:00', 'CANCEL-94-21'),
(247, 19, 95, 'Your private booking is confirmed.', 1, '2026-10-11 10:00:00', 'CONF-95-19'),
(248, 28, 96, 'Your private booking is confirmed.', 1, '2026-10-23 20:00:00', 'CONF-96-28'),
(249, 28, 96, 'Your booking has been cancelled and refunded.', 1, '2026-10-24 17:00:00', 'CANCEL-96-28'),
(250, 23, 97, 'All player spots are filled. Session confirmed.', 1, '2026-11-02 22:00:00', 'CONF-97-23'),
(251, 25, 97, 'All player spots are filled. Session confirmed.', 1, '2026-11-02 22:00:00', 'CONF-97-25'),
(252, 7, 98, 'Warning: Your session needs more players.', 1, '2026-11-14 12:00:00', 'WARN-98-7'),
(253, 6, 98, 'Warning: Your session needs more players.', 1, '2026-11-14 12:00:00', 'WARN-98-6'),
(254, 7, 98, 'Recovery offer: Additional RM8.89', 1, '2026-11-14 12:30:00', 'OFFER-98-7'),
(255, 6, 98, 'Recovery offer: Additional RM7.11', 1, '2026-11-14 12:30:00', 'OFFER-98-6'),
(256, 7, 98, 'AutoRecover successful. Your session is confirmed.', 1, '2026-11-14 12:45:00', 'RECOVERY-98-7'),
(257, 6, 98, 'AutoRecover successful. Your session is confirmed.', 1, '2026-11-14 12:45:00', 'RECOVERY-98-6'),
(258, 14, 99, 'Warning: Insufficient players for your session.', 1, '2026-11-25 16:00:00', 'WARN-99-14'),
(259, 14, 99, 'AutoRecover failed. Session cancelled and payment refunded.', 1, '2026-11-25 17:00:00', 'CANCEL-99-14'),
(260, 10, 100, 'Your private booking is confirmed.', 1, '2026-12-06 10:00:00', 'CONF-100-10'),
(261, 3, 101, 'Your booking is confirmed.', 0, '2026-12-08 00:44:20', 'CREATE-101-3'),
(262, 3, 102, 'Your booking is confirmed.', 0, '2026-12-08 00:45:33', 'CREATE-102-3'),
(263, 3, 103, 'Community session created. Waiting for players.', 0, '2026-12-08 00:46:10', 'CREATE-103-3'),
(264, 3, 103, 'All player spots are filled. Session confirmed.', 0, '2026-12-08 00:46:38', 'FULL-103-3'),
(265, 5, 103, 'All player spots are filled. Session confirmed.', 0, '2026-12-08 00:46:38', 'FULL-103-5'),
(267, 5, 103, 'Your reservation has been cancelled and refunded.', 0, '2026-12-08 00:47:24', 'CANCEL-103-5'),
(268, 3, 104, 'Community session created. Waiting for players.', 0, '2026-12-08 00:48:13', 'CREATE-104-3'),
(269, 3, 104, 'Warning: Your community session needs more players.', 0, '2026-12-08 00:49:13', 'WARN-104-3'),
(270, 3, 104, 'Recovery offer: Additional RM35.00. Please accept or decline.', 0, '2026-12-08 00:49:38', 'OFFER-104-3'),
(271, 3, 104, 'AutoRecover successful. Your session is confirmed.', 0, '2026-12-08 00:49:54', 'RECOVERED-104-3'),
(272, 6, 105, 'Community session created. Waiting for players.', 0, '2026-12-08 00:50:38', 'CREATE-105-6'),
(273, 6, 105, 'Recovery failed. Session cancelled and refunded.', 0, '2026-12-08 00:50:53', 'FAIL-105-6');

-- --------------------------------------------------------

--
-- Table structure for table `participants`
--

CREATE TABLE `participants` (
  `participant_id` int NOT NULL,
  `booking_id` int NOT NULL,
  `user_id` int NOT NULL,
  `player_count` int NOT NULL,
  `participant_fee` decimal(10,2) NOT NULL,
  `recovery_fee` decimal(10,2) NOT NULL DEFAULT '0.00',
  `recovery_decision` enum('not_requested','pending','accepted','declined') NOT NULL DEFAULT 'not_requested',
  `status` enum('pending_payment','active','cancelled','expired') NOT NULL DEFAULT 'pending_payment',
  `payment_expiry_at` datetime DEFAULT NULL
) ;

--
-- Dumping data for table `participants`
--

INSERT INTO `participants` (`participant_id`, `booking_id`, `user_id`, `player_count`, `participant_fee`, `recovery_fee`, `recovery_decision`, `status`, `payment_expiry_at`) VALUES
(1, 2, 28, 5, 100.00, 0.00, 'not_requested', 'active', NULL),
(2, 2, 18, 5, 100.00, 0.00, 'not_requested', 'active', NULL),
(3, 3, 18, 2, 25.00, 8.33, 'accepted', 'active', NULL),
(4, 3, 16, 1, 12.50, 4.17, 'accepted', 'active', NULL),
(5, 4, 15, 2, 25.00, 0.00, 'not_requested', 'cancelled', NULL),
(6, 7, 10, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(7, 7, 22, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(8, 8, 28, 5, 70.00, 7.78, 'accepted', 'active', NULL),
(9, 8, 27, 4, 56.00, 6.22, 'accepted', 'active', NULL),
(10, 9, 30, 2, 25.00, 0.00, 'not_requested', 'cancelled', NULL),
(11, 12, 27, 2, 30.00, 0.00, 'not_requested', 'active', NULL),
(12, 12, 12, 2, 30.00, 0.00, 'not_requested', 'active', NULL),
(13, 13, 9, 2, 20.00, 6.67, 'accepted', 'active', NULL),
(14, 13, 14, 1, 10.00, 3.33, 'accepted', 'active', NULL),
(15, 14, 30, 5, 100.00, 0.00, 'not_requested', 'cancelled', NULL),
(16, 17, 18, 2, 40.00, 0.00, 'not_requested', 'active', NULL),
(17, 17, 27, 2, 40.00, 0.00, 'not_requested', 'active', NULL),
(18, 18, 16, 2, 30.00, 10.00, 'accepted', 'active', NULL),
(19, 18, 12, 1, 15.00, 5.00, 'accepted', 'active', NULL),
(20, 19, 13, 2, 30.00, 0.00, 'not_requested', 'cancelled', NULL),
(21, 22, 32, 2, 30.00, 0.00, 'not_requested', 'active', NULL),
(22, 22, 3, 2, 30.00, 0.00, 'not_requested', 'active', NULL),
(23, 23, 18, 2, 30.00, 10.00, 'accepted', 'active', NULL),
(24, 23, 27, 1, 15.00, 5.00, 'accepted', 'active', NULL),
(25, 24, 9, 2, 30.00, 0.00, 'not_requested', 'cancelled', NULL),
(26, 27, 23, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(27, 27, 32, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(28, 28, 4, 2, 40.00, 13.33, 'accepted', 'active', NULL),
(29, 28, 14, 1, 20.00, 6.67, 'accepted', 'active', NULL),
(30, 29, 27, 2, 35.00, 0.00, 'not_requested', 'cancelled', NULL),
(31, 32, 28, 2, 25.00, 0.00, 'not_requested', 'active', NULL),
(32, 32, 14, 2, 25.00, 0.00, 'not_requested', 'active', NULL),
(33, 33, 10, 2, 40.00, 13.33, 'accepted', 'active', NULL),
(34, 33, 24, 1, 20.00, 6.67, 'accepted', 'active', NULL),
(35, 34, 30, 5, 100.00, 0.00, 'not_requested', 'cancelled', NULL),
(36, 37, 10, 5, 100.00, 0.00, 'not_requested', 'active', NULL),
(37, 37, 6, 5, 100.00, 0.00, 'not_requested', 'active', NULL),
(38, 38, 6, 2, 40.00, 13.33, 'accepted', 'active', NULL),
(39, 38, 23, 1, 20.00, 6.67, 'accepted', 'active', NULL),
(40, 39, 13, 2, 40.00, 0.00, 'not_requested', 'cancelled', NULL),
(41, 42, 30, 5, 70.00, 0.00, 'not_requested', 'active', NULL),
(42, 42, 13, 5, 70.00, 0.00, 'not_requested', 'active', NULL),
(43, 43, 30, 2, 25.00, 8.33, 'accepted', 'active', NULL),
(44, 43, 31, 1, 12.50, 4.17, 'accepted', 'active', NULL),
(45, 44, 29, 5, 80.00, 0.00, 'not_requested', 'cancelled', NULL),
(46, 47, 11, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(47, 47, 30, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(48, 48, 6, 5, 120.00, 13.33, 'accepted', 'active', NULL),
(49, 48, 17, 4, 96.00, 10.67, 'accepted', 'active', NULL),
(50, 49, 27, 5, 60.00, 0.00, 'not_requested', 'cancelled', NULL),
(51, 52, 10, 5, 100.00, 0.00, 'not_requested', 'active', NULL),
(52, 52, 11, 5, 100.00, 0.00, 'not_requested', 'active', NULL),
(53, 53, 15, 2, 25.00, 8.33, 'accepted', 'active', NULL),
(54, 53, 9, 1, 12.50, 4.17, 'accepted', 'active', NULL),
(55, 54, 32, 2, 20.00, 0.00, 'not_requested', 'cancelled', NULL),
(56, 57, 16, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(57, 57, 3, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(58, 58, 32, 2, 25.00, 8.33, 'accepted', 'active', NULL),
(59, 58, 15, 1, 12.50, 4.17, 'accepted', 'active', NULL),
(60, 59, 31, 5, 80.00, 0.00, 'not_requested', 'cancelled', NULL),
(61, 62, 24, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(62, 62, 10, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(63, 63, 10, 2, 30.00, 10.00, 'accepted', 'active', NULL),
(64, 63, 9, 1, 15.00, 5.00, 'accepted', 'active', NULL),
(65, 64, 22, 5, 100.00, 0.00, 'not_requested', 'cancelled', NULL),
(66, 67, 29, 2, 30.00, 0.00, 'not_requested', 'active', NULL),
(67, 67, 21, 2, 30.00, 0.00, 'not_requested', 'active', NULL),
(68, 68, 16, 5, 60.00, 6.67, 'accepted', 'active', NULL),
(69, 68, 29, 4, 48.00, 5.33, 'accepted', 'active', NULL),
(70, 69, 3, 2, 40.00, 0.00, 'not_requested', 'cancelled', NULL),
(71, 72, 4, 2, 25.00, 0.00, 'not_requested', 'active', NULL),
(72, 72, 7, 2, 25.00, 0.00, 'not_requested', 'active', NULL),
(73, 73, 20, 5, 80.00, 8.89, 'accepted', 'active', NULL),
(74, 73, 28, 4, 64.00, 7.11, 'accepted', 'active', NULL),
(75, 74, 15, 2, 40.00, 0.00, 'not_requested', 'cancelled', NULL),
(76, 77, 30, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(77, 77, 18, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(78, 78, 6, 5, 70.00, 7.78, 'accepted', 'active', NULL),
(79, 78, 11, 4, 56.00, 6.22, 'accepted', 'active', NULL),
(80, 79, 5, 5, 120.00, 0.00, 'not_requested', 'cancelled', NULL),
(81, 82, 26, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(82, 82, 24, 5, 120.00, 0.00, 'not_requested', 'active', NULL),
(83, 83, 6, 5, 80.00, 8.89, 'accepted', 'active', NULL),
(84, 83, 25, 4, 64.00, 7.11, 'accepted', 'active', NULL),
(85, 84, 20, 5, 70.00, 0.00, 'not_requested', 'cancelled', NULL),
(86, 87, 32, 2, 25.00, 0.00, 'not_requested', 'active', NULL),
(87, 87, 30, 2, 25.00, 0.00, 'not_requested', 'active', NULL),
(88, 88, 15, 5, 80.00, 8.89, 'accepted', 'active', NULL),
(89, 88, 9, 4, 64.00, 7.11, 'accepted', 'active', NULL),
(90, 89, 20, 5, 80.00, 0.00, 'not_requested', 'cancelled', NULL),
(91, 92, 11, 5, 60.00, 0.00, 'not_requested', 'active', NULL),
(92, 92, 21, 5, 60.00, 0.00, 'not_requested', 'active', NULL),
(93, 93, 21, 2, 20.00, 6.67, 'accepted', 'active', NULL),
(94, 93, 27, 1, 10.00, 3.33, 'accepted', 'active', NULL),
(95, 94, 21, 2, 25.00, 0.00, 'not_requested', 'cancelled', NULL),
(96, 97, 23, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(97, 97, 25, 2, 35.00, 0.00, 'not_requested', 'active', NULL),
(98, 98, 7, 5, 80.00, 8.89, 'accepted', 'active', NULL),
(99, 98, 6, 4, 64.00, 7.11, 'accepted', 'active', NULL),
(100, 99, 14, 2, 40.00, 0.00, 'not_requested', 'cancelled', NULL),
(101, 103, 3, 2, 30.00, 0.00, 'not_requested', 'active', NULL),
(102, 103, 5, 2, 30.00, 0.00, 'not_requested', 'cancelled', NULL),
(103, 104, 3, 2, 35.00, 35.00, 'accepted', 'active', NULL),
(104, 105, 6, 1, 17.50, 0.00, 'not_requested', 'cancelled', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `payments`
--

CREATE TABLE `payments` (
  `payment_id` int NOT NULL,
  `booking_id` int NOT NULL,
  `user_id` int NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `transaction_type` enum('initial','recovery','refund') NOT NULL,
  `payment_status` enum('pending','successful','failed') NOT NULL DEFAULT 'pending',
  `payment_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `original_payment_id` int DEFAULT NULL,
  `transaction_reference` varchar(100) NOT NULL
) ;

--
-- Dumping data for table `payments`
--

INSERT INTO `payments` (`payment_id`, `booking_id`, `user_id`, `amount`, `transaction_type`, `payment_status`, `payment_date`, `original_payment_id`, `transaction_reference`) VALUES
(1, 1, 29, 40.00, 'initial', 'successful', '2024-01-01 10:00:00', NULL, 'PAY-1-01'),
(2, 1, 29, 40.00, 'refund', 'successful', '2024-01-02 07:00:00', 1, 'REF-1-01'),
(3, 2, 28, 100.00, 'initial', 'successful', '2024-01-11 20:00:00', NULL, 'PAY-2-01'),
(4, 2, 18, 100.00, 'initial', 'successful', '2024-01-11 22:00:00', NULL, 'PAY-2-02'),
(5, 3, 18, 25.00, 'initial', 'successful', '2024-01-21 10:00:00', NULL, 'PAY-3-01'),
(6, 3, 16, 12.50, 'initial', 'successful', '2024-01-21 12:00:00', NULL, 'PAY-3-02'),
(7, 3, 18, 8.33, 'recovery', 'successful', '2024-01-22 08:45:00', NULL, 'REC-3-01'),
(8, 3, 16, 4.17, 'recovery', 'successful', '2024-01-22 08:45:00', NULL, 'REC-3-02'),
(9, 4, 15, 25.00, 'initial', 'successful', '2024-02-02 14:00:00', NULL, 'PAY-4-01'),
(10, 4, 15, 25.00, 'refund', 'successful', '2024-02-03 13:00:00', 9, 'REF-4-01'),
(11, 5, 23, 100.00, 'initial', 'successful', '2024-02-13 20:00:00', NULL, 'PAY-5-01'),
(12, 6, 13, 50.00, 'initial', 'successful', '2024-02-24 12:00:00', NULL, 'PAY-6-01'),
(13, 6, 13, 50.00, 'refund', 'successful', '2024-02-25 09:00:00', 12, 'REF-6-01'),
(14, 7, 10, 35.00, 'initial', 'successful', '2024-03-04 18:00:00', NULL, 'PAY-7-01'),
(15, 7, 22, 35.00, 'initial', 'successful', '2024-03-04 20:00:00', NULL, 'PAY-7-02'),
(16, 8, 28, 70.00, 'initial', 'successful', '2024-03-16 10:00:00', NULL, 'PAY-8-01'),
(17, 8, 27, 56.00, 'initial', 'successful', '2024-03-16 12:00:00', NULL, 'PAY-8-02'),
(18, 8, 28, 7.78, 'recovery', 'successful', '2024-03-17 08:45:00', NULL, 'REC-8-01'),
(19, 8, 27, 6.22, 'recovery', 'successful', '2024-03-17 08:45:00', NULL, 'REC-8-02'),
(20, 9, 30, 25.00, 'initial', 'successful', '2024-03-26 12:00:00', NULL, 'PAY-9-01'),
(21, 9, 30, 25.00, 'refund', 'successful', '2024-03-27 11:00:00', 20, 'REF-9-01'),
(22, 10, 20, 70.00, 'initial', 'successful', '2024-04-07 20:00:00', NULL, 'PAY-10-01'),
(23, 11, 24, 70.00, 'initial', 'successful', '2024-04-18 20:00:00', NULL, 'PAY-11-01'),
(24, 11, 24, 70.00, 'refund', 'successful', '2024-04-19 17:00:00', 23, 'REF-11-01'),
(25, 12, 27, 30.00, 'initial', 'successful', '2024-04-28 18:00:00', NULL, 'PAY-12-01'),
(26, 12, 12, 30.00, 'initial', 'successful', '2024-04-28 20:00:00', NULL, 'PAY-12-02'),
(27, 13, 9, 20.00, 'initial', 'successful', '2024-05-08 14:00:00', NULL, 'PAY-13-01'),
(28, 13, 14, 10.00, 'initial', 'successful', '2024-05-08 16:00:00', NULL, 'PAY-13-02'),
(29, 13, 9, 6.67, 'recovery', 'successful', '2024-05-09 12:45:00', NULL, 'REC-13-01'),
(30, 13, 14, 3.33, 'recovery', 'successful', '2024-05-09 12:45:00', NULL, 'REC-13-02'),
(31, 14, 30, 100.00, 'initial', 'successful', '2024-05-19 20:00:00', NULL, 'PAY-14-01'),
(32, 14, 30, 100.00, 'refund', 'successful', '2024-05-20 19:00:00', 31, 'REF-14-01'),
(33, 15, 11, 80.00, 'initial', 'successful', '2024-05-31 18:00:00', NULL, 'PAY-15-01'),
(34, 16, 4, 70.00, 'initial', 'successful', '2024-06-10 18:00:00', NULL, 'PAY-16-01'),
(35, 16, 4, 70.00, 'refund', 'successful', '2024-06-11 15:00:00', 34, 'REF-16-01'),
(36, 17, 18, 40.00, 'initial', 'successful', '2024-06-20 18:00:00', NULL, 'PAY-17-01'),
(37, 17, 27, 40.00, 'initial', 'successful', '2024-06-20 20:00:00', NULL, 'PAY-17-02'),
(38, 18, 16, 30.00, 'initial', 'successful', '2024-07-02 20:00:00', NULL, 'PAY-18-01'),
(39, 18, 12, 15.00, 'initial', 'successful', '2024-07-02 22:00:00', NULL, 'PAY-18-02'),
(40, 18, 16, 10.00, 'recovery', 'successful', '2024-07-03 18:45:00', NULL, 'REC-18-01'),
(41, 18, 12, 5.00, 'recovery', 'successful', '2024-07-03 18:45:00', NULL, 'REC-18-02'),
(42, 19, 13, 30.00, 'initial', 'successful', '2024-07-13 18:00:00', NULL, 'PAY-19-01'),
(43, 19, 13, 30.00, 'refund', 'successful', '2024-07-14 17:00:00', 42, 'REF-19-01'),
(44, 20, 8, 70.00, 'initial', 'successful', '2024-07-23 18:00:00', NULL, 'PAY-20-01'),
(45, 21, 12, 40.00, 'initial', 'successful', '2024-08-04 10:00:00', NULL, 'PAY-21-01'),
(46, 21, 12, 40.00, 'refund', 'successful', '2024-08-05 07:00:00', 45, 'REF-21-01'),
(47, 22, 32, 30.00, 'initial', 'successful', '2024-08-13 18:00:00', NULL, 'PAY-22-01'),
(48, 22, 3, 30.00, 'initial', 'successful', '2024-08-13 20:00:00', NULL, 'PAY-22-02'),
(49, 23, 18, 30.00, 'initial', 'successful', '2024-08-24 20:00:00', NULL, 'PAY-23-01'),
(50, 23, 27, 15.00, 'initial', 'successful', '2024-08-24 22:00:00', NULL, 'PAY-23-02'),
(51, 23, 18, 10.00, 'recovery', 'successful', '2024-08-25 18:45:00', NULL, 'REC-23-01'),
(52, 23, 27, 5.00, 'recovery', 'successful', '2024-08-25 18:45:00', NULL, 'REC-23-02'),
(53, 24, 9, 30.00, 'initial', 'successful', '2024-09-04 20:00:00', NULL, 'PAY-24-01'),
(54, 24, 9, 30.00, 'refund', 'successful', '2024-09-05 19:00:00', 53, 'REF-24-01'),
(55, 25, 27, 50.00, 'initial', 'successful', '2024-09-15 10:00:00', NULL, 'PAY-25-01'),
(56, 26, 32, 140.00, 'initial', 'successful', '2024-09-27 14:00:00', NULL, 'PAY-26-01'),
(57, 26, 32, 140.00, 'refund', 'successful', '2024-09-28 11:00:00', 56, 'REF-26-01'),
(58, 27, 23, 120.00, 'initial', 'successful', '2024-10-07 20:00:00', NULL, 'PAY-27-01'),
(59, 27, 32, 120.00, 'initial', 'successful', '2024-10-07 22:00:00', NULL, 'PAY-27-02'),
(60, 28, 4, 40.00, 'initial', 'successful', '2024-10-18 18:00:00', NULL, 'PAY-28-01'),
(61, 28, 14, 20.00, 'initial', 'successful', '2024-10-18 20:00:00', NULL, 'PAY-28-02'),
(62, 28, 4, 13.33, 'recovery', 'successful', '2024-10-19 16:45:00', NULL, 'REC-28-01'),
(63, 28, 14, 6.67, 'recovery', 'successful', '2024-10-19 16:45:00', NULL, 'REC-28-02'),
(64, 29, 27, 35.00, 'initial', 'successful', '2024-10-28 20:00:00', NULL, 'PAY-29-01'),
(65, 29, 27, 35.00, 'refund', 'successful', '2024-10-29 19:00:00', 64, 'REF-29-01'),
(66, 30, 13, 40.00, 'initial', 'successful', '2024-11-08 10:00:00', NULL, 'PAY-30-01'),
(67, 31, 27, 80.00, 'initial', 'successful', '2024-11-19 20:00:00', NULL, 'PAY-31-01'),
(68, 31, 27, 80.00, 'refund', 'successful', '2024-11-20 17:00:00', 67, 'REF-31-01'),
(69, 32, 28, 25.00, 'initial', 'successful', '2024-11-30 12:00:00', NULL, 'PAY-32-01'),
(70, 32, 14, 25.00, 'initial', 'successful', '2024-11-30 14:00:00', NULL, 'PAY-32-02'),
(71, 33, 10, 40.00, 'initial', 'successful', '2024-12-11 20:00:00', NULL, 'PAY-33-01'),
(72, 33, 24, 20.00, 'initial', 'successful', '2024-12-11 22:00:00', NULL, 'PAY-33-02'),
(73, 33, 10, 13.33, 'recovery', 'successful', '2024-12-12 18:45:00', NULL, 'REC-33-01'),
(74, 33, 24, 6.67, 'recovery', 'successful', '2024-12-12 18:45:00', NULL, 'REC-33-02'),
(75, 34, 30, 100.00, 'initial', 'successful', '2024-12-22 18:00:00', NULL, 'PAY-34-01'),
(76, 34, 30, 100.00, 'refund', 'successful', '2024-12-23 17:00:00', 75, 'REF-34-01'),
(77, 35, 19, 80.00, 'initial', 'successful', '2025-01-01 18:00:00', NULL, 'PAY-35-01'),
(78, 36, 17, 70.00, 'initial', 'successful', '2025-01-13 18:00:00', NULL, 'PAY-36-01'),
(79, 36, 17, 70.00, 'refund', 'successful', '2025-01-14 15:00:00', 78, 'REF-36-01'),
(80, 37, 10, 100.00, 'initial', 'successful', '2025-01-24 18:00:00', NULL, 'PAY-37-01'),
(81, 37, 6, 100.00, 'initial', 'successful', '2025-01-24 20:00:00', NULL, 'PAY-37-02'),
(82, 38, 6, 40.00, 'initial', 'successful', '2025-02-03 18:00:00', NULL, 'PAY-38-01'),
(83, 38, 23, 20.00, 'initial', 'successful', '2025-02-03 20:00:00', NULL, 'PAY-38-02'),
(84, 38, 6, 13.33, 'recovery', 'successful', '2025-02-04 16:45:00', NULL, 'REC-38-01'),
(85, 38, 23, 6.67, 'recovery', 'successful', '2025-02-04 16:45:00', NULL, 'REC-38-02'),
(86, 39, 13, 40.00, 'initial', 'successful', '2025-02-14 20:00:00', NULL, 'PAY-39-01'),
(87, 39, 13, 40.00, 'refund', 'successful', '2025-02-15 19:00:00', 86, 'REF-39-01'),
(88, 40, 26, 200.00, 'initial', 'successful', '2025-02-24 18:00:00', NULL, 'PAY-40-01'),
(89, 41, 14, 50.00, 'initial', 'successful', '2025-03-07 10:00:00', NULL, 'PAY-41-01'),
(90, 41, 14, 50.00, 'refund', 'successful', '2025-03-08 07:00:00', 89, 'REF-41-01'),
(91, 42, 30, 70.00, 'initial', 'successful', '2025-03-19 10:00:00', NULL, 'PAY-42-01'),
(92, 42, 13, 70.00, 'initial', 'successful', '2025-03-19 12:00:00', NULL, 'PAY-42-02'),
(93, 43, 30, 25.00, 'initial', 'successful', '2025-03-28 14:00:00', NULL, 'PAY-43-01'),
(94, 43, 31, 12.50, 'initial', 'successful', '2025-03-28 16:00:00', NULL, 'PAY-43-02'),
(95, 43, 30, 8.33, 'recovery', 'successful', '2025-03-29 12:45:00', NULL, 'REC-43-01'),
(96, 43, 31, 4.17, 'recovery', 'successful', '2025-03-29 12:45:00', NULL, 'REC-43-02'),
(97, 44, 29, 80.00, 'initial', 'successful', '2025-04-09 18:00:00', NULL, 'PAY-44-01'),
(98, 44, 29, 80.00, 'refund', 'successful', '2025-04-10 17:00:00', 97, 'REF-44-01'),
(99, 45, 21, 200.00, 'initial', 'successful', '2025-04-19 20:00:00', NULL, 'PAY-45-01'),
(100, 46, 10, 80.00, 'initial', 'successful', '2025-05-01 18:00:00', NULL, 'PAY-46-01'),
(101, 46, 10, 80.00, 'refund', 'successful', '2025-05-02 15:00:00', 100, 'REF-46-01'),
(102, 47, 11, 35.00, 'initial', 'successful', '2025-05-12 18:00:00', NULL, 'PAY-47-01'),
(103, 47, 30, 35.00, 'initial', 'successful', '2025-05-12 20:00:00', NULL, 'PAY-47-02'),
(104, 48, 6, 120.00, 'initial', 'successful', '2025-05-21 20:00:00', NULL, 'PAY-48-01'),
(105, 48, 17, 96.00, 'initial', 'successful', '2025-05-21 22:00:00', NULL, 'PAY-48-02'),
(106, 48, 6, 13.33, 'recovery', 'successful', '2025-05-22 18:45:00', NULL, 'REC-48-01'),
(107, 48, 17, 10.67, 'recovery', 'successful', '2025-05-22 18:45:00', NULL, 'REC-48-02'),
(108, 49, 27, 60.00, 'initial', 'successful', '2025-06-02 12:00:00', NULL, 'PAY-49-01'),
(109, 49, 27, 60.00, 'refund', 'successful', '2025-06-03 11:00:00', 108, 'REF-49-01'),
(110, 50, 12, 50.00, 'initial', 'successful', '2025-06-13 14:00:00', NULL, 'PAY-50-01'),
(111, 51, 17, 140.00, 'initial', 'successful', '2025-06-23 10:00:00', NULL, 'PAY-51-01'),
(112, 51, 17, 140.00, 'refund', 'successful', '2025-06-24 07:00:00', 111, 'REF-51-01'),
(113, 52, 10, 100.00, 'initial', 'successful', '2025-07-05 18:00:00', NULL, 'PAY-52-01'),
(114, 52, 11, 100.00, 'initial', 'successful', '2025-07-05 20:00:00', NULL, 'PAY-52-02'),
(115, 53, 15, 25.00, 'initial', 'successful', '2025-07-16 12:00:00', NULL, 'PAY-53-01'),
(116, 53, 9, 12.50, 'initial', 'successful', '2025-07-16 14:00:00', NULL, 'PAY-53-02'),
(117, 53, 15, 8.33, 'recovery', 'successful', '2025-07-17 10:45:00', NULL, 'REC-53-01'),
(118, 53, 9, 4.17, 'recovery', 'successful', '2025-07-17 10:45:00', NULL, 'REC-53-02'),
(119, 54, 32, 20.00, 'initial', 'successful', '2025-07-25 10:00:00', NULL, 'PAY-54-01'),
(120, 54, 32, 20.00, 'refund', 'successful', '2025-07-26 09:00:00', 119, 'REF-54-01'),
(121, 55, 3, 60.00, 'initial', 'successful', '2025-08-05 18:00:00', NULL, 'PAY-55-01'),
(122, 56, 32, 50.00, 'initial', 'successful', '2025-08-17 12:00:00', NULL, 'PAY-56-01'),
(123, 56, 32, 50.00, 'refund', 'successful', '2025-08-18 09:00:00', 122, 'REF-56-01'),
(124, 57, 16, 120.00, 'initial', 'successful', '2025-08-27 20:00:00', NULL, 'PAY-57-01'),
(125, 57, 3, 120.00, 'initial', 'successful', '2025-08-27 22:00:00', NULL, 'PAY-57-02'),
(126, 58, 32, 25.00, 'initial', 'successful', '2025-09-08 14:00:00', NULL, 'PAY-58-01'),
(127, 58, 15, 12.50, 'initial', 'successful', '2025-09-08 16:00:00', NULL, 'PAY-58-02'),
(128, 58, 32, 8.33, 'recovery', 'successful', '2025-09-09 12:45:00', NULL, 'REC-58-01'),
(129, 58, 15, 4.17, 'recovery', 'successful', '2025-09-09 12:45:00', NULL, 'REC-58-02'),
(130, 59, 31, 80.00, 'initial', 'successful', '2025-09-17 12:00:00', NULL, 'PAY-59-01'),
(131, 59, 31, 80.00, 'refund', 'successful', '2025-09-18 11:00:00', 130, 'REF-59-01'),
(132, 60, 11, 80.00, 'initial', 'successful', '2025-09-28 20:00:00', NULL, 'PAY-60-01'),
(133, 61, 24, 40.00, 'initial', 'successful', '2025-10-09 12:00:00', NULL, 'PAY-61-01'),
(134, 61, 24, 40.00, 'refund', 'successful', '2025-10-10 09:00:00', 133, 'REF-61-01'),
(135, 62, 24, 120.00, 'initial', 'successful', '2025-10-21 18:00:00', NULL, 'PAY-62-01'),
(136, 62, 10, 120.00, 'initial', 'successful', '2025-10-21 20:00:00', NULL, 'PAY-62-02'),
(137, 63, 10, 30.00, 'initial', 'successful', '2025-11-01 20:00:00', NULL, 'PAY-63-01'),
(138, 63, 9, 15.00, 'initial', 'successful', '2025-11-01 22:00:00', NULL, 'PAY-63-02'),
(139, 63, 10, 10.00, 'recovery', 'successful', '2025-11-02 18:45:00', NULL, 'REC-63-01'),
(140, 63, 9, 5.00, 'recovery', 'successful', '2025-11-02 18:45:00', NULL, 'REC-63-02'),
(141, 64, 22, 100.00, 'initial', 'successful', '2025-11-11 18:00:00', NULL, 'PAY-64-01'),
(142, 64, 22, 100.00, 'refund', 'successful', '2025-11-12 17:00:00', 141, 'REF-64-01'),
(143, 65, 7, 240.00, 'initial', 'successful', '2025-11-21 18:00:00', NULL, 'PAY-65-01'),
(144, 66, 22, 80.00, 'initial', 'successful', '2025-12-02 18:00:00', NULL, 'PAY-66-01'),
(145, 66, 22, 80.00, 'refund', 'successful', '2025-12-03 15:00:00', 144, 'REF-66-01'),
(146, 67, 29, 30.00, 'initial', 'successful', '2025-12-14 12:00:00', NULL, 'PAY-67-01'),
(147, 67, 21, 30.00, 'initial', 'successful', '2025-12-14 14:00:00', NULL, 'PAY-67-02'),
(148, 68, 16, 60.00, 'initial', 'successful', '2025-12-25 12:00:00', NULL, 'PAY-68-01'),
(149, 68, 29, 48.00, 'initial', 'successful', '2025-12-25 14:00:00', NULL, 'PAY-68-02'),
(150, 68, 16, 6.67, 'recovery', 'successful', '2025-12-26 10:45:00', NULL, 'REC-68-01'),
(151, 68, 29, 5.33, 'recovery', 'successful', '2025-12-26 10:45:00', NULL, 'REC-68-02'),
(152, 69, 3, 40.00, 'initial', 'successful', '2026-01-03 20:00:00', NULL, 'PAY-69-01'),
(153, 69, 3, 40.00, 'refund', 'successful', '2026-01-04 19:00:00', 152, 'REF-69-01'),
(154, 70, 9, 160.00, 'initial', 'successful', '2026-01-15 14:00:00', NULL, 'PAY-70-01'),
(155, 71, 8, 160.00, 'initial', 'successful', '2026-01-26 12:00:00', NULL, 'PAY-71-01'),
(156, 71, 8, 160.00, 'refund', 'successful', '2026-01-27 09:00:00', 155, 'REF-71-01'),
(157, 72, 4, 25.00, 'initial', 'successful', '2026-02-05 14:00:00', NULL, 'PAY-72-01'),
(158, 72, 7, 25.00, 'initial', 'successful', '2026-02-05 16:00:00', NULL, 'PAY-72-02'),
(159, 73, 20, 80.00, 'initial', 'successful', '2026-02-17 10:00:00', NULL, 'PAY-73-01'),
(160, 73, 28, 64.00, 'initial', 'successful', '2026-02-17 12:00:00', NULL, 'PAY-73-02'),
(161, 73, 20, 8.89, 'recovery', 'successful', '2026-02-18 08:45:00', NULL, 'REC-73-01'),
(162, 73, 28, 7.11, 'recovery', 'successful', '2026-02-18 08:45:00', NULL, 'REC-73-02'),
(163, 74, 15, 40.00, 'initial', 'successful', '2026-02-26 20:00:00', NULL, 'PAY-74-01'),
(164, 74, 15, 40.00, 'refund', 'successful', '2026-02-27 19:00:00', 163, 'REF-74-01'),
(165, 75, 13, 40.00, 'initial', 'successful', '2026-03-09 12:00:00', NULL, 'PAY-75-01'),
(166, 76, 9, 100.00, 'initial', 'successful', '2026-03-21 20:00:00', NULL, 'PAY-76-01'),
(167, 76, 9, 100.00, 'refund', 'successful', '2026-03-22 17:00:00', 166, 'REF-76-01'),
(168, 77, 30, 35.00, 'initial', 'successful', '2026-03-31 18:00:00', NULL, 'PAY-77-01'),
(169, 77, 18, 35.00, 'initial', 'successful', '2026-03-31 20:00:00', NULL, 'PAY-77-02'),
(170, 78, 6, 70.00, 'initial', 'successful', '2026-04-12 14:00:00', NULL, 'PAY-78-01'),
(171, 78, 11, 56.00, 'initial', 'successful', '2026-04-12 16:00:00', NULL, 'PAY-78-02'),
(172, 78, 6, 7.78, 'recovery', 'successful', '2026-04-13 12:45:00', NULL, 'REC-78-01'),
(173, 78, 11, 6.22, 'recovery', 'successful', '2026-04-13 12:45:00', NULL, 'REC-78-02'),
(174, 79, 5, 120.00, 'initial', 'successful', '2026-04-23 18:00:00', NULL, 'PAY-79-01'),
(175, 79, 5, 120.00, 'refund', 'successful', '2026-04-24 17:00:00', 174, 'REF-79-01'),
(176, 80, 10, 80.00, 'initial', 'successful', '2026-05-02 18:00:00', NULL, 'PAY-80-01'),
(177, 81, 7, 140.00, 'initial', 'successful', '2026-05-13 10:00:00', NULL, 'PAY-81-01'),
(178, 81, 7, 140.00, 'refund', 'successful', '2026-05-14 07:00:00', 177, 'REF-81-01'),
(179, 82, 26, 120.00, 'initial', 'successful', '2026-05-24 18:00:00', NULL, 'PAY-82-01'),
(180, 82, 24, 120.00, 'initial', 'successful', '2026-05-24 20:00:00', NULL, 'PAY-82-02'),
(181, 83, 6, 80.00, 'initial', 'successful', '2026-06-04 18:00:00', NULL, 'PAY-83-01'),
(182, 83, 25, 64.00, 'initial', 'successful', '2026-06-04 20:00:00', NULL, 'PAY-83-02'),
(183, 83, 6, 8.89, 'recovery', 'successful', '2026-06-05 16:45:00', NULL, 'REC-83-01'),
(184, 83, 25, 7.11, 'recovery', 'successful', '2026-06-05 16:45:00', NULL, 'REC-83-02'),
(185, 84, 20, 70.00, 'initial', 'successful', '2026-06-16 14:00:00', NULL, 'PAY-84-01'),
(186, 84, 20, 70.00, 'refund', 'successful', '2026-06-17 13:00:00', 185, 'REF-84-01'),
(187, 85, 27, 80.00, 'initial', 'successful', '2026-06-25 18:00:00', NULL, 'PAY-85-01'),
(188, 86, 6, 60.00, 'initial', 'successful', '2026-07-06 14:00:00', NULL, 'PAY-86-01'),
(189, 86, 6, 60.00, 'refund', 'successful', '2026-07-07 11:00:00', 188, 'REF-86-01'),
(190, 87, 32, 25.00, 'initial', 'successful', '2026-07-17 10:00:00', NULL, 'PAY-87-01'),
(191, 87, 30, 25.00, 'initial', 'successful', '2026-07-17 12:00:00', NULL, 'PAY-87-02'),
(192, 88, 15, 80.00, 'initial', 'successful', '2026-07-29 18:00:00', NULL, 'PAY-88-01'),
(193, 88, 9, 64.00, 'initial', 'successful', '2026-07-29 20:00:00', NULL, 'PAY-88-02'),
(194, 88, 15, 8.89, 'recovery', 'successful', '2026-07-30 16:45:00', NULL, 'REC-88-01'),
(195, 88, 9, 7.11, 'recovery', 'successful', '2026-07-30 16:45:00', NULL, 'REC-88-02'),
(196, 89, 20, 80.00, 'initial', 'successful', '2026-08-09 10:00:00', NULL, 'PAY-89-01'),
(197, 89, 20, 80.00, 'refund', 'successful', '2026-08-10 09:00:00', 196, 'REF-89-01'),
(198, 90, 16, 70.00, 'initial', 'successful', '2026-08-18 18:00:00', NULL, 'PAY-90-01'),
(199, 91, 12, 80.00, 'initial', 'successful', '2026-08-30 20:00:00', NULL, 'PAY-91-01'),
(200, 91, 12, 80.00, 'refund', 'successful', '2026-08-31 17:00:00', 199, 'REF-91-01'),
(201, 92, 11, 60.00, 'initial', 'successful', '2026-09-10 12:00:00', NULL, 'PAY-92-01'),
(202, 92, 21, 60.00, 'initial', 'successful', '2026-09-10 14:00:00', NULL, 'PAY-92-02'),
(203, 93, 21, 20.00, 'initial', 'successful', '2026-09-21 14:00:00', NULL, 'PAY-93-01'),
(204, 93, 27, 10.00, 'initial', 'successful', '2026-09-21 16:00:00', NULL, 'PAY-93-02'),
(205, 93, 21, 6.67, 'recovery', 'successful', '2026-09-22 12:45:00', NULL, 'REC-93-01'),
(206, 93, 27, 3.33, 'recovery', 'successful', '2026-09-22 12:45:00', NULL, 'REC-93-02'),
(207, 94, 21, 25.00, 'initial', 'successful', '2026-10-01 14:00:00', NULL, 'PAY-94-01'),
(208, 94, 21, 25.00, 'refund', 'successful', '2026-10-02 13:00:00', 207, 'REF-94-01'),
(209, 95, 19, 50.00, 'initial', 'successful', '2026-10-11 10:00:00', NULL, 'PAY-95-01'),
(210, 96, 28, 200.00, 'initial', 'successful', '2026-10-23 20:00:00', NULL, 'PAY-96-01'),
(211, 96, 28, 200.00, 'refund', 'successful', '2026-10-24 17:00:00', 210, 'REF-96-01'),
(212, 97, 23, 35.00, 'initial', 'successful', '2026-11-02 20:00:00', NULL, 'PAY-97-01'),
(213, 97, 25, 35.00, 'initial', 'successful', '2026-11-02 22:00:00', NULL, 'PAY-97-02'),
(214, 98, 7, 80.00, 'initial', 'successful', '2026-11-13 14:00:00', NULL, 'PAY-98-01'),
(215, 98, 6, 64.00, 'initial', 'successful', '2026-11-13 16:00:00', NULL, 'PAY-98-02'),
(216, 98, 7, 8.89, 'recovery', 'successful', '2026-11-14 12:45:00', NULL, 'REC-98-01'),
(217, 98, 6, 7.11, 'recovery', 'successful', '2026-11-14 12:45:00', NULL, 'REC-98-02'),
(218, 99, 14, 40.00, 'initial', 'successful', '2026-11-24 18:00:00', NULL, 'PAY-99-01'),
(219, 99, 14, 40.00, 'refund', 'successful', '2026-11-25 17:00:00', 218, 'REF-99-01'),
(220, 100, 10, 50.00, 'initial', 'successful', '2026-12-06 10:00:00', NULL, 'PAY-100-01'),
(221, 101, 3, 60.00, 'initial', 'successful', '2026-12-08 00:44:20', NULL, 'PAY-732e263a-f25d-11f1-986e-4cd5775c818a'),
(222, 102, 3, 40.00, 'initial', 'successful', '2026-12-08 00:45:33', NULL, 'PAY-9e914594-f25d-11f1-986e-4cd5775c818a'),
(223, 103, 3, 30.00, 'initial', 'successful', '2026-12-08 00:46:10', NULL, 'PAY-b4f0665d-f25d-11f1-986e-4cd5775c818a'),
(224, 103, 5, 30.00, 'initial', 'successful', '2026-12-08 00:46:38', NULL, 'PAY-c5454a1b-f25d-11f1-986e-4cd5775c818a'),
(225, 103, 5, 30.00, 'refund', 'successful', '2026-12-08 00:47:24', 224, 'REF-e0c5e6bb-f25d-11f1-986e-4cd5775c818a'),
(226, 104, 3, 35.00, 'initial', 'successful', '2026-12-08 00:48:13', NULL, 'PAY-fe696ad8-f25d-11f1-986e-4cd5775c818a'),
(227, 104, 3, 35.00, 'recovery', 'successful', '2026-12-08 00:49:54', NULL, 'PAY-3a8d3d37-f25e-11f1-986e-4cd5775c818a'),
(228, 105, 6, 17.50, 'initial', 'successful', '2026-12-08 00:50:38', NULL, 'PAY-54aa086f-f25e-11f1-986e-4cd5775c818a'),
(229, 105, 6, 17.50, 'refund', 'successful', '2026-12-08 00:50:53', 228, 'REF-5dcea3ea-f25e-11f1-986e-4cd5775c818a');

-- --------------------------------------------------------

--
-- Table structure for table `sports`
--

CREATE TABLE `sports` (
  `sport_id` int NOT NULL,
  `sport_name` varchar(80) NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `sports`
--

INSERT INTO `sports` (`sport_id`, `sport_name`, `status`) VALUES
(1, 'Badminton', 'active'),
(2, 'Futsal', 'active'),
(3, 'Pickleball', 'active'),
(4, 'Basketball', 'active'),
(5, 'Tennis', 'active');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `user_id` int NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `role` enum('customer','admin') NOT NULL DEFAULT 'customer',
  `status` enum('active','inactive') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`user_id`, `full_name`, `email`, `password_hash`, `phone`, `role`, `status`) VALUES
(1, 'Admin ArenaOS', 'admin@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'admin', 'active'),
(2, 'Nur Aisyah', 'aisyah@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'admin', 'active'),
(3, 'Muhammad Amir', 'amir@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(4, 'Nur Sarah', 'sarah@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(5, 'Ahmad Hakim', 'hakim@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(6, 'Siti Hajar', 'hajar@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(7, 'Daniel Tan', 'daniel@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(8, 'Lim Wei Jian', 'weijian@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(9, 'Priya Kumar', 'priya@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(10, 'Arvind Raj', 'arvind@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(11, 'Muhammad Danish', 'danish@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(12, 'Nur Izzati', 'izzati@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(13, 'Adam Farhan', 'adam@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(14, 'Aina Sofia', 'aina@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(15, 'Jason Lee', 'jason@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(16, 'Chloe Wong', 'chloe@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(17, 'Muhammad Irfan', 'irfan@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(18, 'Nur Balqis', 'balqis@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(19, 'Ravi Kumar', 'ravi@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(20, 'Kavitha Devi', 'kavitha@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(21, 'Ahmad Syafiq', 'syafiq@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(22, 'Nur Fatin', 'fatin@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(23, 'Haziq Rahman', 'haziq@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(24, 'Puteri Alya', 'alya@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(25, 'Ryan Goh', 'ryan@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(26, 'Michelle Lim', 'michelle@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(27, 'Muhammad Aiman', 'aiman@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(28, 'Nur Amirah', 'amirah@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(29, 'Farid Ismail', 'farid@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(30, 'Siti Maisarah', 'maisarah@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(31, 'Kevin Chan', 'kevin@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active'),
(32, 'Nadia Hassan', 'nadia@arenaos.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi', NULL, 'customer', 'active');

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_booking_details`
-- (See below for the actual view)
--
CREATE TABLE `vw_booking_details` (
`booking_id` int
,`customer_name` varchar(100)
,`sport_name` varchar(80)
,`facility_name` varchar(100)
,`format_name` varchar(80)
,`booking_type` enum('private','community')
,`start_datetime` datetime
,`end_datetime` datetime
,`player_count` int
,`total_amount` decimal(10,2)
,`recovery_status` enum('not_applicable','not_started','player_search','financial_offer','recovered','failed')
,`status` enum('pending_payment','forming','at_risk','confirmed','completed','cancelled','expired')
,`created_at` datetime
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_community_sessions`
-- (See below for the actual view)
--
CREATE TABLE `vw_community_sessions` (
`booking_id` int
,`sport_name` varchar(80)
,`facility_name` varchar(100)
,`format_name` varchar(80)
,`start_datetime` datetime
,`end_datetime` datetime
,`target_players` int
,`min_players` int
,`joined_players` decimal(32,0)
,`remaining_spots` decimal(33,0)
,`total_amount` decimal(10,2)
,`estimated_price_per_player` decimal(11,2)
,`recovery_status` enum('not_applicable','not_started','player_search','financial_offer','recovered','failed')
,`status` enum('pending_payment','forming','at_risk','confirmed','completed','cancelled','expired')
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_facility_utilization`
-- (See below for the actual view)
--
CREATE TABLE `vw_facility_utilization` (
`facility_id` int
,`facility_name` varchar(100)
,`sport_name` varchar(80)
,`total_bookings` bigint
,`completed_bookings` decimal(23,0)
,`cancelled_bookings` decimal(23,0)
,`total_booked_hours` decimal(45,2)
,`daily_operating_hours` decimal(23,2)
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_monthly_revenue`
-- (See below for the actual view)
--
CREATE TABLE `vw_monthly_revenue` (
`revenue_year` year
,`revenue_month` int
,`revenue_period` varchar(7)
,`gross_revenue` decimal(32,2)
,`total_refunds` decimal(32,2)
,`net_revenue` decimal(32,2)
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_payment_summary`
-- (See below for the actual view)
--
CREATE TABLE `vw_payment_summary` (
`booking_id` int
,`booking_type` enum('private','community')
,`total_amount` decimal(10,2)
,`total_paid` decimal(32,2)
,`total_refunded` decimal(32,2)
,`net_payment` decimal(33,2)
,`outstanding_amount` decimal(34,2)
,`booking_status` enum('pending_payment','forming','at_risk','confirmed','completed','cancelled','expired')
);

--
-- Indexes for dumped tables
--

--
-- Indexes for table `bookings`
--
ALTER TABLE `bookings`
  ADD PRIMARY KEY (`booking_id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `format_id` (`format_id`),
  ADD KEY `idx_availability` (`facility_id`,`status`,`start_datetime`,`end_datetime`),
  ADD KEY `idx_recovery` (`status`,`start_datetime`);

--
-- Indexes for table `facilities`
--
ALTER TABLE `facilities`
  ADD PRIMARY KEY (`facility_id`),
  ADD UNIQUE KEY `facility_name` (`facility_name`),
  ADD KEY `sport_id` (`sport_id`);

--
-- Indexes for table `game_formats`
--
ALTER TABLE `game_formats`
  ADD PRIMARY KEY (`format_id`),
  ADD UNIQUE KEY `sport_id` (`sport_id`,`format_name`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`notification_id`),
  ADD UNIQUE KEY `deduplication_key` (`deduplication_key`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `booking_id` (`booking_id`);

--
-- Indexes for table `participants`
--
ALTER TABLE `participants`
  ADD PRIMARY KEY (`participant_id`),
  ADD UNIQUE KEY `booking_id` (`booking_id`,`user_id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `idx_participants` (`booking_id`,`status`);

--
-- Indexes for table `payments`
--
ALTER TABLE `payments`
  ADD PRIMARY KEY (`payment_id`),
  ADD UNIQUE KEY `transaction_reference` (`transaction_reference`),
  ADD KEY `booking_id` (`booking_id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `original_payment_id` (`original_payment_id`),
  ADD KEY `idx_payment_report` (`payment_status`,`payment_date`);

--
-- Indexes for table `sports`
--
ALTER TABLE `sports`
  ADD PRIMARY KEY (`sport_id`),
  ADD UNIQUE KEY `sport_name` (`sport_name`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`user_id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `bookings`
--
ALTER TABLE `bookings`
  MODIFY `booking_id` int NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `facilities`
--
ALTER TABLE `facilities`
  MODIFY `facility_id` int NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `game_formats`
--
ALTER TABLE `game_formats`
  MODIFY `format_id` int NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `notification_id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=274;

--
-- AUTO_INCREMENT for table `participants`
--
ALTER TABLE `participants`
  MODIFY `participant_id` int NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `payments`
--
ALTER TABLE `payments`
  MODIFY `payment_id` int NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sports`
--
ALTER TABLE `sports`
  MODIFY `sport_id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `user_id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=34;

-- --------------------------------------------------------

--
-- Structure for view `vw_booking_details`
--
DROP TABLE IF EXISTS `vw_booking_details`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `vw_booking_details`  AS SELECT `b`.`booking_id` AS `booking_id`, `u`.`full_name` AS `customer_name`, `s`.`sport_name` AS `sport_name`, `f`.`facility_name` AS `facility_name`, `g`.`format_name` AS `format_name`, `b`.`booking_type` AS `booking_type`, `b`.`start_datetime` AS `start_datetime`, `b`.`end_datetime` AS `end_datetime`, `b`.`player_count` AS `player_count`, `b`.`total_amount` AS `total_amount`, `b`.`recovery_status` AS `recovery_status`, `b`.`status` AS `status`, `b`.`created_at` AS `created_at` FROM ((((`bookings` `b` join `users` `u` on((`b`.`user_id` = `u`.`user_id`))) join `facilities` `f` on((`b`.`facility_id` = `f`.`facility_id`))) join `sports` `s` on((`f`.`sport_id` = `s`.`sport_id`))) left join `game_formats` `g` on((`b`.`format_id` = `g`.`format_id`))) ;

-- --------------------------------------------------------

--
-- Structure for view `vw_community_sessions`
--
DROP TABLE IF EXISTS `vw_community_sessions`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `vw_community_sessions`  AS SELECT `b`.`booking_id` AS `booking_id`, `s`.`sport_name` AS `sport_name`, `f`.`facility_name` AS `facility_name`, `g`.`format_name` AS `format_name`, `b`.`start_datetime` AS `start_datetime`, `b`.`end_datetime` AS `end_datetime`, `b`.`player_count` AS `target_players`, `b`.`min_players` AS `min_players`, coalesce(`p`.`joined_players`,0) AS `joined_players`, (`b`.`player_count` - coalesce(`p`.`joined_players`,0)) AS `remaining_spots`, `b`.`total_amount` AS `total_amount`, round((`b`.`total_amount` / `b`.`player_count`),2) AS `estimated_price_per_player`, `b`.`recovery_status` AS `recovery_status`, `b`.`status` AS `status` FROM ((((`bookings` `b` join `facilities` `f` on((`b`.`facility_id` = `f`.`facility_id`))) join `sports` `s` on((`f`.`sport_id` = `s`.`sport_id`))) join `game_formats` `g` on((`b`.`format_id` = `g`.`format_id`))) left join (select `participants`.`booking_id` AS `booking_id`,sum(`participants`.`player_count`) AS `joined_players` from `participants` where (`participants`.`status` = 'active') group by `participants`.`booking_id`) `p` on((`b`.`booking_id` = `p`.`booking_id`))) WHERE (`b`.`booking_type` = 'community') ;

-- --------------------------------------------------------

--
-- Structure for view `vw_facility_utilization`
--
DROP TABLE IF EXISTS `vw_facility_utilization`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `vw_facility_utilization`  AS SELECT `f`.`facility_id` AS `facility_id`, `f`.`facility_name` AS `facility_name`, `s`.`sport_name` AS `sport_name`, count(`b`.`booking_id`) AS `total_bookings`, sum((case when (`b`.`status` = 'completed') then 1 else 0 end)) AS `completed_bookings`, sum((case when (`b`.`status` = 'cancelled') then 1 else 0 end)) AS `cancelled_bookings`, round((coalesce(sum((case when (`b`.`status` in ('confirmed','completed')) then timestampdiff(MINUTE,`b`.`start_datetime`,`b`.`end_datetime`) else 0 end)),0) / 60),2) AS `total_booked_hours`, round((timestampdiff(MINUTE,`f`.`opening_time`,`f`.`closing_time`) / 60),2) AS `daily_operating_hours` FROM ((`facilities` `f` join `sports` `s` on((`f`.`sport_id` = `s`.`sport_id`))) left join `bookings` `b` on((`f`.`facility_id` = `b`.`facility_id`))) GROUP BY `f`.`facility_id`, `f`.`facility_name`, `s`.`sport_name`, `f`.`opening_time`, `f`.`closing_time` ;

-- --------------------------------------------------------

--
-- Structure for view `vw_monthly_revenue`
--
DROP TABLE IF EXISTS `vw_monthly_revenue`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `vw_monthly_revenue`  AS SELECT year(`payments`.`payment_date`) AS `revenue_year`, month(`payments`.`payment_date`) AS `revenue_month`, date_format(`payments`.`payment_date`,'%Y-%m') AS `revenue_period`, sum((case when (`payments`.`transaction_type` in ('initial','recovery')) then `payments`.`amount` else 0 end)) AS `gross_revenue`, sum((case when (`payments`.`transaction_type` = 'refund') then `payments`.`amount` else 0 end)) AS `total_refunds`, sum((case when (`payments`.`transaction_type` = 'refund') then -(`payments`.`amount`) else `payments`.`amount` end)) AS `net_revenue` FROM `payments` WHERE (`payments`.`payment_status` = 'successful') GROUP BY year(`payments`.`payment_date`), month(`payments`.`payment_date`), date_format(`payments`.`payment_date`,'%Y-%m') ;

-- --------------------------------------------------------

--
-- Structure for view `vw_payment_summary`
--
DROP TABLE IF EXISTS `vw_payment_summary`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `vw_payment_summary`  AS SELECT `b`.`booking_id` AS `booking_id`, `b`.`booking_type` AS `booking_type`, `b`.`total_amount` AS `total_amount`, coalesce(`p`.`total_paid`,0) AS `total_paid`, coalesce(`p`.`total_refunded`,0) AS `total_refunded`, (coalesce(`p`.`total_paid`,0) - coalesce(`p`.`total_refunded`,0)) AS `net_payment`, (case when (`b`.`status` in ('cancelled','expired')) then 0 else greatest(((`b`.`total_amount` - coalesce(`p`.`total_paid`,0)) + coalesce(`p`.`total_refunded`,0)),0) end) AS `outstanding_amount`, `b`.`status` AS `booking_status` FROM (`bookings` `b` left join (select `payments`.`booking_id` AS `booking_id`,sum((case when (`payments`.`transaction_type` in ('initial','recovery')) then `payments`.`amount` else 0 end)) AS `total_paid`,sum((case when (`payments`.`transaction_type` = 'refund') then `payments`.`amount` else 0 end)) AS `total_refunded` from `payments` where (`payments`.`payment_status` = 'successful') group by `payments`.`booking_id`) `p` on((`b`.`booking_id` = `p`.`booking_id`))) ;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `bookings`
--
ALTER TABLE `bookings`
  ADD CONSTRAINT `bookings_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`),
  ADD CONSTRAINT `bookings_ibfk_2` FOREIGN KEY (`facility_id`) REFERENCES `facilities` (`facility_id`),
  ADD CONSTRAINT `bookings_ibfk_3` FOREIGN KEY (`format_id`) REFERENCES `game_formats` (`format_id`);

--
-- Constraints for table `facilities`
--
ALTER TABLE `facilities`
  ADD CONSTRAINT `facilities_ibfk_1` FOREIGN KEY (`sport_id`) REFERENCES `sports` (`sport_id`);

--
-- Constraints for table `game_formats`
--
ALTER TABLE `game_formats`
  ADD CONSTRAINT `game_formats_ibfk_1` FOREIGN KEY (`sport_id`) REFERENCES `sports` (`sport_id`);

--
-- Constraints for table `notifications`
--
ALTER TABLE `notifications`
  ADD CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`),
  ADD CONSTRAINT `notifications_ibfk_2` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`booking_id`);

--
-- Constraints for table `participants`
--
ALTER TABLE `participants`
  ADD CONSTRAINT `participants_ibfk_1` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`booking_id`),
  ADD CONSTRAINT `participants_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`);

--
-- Constraints for table `payments`
--
ALTER TABLE `payments`
  ADD CONSTRAINT `payments_ibfk_1` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`booking_id`),
  ADD CONSTRAINT `payments_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`),
  ADD CONSTRAINT `payments_ibfk_3` FOREIGN KEY (`original_payment_id`) REFERENCES `payments` (`payment_id`);

DELIMITER $$
--
-- Events
--
CREATE DEFINER=`root`@`localhost` EVENT `evt_auto_recover` ON SCHEDULE EVERY 1 MINUTE STARTS '2026-12-08 00:41:16' ON COMPLETION NOT PRESERVE DISABLE DO CALL sp_auto_recover()$$

CREATE DEFINER=`root`@`localhost` EVENT `evt_expire_bookings` ON SCHEDULE EVERY 1 MINUTE STARTS '2026-12-08 00:41:16' ON COMPLETION NOT PRESERVE ENABLE DO CALL sp_expire_bookings()$$

CREATE DEFINER=`root`@`localhost` EVENT `evt_complete_bookings` ON SCHEDULE EVERY 1 MINUTE STARTS '2026-12-08 00:41:16' ON COMPLETION NOT PRESERVE ENABLE DO CALL sp_complete_bookings()$$

DELIMITER ;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
