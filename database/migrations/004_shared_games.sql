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
