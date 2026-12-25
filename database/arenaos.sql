-- ArenaOS complete clean-install SQL (main distribution)
-- Source: dev/phase-4-professional-refinement at 5d926331708e05670ccb135cd74fdfec833d5734
-- Import ONCE into a new, empty MySQL database. Do not import over existing data.
-- Contains the sanitized December snapshot and migrations 004, 005 and 006 in order.
-- Do not separately run those migrations after this import. No default user accounts.
-- Use a database owner and stop on any SQL error. MySQL DDL is not atomic.

-- ===== BEGIN database/arenaos.sql =====
-- ArenaOS sanitized fresh-install snapshot (2026-12-24).
-- Import into an empty database only. Do not reapply legacy migrations 001-003.
-- No account, booking, participant, payment or notification records are seeded.
-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: Dec 24, 2026 at 03:37 PM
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

CREATE PROCEDURE `sp_cancel_booking` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_spots` INT, IN `p_request` VARCHAR(40), IN `p_last_payment` INT, IN `p_expected_refund` DECIMAL(10,2))   cancelling: BEGIN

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

CREATE PROCEDURE `sp_check_availability` (IN `p_facility_id` INT, IN `p_start` DATETIME, IN `p_end` DATETIME, OUT `p_available` INT)   BEGIN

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

CREATE PROCEDURE `sp_check_pending_settlements` ()   BEGIN
    SELECT *
    FROM vw_settlement_pricing
    WHERE settlement_deadline <= NOW()
    ORDER BY settlement_deadline;
END$$

CREATE PROCEDURE `sp_complete_bookings` ()   BEGIN
    DECLARE v_last INT DEFAULT 0;
    DECLARE v_id INT;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    completion_loop:LOOP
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
      AND status = 'active'
    FOR UPDATE;

    IF EXISTS(SELECT 1 FROM payments WHERE transaction_reference=p_request AND user_id=p_user_id) THEN
        COMMIT;
        SELECT booking_id FROM payments WHERE transaction_reference=p_request AND user_id=p_user_id;
        LEAVE booking;
    END IF;
    IF p_request IS NULL OR SECOND(p_start)<>0 OR SECOND(p_end)<>0 OR MINUTE(p_start)<>0 OR MINUTE(p_end)<>0 OR TIMESTAMPDIFF(SECOND,p_start,p_end) NOT IN (3600,7200,10800) THEN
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

CREATE PROCEDURE `sp_expire_bookings` ()   BEGIN

    UPDATE bookings
    SET status = 'expired'
    WHERE status = 'pending_payment'
      AND payment_expiry_at <= NOW();

    UPDATE participants
    SET status = 'expired'
    WHERE status = 'pending_payment'
      AND payment_expiry_at <= NOW();

END$$

CREATE PROCEDURE `sp_join_session` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_players` INT, IN `p_quote` DECIMAL(10,2), IN `p_request` VARCHAR(40))   joining: BEGIN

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

CREATE PROCEDURE `sp_process_payment` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_amount` DECIMAL(10,2), IN `p_type` VARCHAR(20), IN `p_request` VARCHAR(40))   BEGIN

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

CREATE PROCEDURE `sp_process_refund` (IN `p_payment_id` INT, IN `p_amount` DECIMAL(10,2))   BEGIN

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
  `payment_expiry_at` datetime DEFAULT NULL,
  `recovery_arrangement` varchar(100) DEFAULT NULL,
  `player_limit` int DEFAULT NULL,
  `upfront_price_per_player` decimal(10,2) DEFAULT NULL,
  `final_price_per_player` decimal(10,2) DEFAULT NULL,
  `settled_at` datetime DEFAULT NULL,
  `settlement_status` enum('not_applicable','pending','settled','refunded') NOT NULL DEFAULT 'not_applicable'
) ;

-- --------------------------------------------------------

--
-- Table structure for table `facilities`
--

CREATE TABLE `facilities` (
  `facility_id` int NOT NULL,
  `sport_id` int NOT NULL,
  `facility_name` varchar(100) NOT NULL,
  `max_capacity` int NOT NULL,
  `booking_mode` enum('private','community','both') NOT NULL DEFAULT 'both',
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

INSERT INTO `facilities` (`facility_id`, `sport_id`, `facility_name`, `max_capacity`, `booking_mode`, `peak_rate`, `off_peak_rate`, `peak_start`, `peak_end`, `opening_time`, `closing_time`, `status`) VALUES
(1, 1, 'Badminton Court 01', 4, 'both', 30.00, 20.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(2, 1, 'Badminton Court 02', 4, 'both', 30.00, 20.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(3, 1, 'Badminton Court 03', 4, 'both', 35.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(4, 1, 'Badminton Court 04', 4, 'both', 35.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(5, 2, 'Futsal Court 01', 15, 'both', 100.00, 70.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(6, 2, 'Futsal Court 02', 20, 'both', 120.00, 80.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(7, 3, 'Pickleball Court 01', 4, 'both', 40.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(8, 3, 'Pickleball Court 02', 4, 'both', 40.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(9, 4, 'Basketball Court 01', 10, 'both', 100.00, 70.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(10, 4, 'Basketball Court 02', 10, 'both', 80.00, 60.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(11, 5, 'Tennis Court 01', 4, 'both', 40.00, 25.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(12, 5, 'Tennis Court 02', 4, 'both', 50.00, 30.00, '18:00:00', '22:00:00', '08:00:00', '23:00:00', 'active'),
(13, 1, 'Badminton BAM Court', 8, 'both', 30.00, 24.00, '17:00:00', '22:00:00', '06:00:00', '23:59:00', 'active');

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
(1, 1, 'Singles', 4, 2, 'active'),
(2, 1, 'Doubles', 8, 4, 'active'),
(3, 2, '5 vs 5', 20, 10, 'active'),
(4, 3, 'Singles', 4, 2, 'active'),
(5, 3, 'Doubles', 8, 4, 'active'),
(6, 4, '3 vs 3', 15, 6, 'active'),
(7, 4, '5 vs 5', 20, 10, 'active'),
(8, 5, 'Singles', 4, 2, 'active'),
(9, 5, 'Doubles', 8, 4, 'active');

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

-- Account seed records omitted. Provision accounts locally after import.

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_booking_details`
-- (See below for the actual view)
--
CREATE TABLE `vw_booking_details` (
`booking_id` int
,`booking_type` enum('private','community')
,`created_at` datetime
,`customer_name` varchar(100)
,`end_datetime` datetime
,`facility_name` varchar(100)
,`format_name` varchar(80)
,`player_count` int
,`recovery_status` enum('not_applicable','not_started','player_search','financial_offer','recovered','failed')
,`sport_name` varchar(80)
,`start_datetime` datetime
,`status` enum('pending_payment','forming','at_risk','confirmed','completed','cancelled','expired')
,`total_amount` decimal(10,2)
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_community_sessions`
-- (See below for the actual view)
--
CREATE TABLE `vw_community_sessions` (
`booking_id` int
,`end_datetime` datetime
,`estimated_price_per_player` decimal(11,2)
,`facility_name` varchar(100)
,`format_name` varchar(80)
,`joined_players` decimal(32,0)
,`min_players` int
,`recovery_status` enum('not_applicable','not_started','player_search','financial_offer','recovered','failed')
,`remaining_spots` decimal(33,0)
,`sport_name` varchar(80)
,`start_datetime` datetime
,`status` enum('pending_payment','forming','at_risk','confirmed','completed','cancelled','expired')
,`target_players` int
,`total_amount` decimal(10,2)
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_facility_utilization`
-- (See below for the actual view)
--
CREATE TABLE `vw_facility_utilization` (
`cancelled_bookings` decimal(23,0)
,`completed_bookings` decimal(23,0)
,`daily_operating_hours` decimal(23,2)
,`facility_id` int
,`facility_name` varchar(100)
,`sport_name` varchar(80)
,`total_booked_hours` decimal(45,2)
,`total_bookings` bigint
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_monthly_revenue`
-- (See below for the actual view)
--
CREATE TABLE `vw_monthly_revenue` (
`gross_revenue` decimal(32,2)
,`net_revenue` decimal(32,2)
,`revenue_month` int
,`revenue_period` varchar(7)
,`revenue_year` year
,`total_refunds` decimal(32,2)
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_payment_summary`
-- (See below for the actual view)
--
CREATE TABLE `vw_payment_summary` (
`booking_id` int
,`booking_status` enum('pending_payment','forming','at_risk','confirmed','completed','cancelled','expired')
,`booking_type` enum('private','community')
,`net_payment` decimal(33,2)
,`outstanding_amount` decimal(34,2)
,`total_amount` decimal(10,2)
,`total_paid` decimal(32,2)
,`total_refunded` decimal(32,2)
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_pending_settlements`
-- (See below for the actual view)
--
CREATE TABLE `vw_pending_settlements` (
`booking_id` int
,`facility_id` int
,`joined_players` decimal(32,0)
,`min_players` int
,`player_limit` int
,`settlement_deadline` datetime
,`start_datetime` datetime
,`total_amount` decimal(10,2)
);

-- --------------------------------------------------------

--
-- Stand-in structure for view `vw_settlement_pricing`
-- (See below for the actual view)
--
CREATE TABLE `vw_settlement_pricing` (
`booking_id` int
,`estimated_final_price` decimal(11,2)
,`joined_players` decimal(32,0)
,`min_players` int
,`participation_status` varchar(20)
,`player_limit` int
,`settlement_deadline` datetime
,`total_amount` decimal(10,2)
,`upfront_price` decimal(24,4)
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
  MODIFY `notification_id` int NOT NULL AUTO_INCREMENT;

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
  MODIFY `user_id` int NOT NULL AUTO_INCREMENT;

-- --------------------------------------------------------

--
-- Structure for view `vw_booking_details`
--
DROP TABLE IF EXISTS `vw_booking_details`;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_booking_details`  AS SELECT `b`.`booking_id` AS `booking_id`, `u`.`full_name` AS `customer_name`, `s`.`sport_name` AS `sport_name`, `f`.`facility_name` AS `facility_name`, `g`.`format_name` AS `format_name`, `b`.`booking_type` AS `booking_type`, `b`.`start_datetime` AS `start_datetime`, `b`.`end_datetime` AS `end_datetime`, `b`.`player_count` AS `player_count`, `b`.`total_amount` AS `total_amount`, `b`.`recovery_status` AS `recovery_status`, `b`.`status` AS `status`, `b`.`created_at` AS `created_at` FROM ((((`bookings` `b` join `users` `u` on((`b`.`user_id` = `u`.`user_id`))) join `facilities` `f` on((`b`.`facility_id` = `f`.`facility_id`))) join `sports` `s` on((`f`.`sport_id` = `s`.`sport_id`))) left join `game_formats` `g` on((`b`.`format_id` = `g`.`format_id`))) ;

-- --------------------------------------------------------

--
-- Structure for view `vw_community_sessions`
--
DROP TABLE IF EXISTS `vw_community_sessions`;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_community_sessions`  AS SELECT `b`.`booking_id` AS `booking_id`, `s`.`sport_name` AS `sport_name`, `f`.`facility_name` AS `facility_name`, `g`.`format_name` AS `format_name`, `b`.`start_datetime` AS `start_datetime`, `b`.`end_datetime` AS `end_datetime`, `b`.`player_count` AS `target_players`, `b`.`min_players` AS `min_players`, coalesce(`p`.`joined_players`,0) AS `joined_players`, (`b`.`player_count` - coalesce(`p`.`joined_players`,0)) AS `remaining_spots`, `b`.`total_amount` AS `total_amount`, round((`b`.`total_amount` / `b`.`player_count`),2) AS `estimated_price_per_player`, `b`.`recovery_status` AS `recovery_status`, `b`.`status` AS `status` FROM ((((`bookings` `b` join `facilities` `f` on((`b`.`facility_id` = `f`.`facility_id`))) join `sports` `s` on((`f`.`sport_id` = `s`.`sport_id`))) join `game_formats` `g` on((`b`.`format_id` = `g`.`format_id`))) left join (select `participants`.`booking_id` AS `booking_id`,sum(`participants`.`player_count`) AS `joined_players` from `participants` where (`participants`.`status` = 'active') group by `participants`.`booking_id`) `p` on((`b`.`booking_id` = `p`.`booking_id`))) WHERE (`b`.`booking_type` = 'community') ;

-- --------------------------------------------------------

--
-- Structure for view `vw_facility_utilization`
--
DROP TABLE IF EXISTS `vw_facility_utilization`;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_facility_utilization`  AS SELECT `f`.`facility_id` AS `facility_id`, `f`.`facility_name` AS `facility_name`, `s`.`sport_name` AS `sport_name`, count(`b`.`booking_id`) AS `total_bookings`, sum((case when (`b`.`status` = 'completed') then 1 else 0 end)) AS `completed_bookings`, sum((case when (`b`.`status` = 'cancelled') then 1 else 0 end)) AS `cancelled_bookings`, round((coalesce(sum((case when (`b`.`status` in ('confirmed','completed')) then timestampdiff(MINUTE,`b`.`start_datetime`,`b`.`end_datetime`) else 0 end)),0) / 60),2) AS `total_booked_hours`, round((timestampdiff(MINUTE,`f`.`opening_time`,`f`.`closing_time`) / 60),2) AS `daily_operating_hours` FROM ((`facilities` `f` join `sports` `s` on((`f`.`sport_id` = `s`.`sport_id`))) left join `bookings` `b` on((`f`.`facility_id` = `b`.`facility_id`))) GROUP BY `f`.`facility_id`, `f`.`facility_name`, `s`.`sport_name`, `f`.`opening_time`, `f`.`closing_time` ;

-- --------------------------------------------------------

--
-- Structure for view `vw_monthly_revenue`
--
DROP TABLE IF EXISTS `vw_monthly_revenue`;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_monthly_revenue`  AS SELECT year(`payments`.`payment_date`) AS `revenue_year`, month(`payments`.`payment_date`) AS `revenue_month`, date_format(`payments`.`payment_date`,'%Y-%m') AS `revenue_period`, sum((case when (`payments`.`transaction_type` in ('initial','recovery')) then `payments`.`amount` else 0 end)) AS `gross_revenue`, sum((case when (`payments`.`transaction_type` = 'refund') then `payments`.`amount` else 0 end)) AS `total_refunds`, sum((case when (`payments`.`transaction_type` = 'refund') then -(`payments`.`amount`) else `payments`.`amount` end)) AS `net_revenue` FROM `payments` WHERE (`payments`.`payment_status` = 'successful') GROUP BY year(`payments`.`payment_date`), month(`payments`.`payment_date`), date_format(`payments`.`payment_date`,'%Y-%m') ;

-- --------------------------------------------------------

--
-- Structure for view `vw_payment_summary`
--
DROP TABLE IF EXISTS `vw_payment_summary`;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_payment_summary`  AS SELECT `b`.`booking_id` AS `booking_id`, `b`.`booking_type` AS `booking_type`, `b`.`total_amount` AS `total_amount`, coalesce(`p`.`total_paid`,0) AS `total_paid`, coalesce(`p`.`total_refunded`,0) AS `total_refunded`, (coalesce(`p`.`total_paid`,0) - coalesce(`p`.`total_refunded`,0)) AS `net_payment`, (case when (`b`.`status` in ('cancelled','expired')) then 0 else greatest(((`b`.`total_amount` - coalesce(`p`.`total_paid`,0)) + coalesce(`p`.`total_refunded`,0)),0) end) AS `outstanding_amount`, `b`.`status` AS `booking_status` FROM (`bookings` `b` left join (select `payments`.`booking_id` AS `booking_id`,sum((case when (`payments`.`transaction_type` in ('initial','recovery')) then `payments`.`amount` else 0 end)) AS `total_paid`,sum((case when (`payments`.`transaction_type` = 'refund') then `payments`.`amount` else 0 end)) AS `total_refunded` from `payments` where (`payments`.`payment_status` = 'successful') group by `payments`.`booking_id`) `p` on((`b`.`booking_id` = `p`.`booking_id`))) ;

-- --------------------------------------------------------

--
-- Structure for view `vw_pending_settlements`
--
DROP TABLE IF EXISTS `vw_pending_settlements`;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_pending_settlements`  AS SELECT `b`.`booking_id` AS `booking_id`, `b`.`facility_id` AS `facility_id`, `b`.`min_players` AS `min_players`, `b`.`player_limit` AS `player_limit`, `b`.`total_amount` AS `total_amount`, `b`.`start_datetime` AS `start_datetime`, (`b`.`start_datetime` - interval 90 minute) AS `settlement_deadline`, coalesce(sum(`p`.`player_count`),0) AS `joined_players` FROM (`bookings` `b` left join `participants` `p` on(((`b`.`booking_id` = `p`.`booking_id`) and (`p`.`status` = 'active')))) WHERE ((`b`.`booking_type` = 'community') AND (`b`.`settlement_status` = 'pending') AND (`b`.`status` in ('forming','at_risk'))) GROUP BY `b`.`booking_id`, `b`.`facility_id`, `b`.`min_players`, `b`.`player_limit`, `b`.`total_amount`, `b`.`start_datetime` ;

-- --------------------------------------------------------

--
-- Structure for view `vw_settlement_pricing`
--
DROP TABLE IF EXISTS `vw_settlement_pricing`;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_settlement_pricing`  AS SELECT `vw_pending_settlements`.`booking_id` AS `booking_id`, `vw_pending_settlements`.`min_players` AS `min_players`, `vw_pending_settlements`.`player_limit` AS `player_limit`, `vw_pending_settlements`.`joined_players` AS `joined_players`, `vw_pending_settlements`.`total_amount` AS `total_amount`, `vw_pending_settlements`.`settlement_deadline` AS `settlement_deadline`, (ceiling(((`vw_pending_settlements`.`total_amount` * 100) / nullif(`vw_pending_settlements`.`min_players`,0))) / 100) AS `upfront_price`, (case when (`vw_pending_settlements`.`joined_players` >= `vw_pending_settlements`.`min_players`) then round((`vw_pending_settlements`.`total_amount` / `vw_pending_settlements`.`joined_players`),2) else NULL end) AS `estimated_final_price`, (case when (`vw_pending_settlements`.`joined_players` < `vw_pending_settlements`.`min_players`) then 'insufficient_players' when (`vw_pending_settlements`.`joined_players` >= `vw_pending_settlements`.`player_limit`) then 'full' else 'minimum_reached' end) AS `participation_status` FROM `vw_pending_settlements` ;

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

-- Create events in the same time zone as Malaysian booking DATETIME values.
SET SESSION time_zone = '+08:00';
DELIMITER $$
--
-- Events
--
CREATE EVENT `evt_auto_recover` ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE ON COMPLETION NOT PRESERVE DISABLE DO CALL sp_auto_recover()$$

CREATE EVENT `evt_expire_bookings` ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE ON COMPLETION NOT PRESERVE ENABLE DO CALL sp_expire_bookings()$$

CREATE EVENT `evt_complete_bookings` ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE ON COMPLETION NOT PRESERVE ENABLE DO CALL sp_complete_bookings()$$

DELIMITER ;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
-- ===== END database/arenaos.sql =====

-- ===== BEGIN database/migrations/004_shared_games.sql =====
-- Phase 05. Apply ONCE to the 24 December snapshot in maintenance mode.
-- Stop scheduled writers and take a restorable private backup first. Do not use --force.
SET SESSION time_zone = '+08:00';
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY';
DELIMITER $$
DROP PROCEDURE IF EXISTS phase05_preflight$$
CREATE PROCEDURE phase05_preflight()
BEGIN
    IF (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE()
        AND ((table_name='bookings' AND column_name IN ('player_limit','upfront_price_per_player',
          'final_price_per_player','settled_at','settlement_status','recovery_arrangement'))
          OR (table_name='facilities' AND column_name='booking_mode'))) <> 7 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected December snapshot columns. Check schema before proceeding.';
    END IF;
    IF EXISTS(SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema=DATABASE()
      AND table_name='bookings' AND constraint_name='chk_shared_terms') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration 004 is already installed. Check the release record.';
    END IF;
    IF EXISTS(SELECT 1 FROM bookings WHERE booking_type='community'
       AND status IN ('pending_payment','forming','at_risk','confirmed')) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Finish open legacy community games under their original terms before cutover.';
    END IF;
END$$
CALL phase05_preflight()$$
DROP PROCEDURE phase05_preflight$$
-- The supplied local export may have been imported using UTC.
ALTER EVENT evt_auto_recover ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE DISABLE DO BEGIN END$$
ALTER EVENT evt_expire_bookings ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE$$
ALTER EVENT evt_complete_bookings ON SCHEDULE EVERY 1 MINUTE STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE$$
-- Align the supplied names without changing format IDs or resizing any court.
UPDATE game_formats g JOIN sports s USING(sport_id)
SET g.format_name=CASE WHEN s.sport_name='Futsal' THEN 'Standard'
                      WHEN g.format_name='3 vs 3' THEN '3v3' ELSE '5v5' END
WHERE (s.sport_name='Futsal' AND g.format_name='5 vs 5')
   OR (s.sport_name='Basketball' AND g.format_name IN ('3 vs 3','5 vs 5'))$$
-- Obsolete extra-charge entry points must not modify new reservations.
DROP PROCEDURE IF EXISTS sp_auto_recover$$
DROP PROCEDURE IF EXISTS sp_accept_recovery$$
ALTER TABLE bookings ADD CONSTRAINT chk_shared_terms CHECK (
    settlement_status='not_applicable' OR
    (booking_type='community' AND min_players IS NOT NULL AND min_players>0 AND
     player_limit IS NOT NULL AND player_limit=player_count AND player_limit>=min_players AND
     upfront_price_per_player IS NOT NULL AND upfront_price_per_player>0 AND
     ((settlement_status='pending' AND settled_at IS NULL) OR
      (settlement_status IN ('settled','refunded') AND settled_at IS NOT NULL)))
)$$

-- A paid spot must be backed by the payer's own successful net transactions.
CREATE OR REPLACE VIEW vw_paid_spots AS
SELECT p.booking_id,p.participant_id,p.user_id,p.player_count,p.participant_fee
FROM participants p JOIN (
    SELECT booking_id,user_id,SUM(IF(transaction_type='refund',-amount,amount)) AS balance
    FROM payments WHERE payment_status='successful' GROUP BY booking_id,user_id
) m USING(booking_id,user_id)
WHERE p.status='active' AND p.player_count>0
  AND m.balance=p.participant_fee+IF(p.recovery_decision='accepted',p.recovery_fee,0)$$

CREATE OR REPLACE VIEW vw_community_sessions AS
SELECT b.booking_id,s.sport_id,s.sport_name,f.facility_name,g.format_name,b.start_datetime,b.end_datetime,
    b.player_count AS target_players,b.min_players,COALESCE(p.spots,0) AS joined_players,
    b.player_count-COALESCE(p.spots,0) AS remaining_spots,b.total_amount,
    FLOOR(b.total_amount*100/b.player_count)/100 AS estimated_price_per_player,
    b.upfront_price_per_player,b.final_price_per_player,b.settlement_status,
    b.start_datetime - INTERVAL 90 MINUTE AS settlement_deadline,b.recovery_status,b.status,
    (f.status='active' AND f.booking_mode IN ('community','both') AND s.status='active'
     AND g.status='active' AND f.max_capacity>=b.player_count AND g.sport_id=s.sport_id
     AND NOT EXISTS(SELECT 1 FROM payments m WHERE m.booking_id=b.booking_id AND m.payment_status='pending')
     AND COALESCE(p.spots,0)=(SELECT COALESCE(SUM(a.player_count),0) FROM participants a
        WHERE a.booking_id=b.booking_id AND a.status='active')) AS eligible
FROM bookings b JOIN facilities f USING(facility_id) JOIN sports s USING(sport_id)
JOIN game_formats g ON g.format_id=b.format_id
LEFT JOIN (SELECT booking_id,SUM(player_count) spots FROM vw_paid_spots GROUP BY booking_id) p USING(booking_id)
WHERE b.booking_type='community'$$

CREATE OR REPLACE VIEW vw_pending_settlements AS
SELECT v.booking_id,b.facility_id,v.min_players,b.player_limit,v.total_amount,v.start_datetime,
    v.settlement_deadline,v.joined_players
FROM vw_community_sessions v JOIN bookings b USING(booking_id)
WHERE v.settlement_status='pending' AND v.status='forming'$$

-- Internal only. Caller owns the booking row and transaction. Never refund an uncertain transfer twice.
DROP PROCEDURE IF EXISTS sp_return_share$$
CREATE PROCEDURE sp_return_share(IN bid INT, IN uid INT, IN due DECIMAL(10,2))
BEGIN
    DECLARE charge_id INT;
    DECLARE available_amount DECIMAL(10,2);
    IF due IS NULL OR due<0 OR EXISTS(SELECT 1 FROM payments WHERE booking_id=bid AND user_id=uid
        AND payment_status='pending') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment needs review. Please contact the centre.';
    END IF;
    WHILE due>0 DO
        SET charge_id=NULL;
        SELECT p.payment_id,p.amount-COALESCE(SUM(r.amount),0)
        INTO charge_id,available_amount
        FROM payments p LEFT JOIN payments r ON r.original_payment_id=p.payment_id
          AND r.transaction_type='refund' AND r.payment_status='successful'
        WHERE p.booking_id=bid AND p.user_id=uid AND p.payment_status='successful'
          AND p.transaction_type IN ('initial','recovery')
        GROUP BY p.payment_id,p.amount HAVING p.amount>COALESCE(SUM(r.amount),0)
        ORDER BY p.payment_id LIMIT 1;
        IF charge_id IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='No matching refundable payment. Please contact the centre.';
        END IF;
        SET available_amount=LEAST(available_amount,due);
        CALL sp_process_refund(charge_id,available_amount);
        SET due=due-available_amount;
    END WHILE;
END$$

-- Preserve the legacy recommendation signature for exclusive rentals. Shared offers
-- require a format and a limit and use the mode-aware availability lookup in PHP.
DROP PROCEDURE IF EXISTS sp_allocate_facility$$
CREATE PROCEDURE sp_allocate_facility(IN p_sport_id INT, IN p_start DATETIME, IN p_end DATETIME,
    IN p_players INT, IN p_budget DECIMAL(10,2))
BEGIN
    DECLARE done BOOLEAN DEFAULT FALSE;
    DECLARE court,best,available INT;
    DECLARE cost,lowest DECIMAL(10,2);
    DECLARE courts CURSOR FOR SELECT facility_id FROM facilities
      WHERE sport_id=p_sport_id AND booking_mode IN ('both','private') AND status='active'
      AND max_capacity>=COALESCE(p_players,1) ORDER BY facility_id;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done=TRUE;
    OPEN courts;
    candidates: LOOP
        FETCH courts INTO court;
        IF done THEN LEAVE candidates; END IF;
        CALL sp_check_availability(court,p_start,p_end,available);
        IF available AND p_start BETWEEN NOW()+INTERVAL 15 MINUTE AND NOW()+INTERVAL 14 DAY THEN
            CALL sp_calculate_price(court,p_start,p_end,cost);
            IF cost>0 AND cost<=p_budget AND (lowest IS NULL OR cost<lowest) THEN
                SET best=court,lowest=cost;
            END IF;
        END IF;
    END LOOP;
    CLOSE courts;
    SELECT facility_id,facility_name,lowest rental_price FROM facilities WHERE facility_id=best;
END$$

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
    IF p_request IS NULL OR p_request = '' OR SECOND(p_start)<>0 OR SECOND(p_end)<>0 THEN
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

DROP PROCEDURE IF EXISTS sp_join_session$$
CREATE PROCEDURE `sp_join_session` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_players` INT, IN `p_quote` DECIMAL(10,2), IN `p_request` VARCHAR(40))   joining: BEGIN

    DECLARE v_target INT;
    DECLARE v_joined INT;
    DECLARE v_total DECIMAL(10,2);
    DECLARE v_unit DECIMAL(10,2);
    DECLARE v_fee DECIMAL(10,2);
    DECLARE v_start DATETIME;
    DECLARE v_status VARCHAR(30);
    DECLARE v_state VARCHAR(30);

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
        settlement_status,upfront_price_per_player
    INTO
        v_target,
        v_total,
        v_start,
        v_status,
        v_state,v_unit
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
       OR v_status <> 'forming'
       OR v_state <> 'pending' OR v_unit IS NULL
       OR NOT EXISTS (
           SELECT 1 FROM bookings b JOIN facilities f USING(facility_id)
           JOIN sports s USING(sport_id)
           JOIN game_formats g ON g.format_id=b.format_id AND g.sport_id=f.sport_id
           WHERE b.booking_id=p_booking_id AND f.max_capacity>=v_target AND f.booking_mode IN ('both','community')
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

    SELECT COALESCE(SUM(player_count),0) INTO v_joined
    FROM participants
    WHERE booking_id = p_booking_id
      AND status = 'active';

    IF EXISTS(SELECT 1 FROM payments WHERE booking_id=p_booking_id AND payment_status='pending')
       OR v_joined<>(SELECT COALESCE(SUM(player_count),0) FROM vw_paid_spots WHERE booking_id=p_booking_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payments need review before more players can join.';
    END IF;
    IF v_joined + p_players > v_target THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Not enough player spots';
    END IF;

    SET v_fee = v_unit * p_players;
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

    INSERT INTO notifications(user_id,booking_id,message,deduplication_key)
    VALUES(p_user_id,p_booking_id,'Your spots are reserved. Check your booking for the final price after registration closes.',CONCAT('JOIN-',p_request));
    IF v_joined + p_players = v_target THEN
        INSERT INTO notifications(user_id,booking_id,message,deduplication_key)
        SELECT user_id,booking_id,'All spots are filled. We will confirm the final price 90 minutes before play.',CONCAT('FULL-',p_request,'-',user_id)
        FROM participants WHERE booking_id=p_booking_id AND status='active';
    END IF;

    COMMIT;

    SELECT
        p_booking_id AS booking_id,
        v_fee AS amount_paid,
        v_target-v_joined-p_players AS remaining_spots;

END$$

DROP PROCEDURE IF EXISTS sp_cancel_booking$$
CREATE PROCEDURE `sp_cancel_booking` (IN `p_booking_id` INT, IN `p_user_id` INT, IN `p_spots` INT, IN `p_request` VARCHAR(40), IN `p_last_payment` INT, IN `p_expected_refund` DECIMAL(10,2))   cancelling: BEGIN

    DECLARE v_owner INT;
    DECLARE v_state VARCHAR(20);
    DECLARE v_type VARCHAR(20);
    DECLARE v_status VARCHAR(30);
    DECLARE v_start DATETIME;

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

    SELECT user_id,booking_type,status,start_datetime,settlement_status
    INTO v_owner,v_type,v_status,v_start,v_state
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
       OR (v_type='community' AND v_state<>'pending')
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
                recovery_status = 'not_applicable'
            WHERE booking_id = p_booking_id;

        ELSE

            UPDATE bookings
            SET status = 'cancelled',settlement_status='refunded',settled_at=NOW()
            WHERE booking_id = p_booking_id;

        END IF;

    END IF;

    IF v_remaining<=0 OR NOT (v_remaining <=> p_expected_refund) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund changed. Review cancellation again.';
    END IF;

    SET v_refund=v_remaining;
    CALL sp_return_share(p_booking_id,p_user_id,v_remaining);

    INSERT INTO notifications (
        user_id,booking_id,message,deduplication_key
    )
    VALUES (
        p_user_id,
        p_booking_id,
        CONCAT('Cancellation complete. RM ',v_refund,' was refunded to your simulated payment.'),
        CONCAT('CANCEL-',p_request)
    );

    COMMIT;

END$$

-- Worker owns one booking per transaction. Participant order assigns each remainder sen once.
DROP PROCEDURE IF EXISTS sp_settle_game$$
CREATE PROCEDURE sp_settle_game(IN bid INT)
settle: BEGIN
    DECLARE rental,paid,retained,returned DECIMAL(10,2);
    DECLARE minimum_spots,capacity,filled,uid,spots INT;
    DECLARE per_spot,extra BIGINT DEFAULT 0;
    DECLARE finished,playable BOOLEAN DEFAULT FALSE;
    DECLARE players CURSOR FOR
        SELECT user_id,player_count,participant_fee FROM participants
        WHERE booking_id=bid AND status='active' ORDER BY participant_id FOR UPDATE;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET finished=TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
    SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    START TRANSACTION;
    SELECT total_amount,min_players,player_limit INTO rental,minimum_spots,capacity
    FROM bookings WHERE booking_id=bid AND booking_type='community' AND status='forming'
      AND settlement_status='pending' AND start_datetime<=NOW()+INTERVAL 90 MINUTE FOR UPDATE;
    IF finished THEN COMMIT; LEAVE settle; END IF;
    SELECT COALESCE(SUM(player_count),0) INTO filled FROM vw_paid_spots WHERE booking_id=bid;
    IF filled>capacity OR filled<>(SELECT COALESCE(SUM(player_count),0) FROM participants
        WHERE booking_id=bid AND status='active') OR EXISTS(SELECT 1 FROM payments
        WHERE booking_id=bid AND payment_status='pending') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Review pending transactions and paid spots before retrying.';
    END IF;
    SET playable=filled>=minimum_spots;
    IF playable THEN
        SET per_spot=(rental*100) DIV filled;
        SET extra=MOD(rental*100,filled);
    END IF;
    OPEN players;
    distribution: LOOP
        FETCH players INTO uid,spots,paid;
        IF finished THEN LEAVE distribution; END IF;
        SET retained=(per_spot*spots+LEAST(extra,spots))/100;
        SET extra=GREATEST(0,extra-spots);
        SET returned=paid-retained;
        CALL sp_return_share(bid,uid,returned);
        UPDATE participants SET participant_fee=IF(playable,retained,participant_fee),
            status=IF(playable,'active','cancelled') WHERE booking_id=bid AND user_id=uid;
        INSERT INTO notifications(user_id,booking_id,message,deduplication_key)
        VALUES(uid,bid,CONCAT(IF(playable,CONCAT('Game confirmed. Your final cost is RM ',retained,'.'),
            'Game cancelled because too few spots were filled.'),
            IF(returned>0,CONCAT(' RM ',returned,' was refunded to your simulated payment.'),' No refund is due.')),
            CONCAT('CLOSE-',bid,'-',uid));
    END LOOP;
    CLOSE players;
    IF (SELECT net_payment FROM vw_payment_summary WHERE booking_id=bid)<>IF(playable,rental,0) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund balance needs review.';
    END IF;
    UPDATE bookings SET status=IF(playable,'confirmed','cancelled'),
        settlement_status=IF(playable,'settled','refunded'),settled_at=NOW(),
        final_price_per_player=IF(playable,ROUND(rental/filled,2),NULL) WHERE booking_id=bid;
    COMMIT;
END$$

DROP PROCEDURE IF EXISTS sp_settle_due$$
CREATE PROCEDURE sp_settle_due()
BEGIN
    DECLARE last_id,bid INT DEFAULT 0;
    DECLARE issues INT DEFAULT 0;
    pending: LOOP
        SELECT MIN(booking_id) INTO bid FROM bookings WHERE booking_id>last_id
          AND status='forming' AND settlement_status='pending' AND start_datetime<=NOW()+INTERVAL 90 MINUTE;
        IF bid IS NULL THEN LEAVE pending; END IF;
        SET last_id=bid;
        BEGIN
            DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET issues=issues+1;
            CALL sp_settle_game(bid);
        END;
    END LOOP;
    IF issues>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Games require review. Inspect vw_pending_settlements and pending payments.';
    END IF;
END$$
CREATE EVENT evt_settle_games ON SCHEDULE EVERY 1 MINUTE
    STARTS CURRENT_TIMESTAMP + INTERVAL 1 MINUTE ENABLE DO CALL sp_settle_due()$$
DELIMITER ;
-- ===== END database/migrations/004_shared_games.sql =====

-- ===== BEGIN database/migrations/005_community_booking_window.sql =====
-- Apply after migration 004 in maintenance mode. Back up database first.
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
    IF p_request IS NULL OR p_request = '' OR SECOND(p_start)<>0 OR SECOND(p_end)<>0 THEN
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
-- ===== END database/migrations/005_community_booking_window.sql =====

-- ===== BEGIN database/migrations/006_hourly_scheduling.sql =====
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
-- ===== END database/migrations/006_hourly_scheduling.sql =====

-- Localhost assessment accounts only. Change passwords before any shared deployment.
INSERT INTO users (full_name,email,password_hash,role,status) VALUES
('ArenaOS Administrator','admin@arenaos.com','$2y$12$dcUauZ/yoXXlvHBFgYyaveHkUcSDURX.AzzOujeZRaSfHN1.Ezth2','admin','active'),
('Adam Hakim','user1@arenaos.com','$2y$12$1MyCNssA/0aQJkkelKASUuFXyXV4NYtKBbY6vvwxZxx6HMl8GDbM6','customer','active'),
('Aiman Faris','user2@arenaos.com','$2y$12$ARFgJvNgWy1eRbwIg8CwCuaOdnBgYBgS3myjcnH4CJ6L64g/xzKSu','customer','active');
